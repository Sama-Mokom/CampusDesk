<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\Programme;
use App\Models\Receipt;
use App\Models\Request as DocumentRequest;
use App\Models\RequestType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceiptIssuanceTest extends TestCase
{
    use RefreshDatabase;

    private Faculty $faculty;

    private Department $academic;

    private Department $pickupOffice;

    private User $student;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->faculty = Faculty::create([
            'name' => 'Faculty of Engineering',
            'code' => 'FE',
            'matricule_prefix' => 'FE',
        ]);

        $this->academic = Department::create([
            'faculty_id' => $this->faculty->id,
            'name' => 'Computer Engineering',
            'code' => 'CE',
            'type' => 'academic',
        ]);

        $this->pickupOffice = Department::create([
            'faculty_id' => $this->faculty->id,
            'name' => 'Transcripts & Records',
            'code' => 'TRD',
            'type' => 'admin',
        ]);

        $programme = Programme::create([
            'department_id' => $this->academic->id,
            'name' => 'BEng Computer Engineering',
            'code' => 'BENG-CE',
            'degree_type' => 'BACHELOR',
        ]);

        $this->student = User::factory()->create(['role' => 'student']);
        $this->student->studentProfile()->updateOrCreate([], [
            'faculty_id' => $this->faculty->id,
            'department_id' => $this->academic->id,
            'programme_id' => $programme->id,
            'matricule' => 'FE24A001',
            'level' => '400',
            'status' => 'active',
        ]);

        $this->staff = User::factory()->staff()->create();
        $this->staff->staffProfile->departments()->attach($this->academic->id, ['is_primary' => true]);
    }

    private function requestType(): RequestType
    {
        return RequestType::create([
            'name' => 'Transcript Request',
            'description' => 'Official transcript',
            'default_department_sequence' => [$this->academic->id],
            'pickup_department_id' => $this->pickupOffice->id,
            'collection_instructions' => 'Records Office, first floor.',
        ]);
    }

    private function requestWithStages(RequestType $type, int $stageCount = 1): DocumentRequest
    {
        $request = DocumentRequest::create([
            'student_id' => $this->student->id,
            'request_type_id' => $type->id,
            'status' => 'in_review',
            'is_reopened' => false,
            'pickup_department_id' => $this->pickupOffice->id,
            'pickup_office_name_snapshot' => $this->pickupOffice->name,
        ]);

        for ($sequence = 1; $sequence <= $stageCount; $sequence++) {
            $request->requestStages()->create([
                'department_id' => $this->academic->id,
                'sequence_order' => $sequence,
                'status' => $sequence === 1 ? 'in_review' : 'pending',
                'handled_by' => $sequence === 1 ? $this->staff->id : null,
            ]);
        }

        return $request->fresh();
    }

    private function resolveFirstStage(DocumentRequest $request, string $status = 'approved'): void
    {
        Sanctum::actingAs($this->staff);

        $stage = $request->requestStages()->where('sequence_order', 1)->firstOrFail();

        $this->patchJson("/api/requests/{$request->id}/stages/{$stage->id}/resolve", [
            'status' => $status,
            'staff_note' => $status === 'rejected' ? 'Missing course records.' : null,
        ])->assertOk();
    }

    public function test_final_approval_mints_exactly_one_receipt(): void
    {
        $request = $this->requestWithStages($this->requestType());

        $this->resolveFirstStage($request);

        $request->refresh();
        $this->assertSame('ready', $request->status);

        $receipts = Receipt::where('request_id', $request->id)->get();
        $this->assertCount(1, $receipts);

        $receipt = $receipts->first();
        $this->assertNotNull($receipt->issued_at);
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{6}$/', $receipt->code);
        $this->assertFalse(strpbrk($receipt->code, 'ILOU'), 'Receipt code must avoid ambiguous characters.');
        $this->assertMatchesRegularExpression('/^CD-\d{4}-[0-9A-Z]{6}$/', $receipt->receiptCode());
    }

    public function test_intermediate_approval_mints_no_receipt(): void
    {
        $request = $this->requestWithStages($this->requestType(), 2);

        $this->resolveFirstStage($request);

        $request->refresh();
        $this->assertSame('forwarded', $request->status);
        $this->assertDatabaseCount('receipts', 0);
    }

    public function test_rejection_mints_no_receipt(): void
    {
        $request = $this->requestWithStages($this->requestType());

        $this->resolveFirstStage($request, 'rejected');

        $request->refresh();
        $this->assertSame('rejected', $request->status);
        $this->assertDatabaseCount('receipts', 0);
    }

    public function test_reaching_ready_again_does_not_mint_a_second_receipt(): void
    {
        $request = $this->requestWithStages($this->requestType());
        $this->resolveFirstStage($request);

        $request->refresh();
        $first = Receipt::where('request_id', $request->id)->sole();

        $request->update(['status' => 'in_review']);
        $request->update(['status' => 'ready']);

        $this->assertSame(1, Receipt::where('request_id', $request->id)->count());
        $this->assertSame($first->code, Receipt::where('request_id', $request->id)->sole()->code);
    }

    public function test_a_request_created_already_ready_is_not_minted_by_the_observer(): void
    {
        $request = DocumentRequest::create([
            'student_id' => $this->student->id,
            'request_type_id' => $this->requestType()->id,
            'status' => 'ready',
            'is_reopened' => false,
            'pickup_department_id' => $this->pickupOffice->id,
            'pickup_office_name_snapshot' => $this->pickupOffice->name,
        ]);

        $this->assertDatabaseCount('receipts', 0);
        $this->assertNull($request->receipt);
    }

    public function test_the_student_request_endpoint_returns_the_receipt(): void
    {
        $request = $this->requestWithStages($this->requestType());
        $this->resolveFirstStage($request);

        $receipt = $request->fresh()->receipt;

        Sanctum::actingAs($this->student);

        $response = $this->getJson("/api/requests/{$request->id}")->assertOk();

        // The key must be present and populated: the student's Collection card is
        // driven entirely by this payload, and a missing key renders as "no
        // receipt" for a request that has one.
        $response->assertJsonPath('data.receipt.code', $receipt->receiptCode());
        $this->assertNotNull($response->json('data.receipt.download_url'));
        $this->assertArrayHasKey('pickup', $response->json('data'));
        $this->assertNull($response->json('data.pickup'));
    }

    public function test_a_request_approved_through_the_api_can_be_downloaded_as_a_pdf(): void
    {
        $request = $this->requestWithStages($this->requestType());

        $this->resolveFirstStage($request);

        Sanctum::actingAs($this->student);

        $response = $this->get("/api/requests/{$request->id}/receipt.pdf");

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_receipt_label_uses_the_year_in_the_receipt_timezone(): void
    {
        config(['receipts.timezone' => 'Africa/Douala']);

        $request = $this->requestWithStages($this->requestType());
        $this->resolveFirstStage($request);

        $receipt = Receipt::where('request_id', $request->id)->sole();

        // 23:30 UTC on 31 December is already the new year in Douala (UTC+1).
        $receipt->issued_at = Carbon::parse('2026-12-31 23:30:00', 'UTC');
        $this->assertStringStartsWith('CD-2027-', $receipt->receiptCode());
    }
}
