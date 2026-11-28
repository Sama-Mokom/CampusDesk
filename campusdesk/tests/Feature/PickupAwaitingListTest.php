<?php

namespace Tests\Feature;

use App\Models\Request as DocumentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsPickupScenario;
use Tests\TestCase;

class PickupAwaitingListTest extends TestCase
{
    use BuildsPickupScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPickupScenario();
    }

    private function ageRequest(DocumentRequest $request, int $days): DocumentRequest
    {
        $history = $request->statusHistories()->create([
            'old_status'       => 'in_review',
            'new_status'       => 'ready',
            'changed_by'       => null,
            'request_stage_id' => null,
            'note'             => null,
        ]);
        $history->forceFill(['changed_at' => now()->subDays($days)])->save();

        return $request;
    }

    public function test_it_lists_only_this_office_s_ready_requests_oldest_first(): void
    {
        $newest = $this->ageRequest($this->readyRequest(), 2);
        $oldest = $this->ageRequest($this->readyRequest(), 40);
        $middle = $this->ageRequest($this->readyRequest(), 10);

        Sanctum::actingAs($this->pickupStaff);

        $response = $this->getJson('/api/pickup/awaiting')->assertOk();

        $ids = collect($response->json('data'))->pluck('request_id')->all();
        $this->assertSame([$oldest->id, $middle->id, $newest->id], $ids);

        $this->assertSame(40, $response->json('data.0.age_days'));
        $this->assertTrue($response->json('data.0.aged'));
        $this->assertFalse($response->json('data.2.aged'));
    }

    public function test_it_excludes_other_offices_and_collected_requests(): void
    {
        $mine = $this->ageRequest($this->readyRequest(), 1);

        $elsewhere = $this->readyRequest();
        $elsewhere->update(['pickup_department_id' => $this->otherOffice->id]);

        $collected = $this->ageRequest($this->readyRequest(), 1);
        $collected->update(['status' => DocumentRequest::STATUS_COLLECTED]);

        Sanctum::actingAs($this->pickupStaff);
        $ids = collect($this->getJson('/api/pickup/awaiting')->json('data'))->pluck('request_id')->all();

        $this->assertSame([$mine->id], $ids);
    }

    public function test_each_row_carries_the_name_but_never_the_receipt_code(): void
    {
        $request = $this->ageRequest($this->readyRequest(), 1);
        $code = $request->receipt->code;

        Sanctum::actingAs($this->pickupStaff);

        $response = $this->getJson('/api/pickup/awaiting')->assertOk();

        $response->assertJsonPath('data.0.student_name', 'Nkeng Sama Mokom');
        $response->assertJsonPath('data.0.matricule', 'FE24A001');
        $response->assertJsonPath('data.0.document_type', 'Transcript Request');

        $this->assertArrayNotHasKey('code', $response->json('data.0'));
        $this->assertStringNotContainsString($code, $response->getContent());
    }

    public function test_the_office_admin_sees_the_same_list(): void
    {
        $request = $this->ageRequest($this->readyRequest(), 3);

        Sanctum::actingAs($this->pickupAdmin);

        $this->getJson('/api/pickup/awaiting')
            ->assertOk()
            ->assertJsonPath('data.0.request_id', $request->id);
    }

    public function test_students_cannot_read_the_list(): void
    {
        Sanctum::actingAs($this->student);

        $this->getJson('/api/pickup/awaiting')->assertForbidden();
    }

    public function test_an_old_request_is_flagged_as_aged(): void
    {
        $request = $this->ageRequest($this->readyRequest(), 31);

        Sanctum::actingAs($this->pickupStaff);

        $this->getJson('/api/pickup/awaiting')
            ->assertJsonPath('data.0.request_id', $request->id)
            ->assertJsonPath('data.0.aged', true);
    }

    public function test_ready_at_ignores_later_status_noise(): void
    {
        $request = $this->ageRequest($this->readyRequest(), 5);
        $noise = $request->statusHistories()->create([
            'old_status'       => 'pending',
            'new_status'       => 'in_review',
            'changed_by'       => null,
            'request_stage_id' => null,
            'note'             => null,
        ]);
        $noise->forceFill(['changed_at' => Carbon::now()])->save();

        Sanctum::actingAs($this->pickupStaff);

        $this->getJson('/api/pickup/awaiting')->assertJsonPath('data.0.age_days', 5);
    }
}
