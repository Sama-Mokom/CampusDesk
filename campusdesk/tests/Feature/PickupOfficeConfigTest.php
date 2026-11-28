<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\Programme;
use App\Models\Request as DocumentRequest;
use App\Models\RequestType;
use App\Models\RequestTypeTier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PickupOfficeConfigTest extends TestCase
{
    use RefreshDatabase;

    private Faculty $faculty;

    private Department $department;

    private Department $pickupOffice;

    private User $student;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->faculty = Faculty::create([
            'name' => 'Faculty of Engineering',
            'code' => 'FE',
            'matricule_prefix' => 'FE',
        ]);

        $this->department = Department::create([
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
            'department_id' => $this->department->id,
            'name' => 'BEng Computer Engineering',
            'code' => 'BENG-CE',
            'degree_type' => 'BACHELOR',
        ]);

        $this->student = User::factory()->create(['role' => 'student']);
        $this->student->studentProfile()->updateOrCreate([], [
            'faculty_id' => $this->faculty->id,
            'department_id' => $this->department->id,
            'programme_id' => $programme->id,
            'matricule' => 'FE24A001',
            'level' => '400',
            'status' => 'active',
        ]);

        $this->superAdmin = User::factory()->staff()->create();
        $this->superAdmin->staffProfile->update(['admin_level' => 'super_admin']);
    }

    private function tierFor(RequestType $type): RequestTypeTier
    {
        return RequestTypeTier::create([
            'request_type_id' => $type->id,
            'code' => 'standard',
            'name' => 'Standard',
            'fee_amount' => 2000,
            'currency' => 'XAF',
            'turnaround_days' => 3,
            'priority' => 1,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    public function test_super_admin_can_configure_the_collection_office_and_instructions(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $response = $this->postJson('/api/admin/request-types', [
            'name' => 'Transcript Request',
            'description' => 'Official transcript.',
            'default_department_sequence' => [$this->department->id],
            'pickup_department_id' => $this->pickupOffice->id,
            'collection_instructions' => 'Records Office, first floor.',
            'tiers' => [[
                'code' => 'standard',
                'name' => 'Standard',
                'fee_amount' => 2000,
                'turnaround_days' => 3,
                'priority' => 1,
            ]],
        ])->assertCreated();

        $response->assertJsonPath('data.pickup_department_id', $this->pickupOffice->id);
        $response->assertJsonPath('data.collection_instructions', 'Records Office, first floor.');
        $response->assertJsonPath('data.pickup_department.name', 'Transcripts & Records');

        $this->assertDatabaseHas('request_types', [
            'name' => 'Transcript Request',
            'pickup_department_id' => $this->pickupOffice->id,
        ]);
    }

    public function test_submission_is_blocked_when_the_type_has_no_collection_office(): void
    {
        $type = RequestType::create([
            'name' => 'Unconfigured',
            'default_department_sequence' => [$this->department->id],
        ]);
        $this->tierFor($type);

        Sanctum::actingAs($this->student);

        $response = $this->postJson('/api/requests', [
            'request_type_id' => $type->id,
            'description' => 'Please process this.',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'collection office',
            $response->json('errors.request_type_id.0'),
        );
        $this->assertDatabaseCount('requests', 0);
    }

    public function test_public_request_types_hide_unconfigured_types(): void
    {
        $configured = RequestType::create([
            'name' => 'Configured',
            'default_department_sequence' => [$this->department->id],
            'pickup_department_id' => $this->pickupOffice->id,
        ]);
        $this->tierFor($configured);

        $unconfigured = RequestType::create([
            'name' => 'Unconfigured',
            'default_department_sequence' => [$this->department->id],
        ]);
        $this->tierFor($unconfigured);

        $response = $this->getJson('/api/request-types')->assertOk();

        $names = collect($response->json())->pluck('name');
        $this->assertTrue($names->contains('Configured'));
        $this->assertFalse($names->contains('Unconfigured'));
    }

    public function test_the_office_is_snapshotted_at_submission_and_survives_configuration_changes(): void
    {
        $type = RequestType::create([
            'name' => 'Transcript Request',
            'default_department_sequence' => [$this->department->id],
            'pickup_department_id' => $this->pickupOffice->id,
        ]);
        $this->tierFor($type);

        Sanctum::actingAs($this->student);

        $this->postJson('/api/requests', [
            'request_type_id' => $type->id,
            'description' => 'Please process this.',
        ])->assertCreated();

        $request = DocumentRequest::sole();
        $this->assertSame($this->pickupOffice->id, $request->pickup_department_id);
        $this->assertSame('Transcripts & Records', $request->pickup_office_name_snapshot);

        $otherOffice = Department::create([
            'faculty_id' => $this->faculty->id,
            'name' => 'Faculty Records',
            'code' => 'FR',
            'type' => 'records',
        ]);
        $type->update(['pickup_department_id' => $otherOffice->id]);

        $request->refresh();
        $this->assertSame($this->pickupOffice->id, $request->pickup_department_id);
        $this->assertSame('Transcripts & Records', $request->pickup_office_name_snapshot);
    }

    public function test_a_department_used_as_a_collection_office_cannot_be_deleted(): void
    {
        RequestType::create([
            'name' => 'Transcript Request',
            'default_department_sequence' => [$this->department->id],
            'pickup_department_id' => $this->pickupOffice->id,
        ]);

        Sanctum::actingAs($this->superAdmin);

        $this->deleteJson("/api/admin/departments/{$this->pickupOffice->id}")
            ->assertStatus(409);

        $this->assertDatabaseHas('departments', ['id' => $this->pickupOffice->id]);
    }
}
