<?php

namespace Tests\Feature;

use App\Models\Receipt;
use App\Models\Request as DocumentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsPickupScenario;
use Tests\TestCase;

class BackfillReceiptsCommandTest extends TestCase
{
    use BuildsPickupScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPickupScenario();
    }

    private function unissuedReadyRequest(): DocumentRequest
    {
        return DocumentRequest::create([
            'student_id' => $this->student->id,
            'request_type_id' => $this->type->id,
            'status' => DocumentRequest::STATUS_READY,
            'is_reopened' => false,
            'pickup_department_id' => $this->pickupOffice->id,
            'pickup_office_name_snapshot' => $this->pickupOffice->name,
        ]);
    }

    public function test_it_issues_a_receipt_for_a_ready_request_that_has_none(): void
    {
        $request = $this->unissuedReadyRequest();
        $this->assertDatabaseCount('receipts', 0);

        $this->artisan('receipts:backfill')->assertSuccessful();

        $this->assertSame(1, Receipt::where('request_id', $request->id)->count());
    }

    public function test_it_is_idempotent(): void
    {
        $this->unissuedReadyRequest();

        $this->artisan('receipts:backfill')->assertSuccessful();
        $this->artisan('receipts:backfill')->assertSuccessful();

        $this->assertDatabaseCount('receipts', 1);
    }

    public function test_it_leaves_collected_requests_alone(): void
    {
        $collected = $this->unissuedReadyRequest();
        $collected->update(['status' => DocumentRequest::STATUS_COLLECTED]);

        $this->artisan('receipts:backfill')->assertSuccessful();

        $this->assertDatabaseCount('receipts', 0);
    }

    public function test_it_does_not_touch_requests_that_never_reached_ready(): void
    {
        $this->unissuedReadyRequest()->update(['status' => DocumentRequest::STATUS_PENDING]);

        $this->artisan('receipts:backfill')->assertSuccessful();

        $this->assertDatabaseCount('receipts', 0);
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $this->unissuedReadyRequest();

        $this->artisan('receipts:backfill', ['--dry-run' => true])
            ->expectsOutputToContain('Would issue 1 receipt(s)')
            ->assertSuccessful();

        $this->assertDatabaseCount('receipts', 0);
    }
}
