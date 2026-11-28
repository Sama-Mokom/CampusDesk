<?php

namespace Tests\Feature;

use App\Models\Request as DocumentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPickupScenario;
use Tests\TestCase;

class PickupOverrideTest extends TestCase
{
    use BuildsPickupScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPickupScenario();
        Queue::fake();
    }

    public function test_the_collection_office_admin_can_release_without_a_receipt_and_the_reason_is_kept(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupAdmin);

        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'Student lost the printed receipt and their phone is broken.',
        ])->assertOk();

        $this->assertDatabaseHas('pickup_records', [
            'request_id'      => $request->id,
            'is_override'     => true,
            'override_reason' => 'Student lost the printed receipt and their phone is broken.',
            'handed_over_by'  => $this->pickupAdmin->id,
        ]);

        $this->assertSame(DocumentRequest::STATUS_COLLECTED, $request->fresh()->status);

        $history = $request->statusHistories()->where('new_status', 'collected')->latest('id')->firstOrFail();
        $this->assertStringContainsString('without a receipt', $history->note);
    }

    public function test_a_super_admin_can_override_from_anywhere(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->superAdmin);

        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'Support case: student account was locked during the collection window.',
        ])->assertOk();

        $this->assertTrue($request->fresh()->pickupRecord->is_override);
    }

    public function test_another_office_s_admin_and_plain_staff_cannot_override(): void
    {
        $request = $this->readyRequest();
        $otherAdmin = $this->staffIn($this->otherOffice, 'dept_admin');

        Sanctum::actingAs($otherAdmin);
        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'I am not the collection office for this document.',
        ])->assertForbidden();

        Sanctum::actingAs($this->pickupStaff);
        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'Trying to release without the administrator.',
        ])->assertForbidden();

        $this->assertDatabaseCount('pickup_records', 0);
        $this->assertSame(DocumentRequest::STATUS_READY, $request->fresh()->status);
    }

    public function test_a_reason_is_required_and_must_be_meaningful(): void
    {
        $request = $this->readyRequest();
        Sanctum::actingAs($this->pickupAdmin);

        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
        ])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_an_already_collected_request_cannot_be_overridden(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupStaff);
        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])->assertOk();

        Sanctum::actingAs($this->pickupAdmin);
        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'Attempting a second handover for the same document.',
        ])->assertStatus(409);

        $this->assertDatabaseCount('pickup_records', 1);
    }

    public function test_an_override_cannot_release_a_request_that_is_not_ready(): void
    {
        $request = $this->readyRequest();
        $request->update(['status' => DocumentRequest::STATUS_IN_REVIEW]);

        Sanctum::actingAs($this->pickupAdmin);

        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'Trying to release before the document is ready.',
        ])->assertStatus(409);

        $this->assertDatabaseCount('pickup_records', 0);
    }

    public function test_the_override_is_visible_in_the_admin_request_detail(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupAdmin);
        $this->postJson('/api/pickup/handovers/override', [
            'request_id' => $request->id,
            'reason'     => 'Student lost the printed receipt and their phone is broken.',
        ])->assertOk();

        Sanctum::actingAs($this->superAdmin);

        $this->getJson("/api/admin/requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.pickup.is_override', true)
            ->assertJsonPath('data.pickup.office_name', 'Transcripts & Records')
            ->assertJsonPath('data.pickup_office.name', 'Transcripts & Records');
    }
}
