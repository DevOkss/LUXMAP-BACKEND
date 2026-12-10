<?php

use App\Enums\UserRole;
use App\Models\AcademicTerm;
use App\Models\Organization;
use App\Models\StudentEnrollment;
use App\Models\User;
use Database\Seeders\OrganizationSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed([
        OrganizationSeeder::class,
    ]);
});

function grantRole(User $user, UserRole $role, Organization $org): User
{
    $user->organizations()->attach($org->id, [
        'role' => $role->value,
        'position' => $role->value,
        'assigned_at' => now(),
    ]);

    return $user;
}

function superAdmin(): User
{
    return grantRole(
        User::factory()->create(),
        UserRole::SUPER_ADMIN,
        Organization::where('code', 'SSC')->firstOrFail()
    );
}

function headUser(UserRole $role = UserRole::INSTITUTE_HEAD): User
{
    $code = $role === UserRole::SSC_HEAD ? 'SSC' : 'ICS-ISC';

    return grantRole(
        User::factory()->create(),
        $role,
        Organization::where('code', $code)->firstOrFail()
    );
}

test('super admins can access the users index', function () {
    $this->actingAs(superAdmin())->get('/admin/users')->assertOk();
});

test('heads and students are forbidden from the users index', function () {
    $this->actingAs(headUser())->get('/admin/users')->assertForbidden();
    $this->actingAs(User::factory()->create())->get('/admin/users')->assertForbidden();
});

test('super admins can view a single user', function () {
    $target = User::factory()->create();

    $this->actingAs(superAdmin())->get("/admin/users/{$target->id}")->assertOk();
});

test('users page is view-only for super admins (no create or role mutations)', function () {
    $ics = Organization::where('code', 'ICS-ISC')->firstOrFail();

    $this->actingAs(superAdmin())->post('/admin/users', [
        'name' => 'Alice',
        'email' => 'alice.head@tcgc.edu.ph',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'role' => UserRole::INSTITUTE_HEAD->value,
        'organization_id' => $ics->id,
    ])->assertStatus(405);

    $this->actingAs(superAdmin())->post('/admin/users/{User::factory()->create()->id}/assign-role', [
        'role' => UserRole::INSTITUTE_HEAD->value,
        'organization_id' => $ics->id,
    ])->assertStatus(404);
});

test('users index shows enrollment status by semester and academic year', function () {
    $term = AcademicTerm::factory()->create([
        'academic_year' => '2026-2027',
        'semester' => '1st',
        'is_active' => true,
    ]);
    $admin = superAdmin();
    $student = User::factory()->create([
        'student_number' => '2026-00099',
        'is_enrolled' => true,
    ]);
    StudentEnrollment::factory()->create([
        'user_id' => $student->id,
        'academic_term_id' => $term->id,
        'is_enrolled' => true,
    ]);

    $this->actingAs($admin)->get('/admin/users')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/users/Index')
            ->where('current_term.display', '2026-2027 • 1st Semester')
            ->where('users.data.0.student_number', '2026-00099')
            ->where('users.data.0.enrollment.semester', '1st')
            ->where('users.data.0.enrollment.academic_year', '2026-2027')
            ->where('users.data.0.enrollment.is_enrolled', true)
            ->where('users.data.0.enrollment.is_current', true)
        );
});

test('user detail shows the full enrollment history across academic terms', function () {
    $firstTerm = AcademicTerm::factory()->create([
        'academic_year' => '2025-2026',
        'semester' => '2nd',
        'is_active' => false,
    ]);
    $secondTerm = AcademicTerm::factory()->create([
        'academic_year' => '2026-2027',
        'semester' => '1st',
        'is_active' => true,
    ]);
    $admin = superAdmin();
    $student = User::factory()->create(['is_enrolled' => true]);
    StudentEnrollment::factory()->create([
        'user_id' => $student->id,
        'academic_term_id' => $firstTerm->id,
        'is_enrolled' => true,
    ]);
    StudentEnrollment::factory()->create([
        'user_id' => $student->id,
        'academic_term_id' => $secondTerm->id,
        'is_enrolled' => false,
    ]);

    $this->actingAs($admin)->get("/admin/users/{$student->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/users/Show')
            ->has('user.enrollments', 2)
            ->where('user.enrollments.0.academic_year', '2026-2027')
            ->where('user.enrollments.0.semester', '1st')
            ->where('user.enrollments.0.is_enrolled', false)
            ->where('user.enrollments.1.academic_year', '2025-2026')
            ->where('user.enrollments.1.semester', '2nd')
            ->where('user.enrollments.1.is_enrolled', true)
        );
});
