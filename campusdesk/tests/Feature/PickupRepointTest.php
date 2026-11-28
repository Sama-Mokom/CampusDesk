<?php

namespace Tests\Feature;

use App\Models\AdministrativeAction;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPickupScenario;
use Tests\TestCase;

class PickupRepointTest extends TestCase
{
    use BuildsPickupScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPickupScenario();
    }

    public function test_a_super_admin_can_move_one_request_to_another_office(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->superAdmin);

        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
            'reason'               => 'The document was moved to the faculty records office.',
        ])->assertOk();

        $request->refresh();
        $this->assertSame($this->otherOffice->id, $request->pickup_department_id);
        $this->assertSame('Science Records', $request->pickup_office_name_snapshot);
    }

    public function test_the_repoint_is_audited_with_before_and_after_values(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->superAdmin);

        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
            'reason'               => 'The document was moved to the faculty records office.',
        ])->assertOk();

        $action = AdministrativeAction::where('action', 'request.pickup_office_repointed')->sole();

        $this->assertSame($this->superAdmin->id, $action->actor_id);
        $this->assertSame($request->id, $action->subject_id);
        $this->assertSame($this->pickupOffice->id, $action->before_values['pickup_department_id']);
        $this->assertSame($this->otherOffice->id, $action->after_values['pickup_department_id']);
        $this->assertSame('The document was moved to the faculty records office.', $action->metadata['reason']);
    }

    public function test_the_student_is_told_where_to_collect_now(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->superAdmin);

        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
            'reason'               => 'The document was moved to the faculty records office.',
        ])->assertOk();

        $notification = Notification::where('user_id', $this->student->id)
            ->where('type', 'request_pickup_office_changed')
            ->sole();

        $this->assertStringContainsString('Science Records', $notification->message);
    }

    public function test_only_a_super_admin_may_repoint(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupAdmin);
        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
            'reason'               => 'A department admin should not be able to do this.',
        ])->assertForbidden();

        Sanctum::actingAs($this->pickupStaff);
        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
            'reason'               => 'Plain staff should not be able to do this either.',
        ])->assertForbidden();

        $this->assertSame($this->pickupOffice->id, $request->fresh()->pickup_department_id);
    }

    public function test_a_reason_is_required(): void
    {
        $request = $this->readyRequest();
        Sanctum::actingAs($this->superAdmin);

        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
        ])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_a_collected_request_cannot_be_repointed(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupStaff);
        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])->assertOk();

        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
            'reason'               => 'This document has already been collected.',
        ])->assertStatus(409);

        $this->assertSame($this->pickupOffice->id, $request->fresh()->pickup_department_id);
    }

    public function test_the_lookup_follows_the_new_office(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/admin/requests/{$request->id}/pickup-office", [
            'pickup_department_id' => $this->otherOffice->id,
            'reason'               => 'The document was moved to the faculty records office.',
        ])->assertOk();

        Sanctum::actingAs($this->pickupStaff);
        $this->getJson("/api/pickup/receipts/{$request->receipt->code}")->assertNotFound();

        Sanctum::actingAs($this->otherStaff);
        $this->getJson("/api/pickup/receipts/{$request->receipt->code}")
            ->assertOk()
            ->assertJsonPath('data.office.name', 'Science Records');
    }
}
