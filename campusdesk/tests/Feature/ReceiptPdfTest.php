<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\Payment;
use App\Models\Programme;
use App\Models\Request as DocumentRequest;
use App\Models\RequestType;
use App\Models\RequestTypeTier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceiptPdfTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $otherStudent;

    private User $superAdmin;

    private RequestType $type;

    private RequestTypeTier $tier;

    private Department $pickupOffice;

    protected function setUp(): void
    {
        parent::setUp();

        $faculty = Faculty::create([
            'name' => 'Faculty of Engineering',
            'code' => 'FE',
            'matricule_prefix' => 'FE',
        ]);

        $department = Department::create([
            'faculty_id' => $faculty->id,
            'name' => 'Computer Engineering',
            'code' => 'CE',
            'type' => 'academic',
        ]);

        $this->pickupOffice = Department::create([
            'faculty_id' => $faculty->id,
            'name' => 'Transcripts & Records',
            'code' => 'TRD',
            'type' => 'admin',
        ]);

        $programme = Programme::create([
            'department_id' => $department->id,
            'name' => 'BEng Computer Engineering',
            'code' => 'BENG-CE',
            'degree_type' => 'BACHELOR',
        ]);

        $this->student = User::factory()->create(['name' => 'Nkeng Sama Mokom', 'role' => 'student']);
        $this->student->studentProfile()->updateOrCreate([], [
            'faculty_id' => $faculty->id,
            'department_id' => $department->id,
            'programme_id' => $programme->id,
            'matricule' => 'FE24A001',
            'level' => '400',
            'status' => 'active',
        ]);

        $this->otherStudent = User::factory()->create(['role' => 'student']);

        $this->superAdmin = User::factory()->staff()->create();
        $this->superAdmin->staffProfile->update(['admin_level' => 'super_admin']);

        $this->type = RequestType::create([
            'name' => 'Transcript Request',
            'description' => 'Official academic transcript.',
            'default_department_sequence' => [$department->id],
            'pickup_department_id' => $this->pickupOffice->id,
            'collection_instructions' => 'Records Office, first floor. Monday to Friday, 8:00–15:00.',
        ]);

        $this->tier = RequestTypeTier::create([
            'request_type_id' => $this->type->id,
            'code' => 'fast',
            'name' => 'Fast Mode',
            'fee_amount' => 2500,
            'currency' => 'XAF',
            'turnaround_days' => 7,
            'priority' => 2,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function readyRequest(): DocumentRequest
    {
        $request = DocumentRequest::create([
            'student_id' => $this->student->id,
            'request_type_id' => $this->type->id,
            'request_type_tier_id' => $this->tier->id,
            'tier_name_snapshot' => $this->tier->name,
            'fee_amount' => 2500,
            'amount_paid' => 2500,
            'currency' => 'XAF',
            'status' => 'pending',
            'is_reopened' => false,
            'pickup_department_id' => $this->pickupOffice->id,
            'pickup_office_name_snapshot' => $this->pickupOffice->name,
        ]);

        Payment::create([
            'request_id' => $request->id,
            'request_type_tier_id' => $this->tier->id,
            'external_id' => 'pay-'.uniqid(),
            'provider' => 'fake',
            'provider_transaction_id' => 'FAP-99',
            'payment_type' => 'initial',
            'amount' => 2500,
            'currency' => 'XAF',
            'status' => 'successful',
            'initiated_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(50),
        ]);

        $request->update(['status' => 'ready']);

        return $request->fresh();
    }

    public function test_owner_downloads_the_a5_pdf_by_default(): void
    {
        $request = $this->readyRequest();
        Sanctum::actingAs($this->student);

        $response = $this->get("/api/requests/{$request->id}/receipt.pdf");

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertGreaterThan(1000, strlen($response->getContent()));
    }

    public function test_a4_and_a6_are_supported_and_unknown_formats_rejected(): void
    {
        $request = $this->readyRequest();
        Sanctum::actingAs($this->student);

        foreach (['a4', 'a6'] as $format) {
            $this->get("/api/requests/{$request->id}/receipt.pdf?format={$format}")
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');
        }

        $this->getJson("/api/requests/{$request->id}/receipt.pdf?format=letter")->assertStatus(422);
    }

    public function test_other_students_are_forbidden_and_super_admin_is_allowed(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->otherStudent);
        $this->getJson("/api/requests/{$request->id}/receipt.pdf")->assertForbidden();

        Sanctum::actingAs($this->superAdmin);
        $this->get("/api/requests/{$request->id}/receipt.pdf")->assertOk();
    }

    public function test_request_without_receipt_returns_not_found(): void
    {
        $request = DocumentRequest::create([
            'student_id' => $this->student->id,
            'request_type_id' => $this->type->id,
            'status' => 'pending',
            'is_reopened' => false,
            'pickup_department_id' => $this->pickupOffice->id,
            'pickup_office_name_snapshot' => $this->pickupOffice->name,
        ]);

        Sanctum::actingAs($this->student);

        $this->getJson("/api/requests/{$request->id}/receipt.pdf")->assertNotFound();
        $this->getJson("/api/requests/{$request->id}/receipt")->assertNotFound();
    }

    public function test_json_receipt_carries_payments_office_and_instructions(): void
    {
        $request = $this->readyRequest();
        Sanctum::actingAs($this->student);

        $response = $this->getJson("/api/requests/{$request->id}/receipt")->assertOk();

        $response->assertJsonPath('data.office.name', 'Transcripts & Records');
        $response->assertJsonPath('data.student.matricule', 'FE24A001');
        $response->assertJsonPath('data.total_paid', 2500);
        $response->assertJsonPath('data.payments.0.reference', 'FAP-99');
        $response->assertJsonPath('data.document.tier', 'Fast Mode');
        $this->assertMatchesRegularExpression('/^CD-\d{4}-/', $response->json('data.receipt.code'));
    }

    public function test_the_receipt_pdf_stays_small_enough_to_email(): void
    {
        $request = $this->readyRequest();

        $pdf = app(\App\Services\ReceiptDocument::class)->pdf($request, 'a5');

        // Font subsetting keeps this near 32 KB. Without it, dompdf embeds the
        // full faces and the attachment grows past 1 MB, which mail sandboxes
        // drop silently.
        $this->assertLessThan(
            200 * 1024,
            strlen($pdf),
            'Receipt PDF grew past the size expected for email delivery.',
        );
    }

    public function test_template_renders_the_document_content(): void
    {
        $html = view('receipts.pickup', [
            'data' => [
                'receipt' => ['code' => 'CD-2026-4F7QK2', 'issued_at' => now()->toIso8601String(), 'download_url' => '#'],
                'student' => ['name' => 'Nkeng Sama Mokom', 'matricule' => 'FE24A001', 'level' => '400', 'programme' => 'BEng Computer Engineering', 'department' => 'Computer Engineering', 'faculty' => 'Faculty of Engineering'],
                'document' => ['type' => 'Transcript Request', 'tier' => 'Fast Mode', 'description' => null, 'submitted_at' => now()->toIso8601String(), 'ready_at' => now()->toIso8601String()],
                'payments' => [['type' => 'initial', 'reference' => 'FAP-99', 'provider' => 'fake', 'amount' => 2500, 'currency' => 'XAF', 'paid_at' => now()->toIso8601String()]],
                'total_paid' => 2500,
                'currency' => 'XAF',
                'office' => ['id' => 1, 'name' => 'Transcripts & Records', 'instructions' => 'Records Office, first floor.'],
            ],
            'paper' => 'A5',
            'university' => 'University of Buea',
            'platform' => 'CampusDesk',
            'timezone' => 'Africa/Douala',
            'dateFormat' => 'd M Y, H:i',
            'generatedAt' => now()->setTimezone('Africa/Douala'),
        ])->render();

        $this->assertStringContainsString('CD-2026-4F7QK2', $html);
        $this->assertStringContainsString('Transcripts &amp; Records', $html);
        $this->assertStringContainsString('2,500 XAF', $html);
        $this->assertStringContainsString('FE24A001', $html);
        $this->assertStringContainsString('Office stamp', $html);
        $this->assertStringContainsString('size: A5 portrait', $html);
    }
}
