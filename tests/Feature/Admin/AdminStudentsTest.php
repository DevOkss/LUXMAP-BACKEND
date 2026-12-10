<?php

use App\Enums\UserRole;
use App\Models\Institute;
use App\Models\Organization;
use App\Models\Program;
use App\Models\User;
use Database\Seeders\AcademicTermSeeder;
use Database\Seeders\InstituteSeeder;
use Database\Seeders\OrganizationSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed([
        InstituteSeeder::class,
        OrganizationSeeder::class,
    ]);
});

function adminStudentsSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->organizations()->attach(Organization::where('code', 'SSC')->firstOrFail()->id, [
        'role' => UserRole::SUPER_ADMIN->value,
        'position' => 'System Administrator',
        'assigned_at' => now(),
    ]);

    return $user;
}

function adminStudentsHead(UserRole $role, string $orgCode): User
{
    $user = User::factory()->create();
    $user->organizations()->attach(Organization::where('code', $orgCode)->firstOrFail()->id, [
        'role' => $role->value,
        'position' => $role->value,
        'assigned_at' => now(),
    ]);

    return $user;
}

test('super admin can view the complete student directory with active and inactive badges', function () {
    $admin = adminStudentsSuperAdmin();

    User::factory()->create([
        'name' => 'Active Student',
        'student_number' => '2026-00001',
        'is_enrolled' => true,
    ]);
    User::factory()->create([
        'name' => 'Inactive Student',
        'student_number' => '2026-00002',
        'is_enrolled' => false,
    ]);

    $this->actingAs($admin)->get('/admin/students')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/students/Index')
            ->where('is_super_admin', true)
            ->has('students.data', 2)
            ->where('students.data.0.name', 'Active Student')
            ->where('students.data.0.is_enrolled', true)
            ->where('students.data.1.name', 'Inactive Student')
            ->where('students.data.1.is_enrolled', false)
        );
});

test('super admin can search and filter students by status, institute, program, and year level', function () {
    $admin = adminStudentsSuperAdmin();
    $ics = Institute::where('code', 'ICS')->firstOrFail();
    $ias = Institute::where('code', 'IAS')->firstOrFail();
    $bscs = Program::where('code', 'BSCS')->firstOrFail();

    $icsStudent = User::factory()->create([
        'name' => 'Ics Active Student',
        'student_number' => '2026-10001',
        'email' => 'ics.student@tcgc.edu.ph',
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 1,
        'is_enrolled' => true,
    ]);
    User::factory()->create([
        'name' => 'Ias Inactive Student',
        'student_number' => '2026-20002',
        'institute_id' => $ias->id,
        'year_level' => 2,
        'is_enrolled' => false,
    ]);

    $this->actingAs($admin)->get('/admin/students?status=not_enrolled')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('students.data', 1)
            ->where('students.data.0.name', 'Ias Inactive Student')
        );

    $this->actingAs($admin)->get('/admin/students?search=2026-10001')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('students.data', 1)
            ->where('students.data.0.id', $icsStudent->id)
        );

    $this->actingAs($admin)->get("/admin/students?institute_id={$ics->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('students.data', 1)
            ->where('students.data.0.institute', $ics->name)
        );

    $this->actingAs($admin)->get("/admin/students?program_id={$bscs->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('students.data', 1)
            ->where('students.data.0.program', $bscs->name)
        );

    $this->actingAs($admin)->get('/admin/students?years=2')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('students.data', 1)
            ->where('students.data.0.name', 'Ias Inactive Student')
        );
});

test('institute heads still only see students enrolled in their scope for the current term', function () {
    $ics = Institute::where('code', 'ICS')->firstOrFail();
    $ias = Institute::where('code', 'IAS')->firstOrFail();

    User::factory()->create([
        'name' => 'Ics Enrolled Student',
        'student_number' => '2026-30001',
        'institute_id' => $ics->id,
        'is_enrolled' => true,
    ]);
    User::factory()->create([
        'name' => 'Ias Enrolled Student',
        'student_number' => '2026-40002',
        'institute_id' => $ias->id,
        'is_enrolled' => true,
    ]);

    $this->seed(AcademicTermSeeder::class);
    $head = adminStudentsHead(UserRole::INSTITUTE_HEAD, 'ICS-ISC');

    $this->actingAs($head)->get('/admin/students')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/students/Index')
            ->where('is_super_admin', false)
            ->has('students.data', 1)
            ->where('students.data.0.name', 'Ics Enrolled Student')
        );
});

test('officers cannot access the student directory', function () {
    $officer = adminStudentsHead(UserRole::ISC_OFFICER, 'ICS-ISC');

    $this->actingAs($officer)->get('/admin/students')->assertForbidden();
});
