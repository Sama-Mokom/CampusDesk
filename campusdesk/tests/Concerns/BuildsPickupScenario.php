<?php

namespace Tests\Concerns;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\Programme;
use App\Models\Request as DocumentRequest;
use App\Models\RequestType;
use App\Models\User;

/**
 * A ready-made pickup scenario: one faculty, an academic department, the
 * collection office, a second office, a configured request type, and the people
 * who appear at each step of the handover.
 */
trait BuildsPickupScenario
{
    protected Faculty $faculty;

    protected Department $academic;

    protected Department $pickupOffice;

    protected Department $otherOffice;

    protected Programme $programme;

    protected User $student;

    protected User $pickupStaff;

    protected User $otherStaff;

    protected User $pickupAdmin;

    protected User $superAdmin;

    protected RequestType $type;

    protected function buildPickupScenario(): void
    {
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

        $this->otherOffice = Department::create([
            'faculty_id' => $this->faculty->id,
            'name' => 'Science Records',
            'code' => 'SR',
            'type' => 'records',
        ]);

        $this->programme = Programme::create([
            'department_id' => $this->academic->id,
            'name' => 'BEng Computer Engineering',
            'code' => 'BENG-CE',
            'degree_type' => 'BACHELOR',
        ]);

        $this->student = User::factory()->create([
            'name' => 'Nkeng Sama Mokom',
            'role' => 'student',
        ]);
        $this->student->studentProfile()->updateOrCreate([], [
            'faculty_id' => $this->faculty->id,
            'department_id' => $this->academic->id,
            'programme_id' => $this->programme->id,
            'matricule' => 'FE24A001',
            'level' => '400',
            'status' => 'active',
        ]);

        $this->pickupStaff = $this->staffIn($this->pickupOffice);
        $this->otherStaff = $this->staffIn($this->otherOffice);
        $this->pickupAdmin = $this->staffIn($this->pickupOffice, 'dept_admin');
        $this->superAdmin = $this->staffIn($this->otherOffice, 'super_admin');

        $this->type = RequestType::create([
            'name' => 'Transcript Request',
            'description' => 'Official academic transcript.',
            'default_department_sequence' => [$this->academic->id],
            'pickup_department_id' => $this->pickupOffice->id,
            'collection_instructions' => 'Records Office, first floor. Monday to Friday, 8:00–15:00.',
        ]);
    }

    protected function staffIn(Department $department, ?string $adminLevel = null): User
    {
        $staff = User::factory()->staff()->create();
        $staff->staffProfile->update(['admin_level' => $adminLevel]);
        $staff->staffProfile->departments()->attach($department->id, ['is_primary' => true]);

        return $staff->fresh();
    }

    protected function readyRequest(): DocumentRequest
    {
        $request = DocumentRequest::create([
            'student_id' => $this->student->id,
            'request_type_id' => $this->type->id,
            'tier_name_snapshot' => 'Standard',
            'fee_amount' => 2000,
            'amount_paid' => 2000,
            'currency' => 'XAF',
            'status' => 'pending',
            'is_reopened' => false,
            'pickup_department_id' => $this->pickupOffice->id,
            'pickup_office_name_snapshot' => $this->pickupOffice->name,
        ]);

        $request->update(['status' => 'ready']);

        return $request->fresh();
    }
}
