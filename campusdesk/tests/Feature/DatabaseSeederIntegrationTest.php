<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\Notification;
use App\Models\Programme;
use App\Models\Request;
use App\Models\RequestType;
use App\Models\StaffProfile;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseSeederIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_complete_seed_graph_is_consistent(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, Faculty::count());
        $this->assertGreaterThan(0, Department::count());
        $this->assertSame(80, User::where('role', 'staff')->count());
        $this->assertSame(0, StaffProfile::where('admin_level', 'super_admin')->count());
        $this->assertGreaterThan(0, StudentProfile::count());
        $this->assertSame(24, Request::count());
        $this->assertSame(4, RequestType::count());
        foreach (['pending', 'in_review', 'forwarded', 'ready', 'rejected', 'collected'] as $status) {
            $this->assertSame(4, Request::where('status', $status)->count());
        }

        $this->assertSame(0, Department::whereNotIn('type', ['academic', 'records', 'admin'])->count());
        $this->assertFalse(Programme::with('department')->get()->contains(
            fn (Programme $programme) => $programme->faculty_id !== $programme->department->faculty_id,
        ));

        foreach (Faculty::where('code', '!=', 'RO')->get() as $faculty) {
            $this->assertSame(1, Department::where('faculty_id', $faculty->id)->where('code', 'REC-'.$faculty->code)->where('type', 'records')->count());
        }

        $this->assertNotNull(Faculty::where('code', 'RO')->first());
        foreach (['TRD', 'AOE', 'AOC'] as $code) {
            $this->assertSame('admin', Department::where('code', $code)->value('type'));
        }

        foreach (Department::all() as $department) {
            $this->assertSame(1, DB::table('department_staff')->where('department_id', $department->id)->where('is_primary', true)->count());
        }

        $this->assertSame(0, StudentProfile::query()->whereNotIn('level', ['100', '200', '300', '400'])->count());
        $this->assertSame(0, StudentProfile::query()->whereHas('department', fn ($query) => $query->where('type', '!=', 'academic'))->count());
        $this->assertSame(0, Request::doesntHave('requestStages')->count());
        $this->assertSame(0, Request::doesntHave('statusHistories')->count());
        $this->assertSame(3, DB::table('attachments')->count());
        $this->assertSame(4, Notification::where('type', 'seeded_demo')->count());

        // Every request type must be collectable: students cannot submit against
        // a type with no configured collection office.
        $this->assertSame(0, RequestType::whereNull('pickup_department_id')->count());
        $this->assertSame(0, RequestType::whereNull('collection_instructions')->count());

        // Seeded requests carry the office snapshot from their type.
        $this->assertSame(0, Request::whereNull('pickup_department_id')->count());
        $this->assertSame(0, Request::whereNull('pickup_office_name_snapshot')->count());

        // A collected fixture without a recorded handover would misrepresent the
        // feature in every demo built on this seed.
        foreach (Request::where('status', 'collected')->get() as $request) {
            $record = $request->pickupRecord;
            $this->assertNotNull($record, "Collected request {$request->id} has no pickup record.");
            $this->assertSame($request->pickup_department_id, $record->office_department_id);
            $this->assertNotSame($request->student_id, $record->handed_over_by, 'A student must never be recorded as the releasing officer.');
        }

        // Anything collectable must be collectable in practice: a ready request
        // without a receipt is a document nobody can hand over.
        foreach (Request::whereIn('status', ['ready', 'collected'])->get() as $request) {
            $this->assertNotNull($request->receipt, "Request {$request->id} reached ready without a receipt.");
        }
    }
}
