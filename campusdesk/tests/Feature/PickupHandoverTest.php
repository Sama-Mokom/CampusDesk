<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\PickupRecord;
use App\Models\Request as DocumentRequest;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPickupScenario;
use Tests\TestCase;

class PickupHandoverTest extends TestCase
{
    use BuildsPickupScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPickupScenario();
        Queue::fake();
    }

    public function test_a_handover_records_the_release_and_closes_the_request(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupStaff);

        $this->postJson('/api/pickup/handovers', [
            'receipt_code'     => $request->receipt->code,
            'received_by_note' => 'Collected by the student',
        ])->assertOk();

        $request->refresh();
        $this->assertSame(DocumentRequest::STATUS_COLLECTED, $request->status);

        $this->assertDatabaseHas('pickup_records', [
            'request_id'           => $request->id,
            'receipt_id'           => $request->receipt->id,
            'handed_over_by'       => $this->pickupStaff->id,
            'handed_over_by_name'  => $this->pickupStaff->name,
            'office_name_snapshot' => 'Transcripts & Records',
            'is_override'          => false,
            'received_by_note'     => 'Collected by the student',
        ]);

        $this->assertDatabaseHas('status_history', [
            'request_id' => $request->id,
            'old_status' => DocumentRequest::STATUS_READY,
            'new_status' => DocumentRequest::STATUS_COLLECTED,
            'changed_by' => $this->pickupStaff->id,
        ]);

        $this->assertDatabaseHas('request_events', [
            'request_id' => $request->id,
            'event_name' => 'request.status_changed',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->student->id,
            'type'    => 'request_status_updated',
        ]);
    }

    public function test_a_second_handover_is_refused(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupStaff);
        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])->assertOk();

        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This document has already been handed over.');

        $this->assertDatabaseCount('pickup_records', 1);
    }

    public function test_the_database_itself_rejects_a_second_pickup_record(): void
    {
        $request = $this->readyRequest();
        $receipt = $request->receipt;

        $attributes = [
            'request_id'           => $request->id,
            'receipt_id'           => $receipt->id,
            'office_department_id' => $this->pickupOffice->id,
            'office_name_snapshot' => $this->pickupOffice->name,
            'handed_over_by'       => $this->pickupStaff->id,
            'handed_over_by_name'  => $this->pickupStaff->name,
            'collected_at'         => now(),
        ];

        PickupRecord::create($attributes);

        // The service guards this first; the unique index is the backstop for a
        // race the guard cannot see.
        $this->expectException(QueryException::class);
        PickupRecord::create($attributes);
    }

    public function test_a_request_that_is_not_ready_cannot_be_released(): void
    {
        $request = $this->readyRequest();
        $request->update(['status' => DocumentRequest::STATUS_FORWARDED]);

        Sanctum::actingAs($this->pickupStaff);

        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This request is not ready for collection.');

        $this->assertDatabaseCount('pickup_records', 0);
    }

    public function test_staff_of_another_office_cannot_release_the_document(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->otherStaff);

        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])
            ->assertNotFound()
            ->assertJsonPath('message', 'No receipt found for your office.');

        $this->assertDatabaseCount('pickup_records', 0);
        $this->assertSame(DocumentRequest::STATUS_READY, $request->fresh()->status);
    }

    public function test_a_student_cannot_release_their_own_document(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->student);

        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])
            ->assertForbidden();

        $this->assertSame(DocumentRequest::STATUS_READY, $request->fresh()->status);
    }

    public function test_the_receipt_code_is_required(): void
    {
        Sanctum::actingAs($this->pickupStaff);

        $this->postJson('/api/pickup/handovers', [])->assertStatus(422);
    }

    public function test_an_unknown_code_is_refused_with_the_same_message(): void
    {
        Sanctum::actingAs($this->pickupStaff);

        $this->postJson('/api/pickup/handovers', ['receipt_code' => 'ZZZZZZ'])
            ->assertNotFound()
            ->assertJsonPath('message', 'No receipt found for your office.');
    }

    public function test_the_student_is_notified_with_the_office_name(): void
    {
        $request = $this->readyRequest();

        Sanctum::actingAs($this->pickupStaff);
        $this->postJson('/api/pickup/handovers', ['receipt_code' => $request->receipt->code])->assertOk();

        $notification = Notification::where('user_id', $this->student->id)
            ->where('message', 'like', '%handed over%')
            ->firstOrFail();

        $this->assertStringContainsString('Transcripts & Records', $notification->message);
    }
}
