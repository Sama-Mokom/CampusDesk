<?php

namespace Tests\Feature;

use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPickupScenario;
use Tests\TestCase;

class PickupLookupTest extends TestCase
{
    use BuildsPickupScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPickupScenario();
    }

    public function test_the_printed_label_bare_code_and_any_case_all_resolve(): void
    {
        $request = $this->readyRequest();
        $receipt = $request->receipt;

        Sanctum::actingAs($this->pickupStaff);

        $variants = [
            $receipt->code,
            strtolower($receipt->code),
            $receipt->receiptCode(),
            str_replace('-', '', $receipt->receiptCode()),
            strtolower($receipt->receiptCode()),
        ];

        foreach ($variants as $variant) {
            $this->getJson("/api/pickup/receipts/{$variant}")
                ->assertOk()
                ->assertJsonPath('data.state', 'ready')
                ->assertJsonPath('data.student.matricule', 'FE24A001')
                ->assertJsonPath('data.office.name', 'Transcripts & Records');
        }
    }

    public function test_the_lookup_returns_the_full_identity_document_and_payment_detail(): void
    {
        $request = $this->readyRequest();
        Sanctum::actingAs($this->pickupStaff);

        $response = $this->getJson("/api/pickup/receipts/{$request->receipt->code}")->assertOk();

        $response->assertJsonPath('data.student.name', 'Nkeng Sama Mokom');
        $response->assertJsonPath('data.student.programme', 'BEng Computer Engineering');
        $response->assertJsonPath('data.document.type', 'Transcript Request');
        $response->assertJsonPath('data.document.request_id', $request->id);
        $response->assertJsonPath('data.office.instructions', 'Records Office, first floor. Monday to Friday, 8:00–15:00.');
        $this->assertNull($response->json('data.pickup'));
    }

    public function test_staff_of_another_office_cannot_tell_this_code_from_an_unknown_one(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->otherStaff);
        $outOfScope = $this->getJson("/api/pickup/receipts/{$request->receipt->code}")->assertNotFound();

        $unknown = $this->getJson('/api/pickup/receipts/ZZZZZZ')->assertNotFound();

        $this->assertSame('No receipt found for your office.', $outOfScope->json('message'));
        $this->assertSame($outOfScope->json('message'), $unknown->json('message'));
        $this->assertSame($outOfScope->getStatusCode(), $unknown->getStatusCode());
    }

    public function test_a_collected_receipt_reports_the_handover_instead_of_an_actionable_state(): void
    {
        $request = $this->readyRequest();
        $code = $request->receipt->code;

        $request->pickupRecord()->create([
            'receipt_id' => $request->receipt->id,
            'office_department_id' => $this->pickupOffice->id,
            'office_name_snapshot' => $this->pickupOffice->name,
            'handed_over_by' => $this->pickupStaff->id,
            'handed_over_by_name' => $this->pickupStaff->name,
            'collected_at' => now(),
        ]);
        $request->update(['status' => 'collected']);

        Sanctum::actingAs($this->pickupStaff);

        $this->getJson("/api/pickup/receipts/{$code}")
            ->assertOk()
            ->assertJsonPath('data.state', 'collected')
            ->assertJsonPath('data.pickup.office_name', 'Transcripts & Records')
            ->assertJsonPath('data.pickup.handed_over_by', $this->pickupStaff->name)
            ->assertJsonPath('data.pickup.is_override', false);
    }

    public function test_students_cannot_use_the_pickup_lookup(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->student);

        $this->getJson("/api/pickup/receipts/{$request->receipt->code}")->assertForbidden();
    }

    public function test_stored_codes_never_contain_ambiguous_characters(): void
    {
        $request = $this->readyRequest();
        $code = $request->receipt->code;

        $this->assertSame(6, strlen($code));
        $this->assertFalse(strpbrk($code, 'ILOU'));
        $this->assertSame($code, Receipt::normalizeCode($code));
    }
}
