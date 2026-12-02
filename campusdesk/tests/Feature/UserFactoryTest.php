<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Faculty;
use App\Models\Programme;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserFactoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Minimal academic reference data so the student-profile path can resolve
     * a faculty, department, and undergraduate programme.
     *
     * @return array{0: Faculty, 1: Department, 2: Programme}
     */
    private function academicFixture(): array
    {
        $faculty = Faculty::create([
            'name'             => 'Faculty of Engineering',
            'code'             => 'FE',
            'matricule_prefix' => 'FE',
        ]);

        $department = Department::create([
            'faculty_id' => $faculty->id,
            'name'       => 'Computer Engineering',
            'code'       => 'CEN',
            'type'       => 'academic',
        ]);

        $programme = Programme::create([
            'department_id' => $department->id,
            'name'          => 'BEng',
            'code'          => 'BENG',
            'degree_type'   => 'BACHELOR',
        ]);

        return [$faculty, $department, $programme];
    }

    public function test_staff_state_sets_admin_level(): void
    {
        $user = User::factory()->staff('super_admin')->create();

        $this->assertSame('staff', $user->fresh()->role);
        $this->assertSame('super_admin', $user->fresh()->staffProfile->admin_level);
    }

    public function test_staff_state_survives_create_attributes(): void
    {
        // This mirrors snippet.php's super-admin creation, which passes attributes.
        $user = User::factory()->staff('dept_admin')->create([
            'name'  => 'Staging Admin',
            'email' => 'staging-admin@example.test',
        ]);

        $this->assertSame('dept_admin', $user->fresh()->staffProfile->admin_level);
    }

    public function test_staff_state_applies_to_every_bulk_instance(): void
    {
        $users = User::factory()->count(3)->staff('dept_admin')->create();

        $this->assertCount(3, $users);

        foreach ($users as $user) {
            $this->assertSame('dept_admin', $user->fresh()->staffProfile->admin_level);
        }
    }

    public function test_plain_staff_has_no_admin_level(): void
    {
        $user = User::factory()->staff()->create();

        $this->assertNotNull($user->fresh()->staffProfile);
        $this->assertNull($user->fresh()->staffProfile->admin_level);
    }

    public function test_student_state_applies_explicit_scope(): void
    {
        [$faculty, $department, $programme] = $this->academicFixture();

        $user = User::factory()->student($faculty, $department, '300')->create();

        $profile = $user->fresh()->studentProfile;

        $this->assertNotNull($profile);
        $this->assertSame($faculty->id, $profile->faculty_id);
        $this->assertSame($department->id, $profile->department_id);
        $this->assertSame($programme->id, $profile->programme_id);
        $this->assertSame('300', (string) $profile->level);
        $this->assertStringStartsWith('FE', $profile->matricule);
    }

    public function test_default_create_still_creates_a_student_profile(): void
    {
        $this->academicFixture();

        $user = User::factory()->create();

        $this->assertSame('student', $user->fresh()->role);
        $this->assertNotNull($user->fresh()->studentProfile);
        $this->assertNull($user->fresh()->staffProfile);
    }

    public function test_create_with_staff_role_still_creates_a_staff_profile(): void
    {
        $user = User::factory()->create(['role' => 'staff']);

        $this->assertSame('staff', $user->fresh()->role);
        $this->assertNotNull($user->fresh()->staffProfile);
        $this->assertNull($user->fresh()->staffProfile->admin_level);
    }

    public function test_state_methods_do_not_discard_existing_after_creating_hooks(): void
    {
        $called = false;

        $user = User::factory()
            ->afterCreating(function () use (&$called): void {
                $called = true;
            })
            ->staff('super_admin')
            ->create();

        $this->assertTrue($called, 'A caller-registered afterCreating hook was dropped.');
        $this->assertSame('super_admin', $user->fresh()->staffProfile->admin_level);
    }

    public function test_profile_specs_do_not_leak_between_factories(): void
    {
        $admin = User::factory()->staff('super_admin')->create();
        $plain = User::factory()->staff()->create();

        $this->assertSame('super_admin', $admin->fresh()->staffProfile->admin_level);
        $this->assertNull($plain->fresh()->staffProfile->admin_level);
    }
}
