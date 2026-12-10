<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Services\AcademicTermService;
use App\Support\PermissionRegistry;
use Illuminate\Http\Request;
use Inertia\Inertia;

class UserController extends Controller
{
    public function __construct(
        private PermissionRegistry $permissionRegistry,
        private AcademicTermService $termService
    ) {}

    public function index(Request $request)
    {
        $search = $request->input('search');
        $role = $request->input('role');
        $perPage = min(max((int) $request->input('per_page', 10), 10), 100);
        $term = $this->termService->current();

        $headRoles = array_map(fn (UserRole $r) => $r->value, UserRole::headRoles());
        $staffRoles = array_map(fn (UserRole $r) => $r->value, UserRole::staffRoles());

        $users = User::query()
            ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('student_number', 'like', "%{$search}%");
            }))
            ->when($role === 'heads', fn ($q) => $q->whereHas('organizations', fn ($q) => $q->whereIn('role', $headRoles)))
            ->when($role === 'officers', fn ($q) => $q->whereHas('organizations', fn ($q) => $q->whereIn('role', $staffRoles)))
            ->when(! $role, fn ($q) => $q->whereDoesntHave('organizations', fn ($q) => $q->whereIn('role', $headRoles)))
            ->with([
                'organizations:id,code,name,type',
                'studentEnrollments' => fn ($q) => $term
                    ? $q->where('academic_term_id', $term->id)->with('academicTerm')
                    : $q->with('academicTerm'),
            ])
            ->latest('users.created_at')
            ->latest('users.id')
            ->paginate($perPage)
            ->through(function (User $user) use ($term) {
                $enrollment = $term
                    ? $user->studentEnrollments->firstWhere('academic_term_id', $term->id)
                    : $user->studentEnrollments->sortByDesc('academic_term_id')->first();

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'student_number' => $user->student_number,
                    'is_enrolled' => $user->is_enrolled,
                    'email_verified_at' => $user->email_verified_at,
                    'primary_role' => $this->permissionRegistry->resolveRoleFor($user)->value,
                    'enrollment' => $enrollment ? [
                        'semester' => $enrollment->academicTerm?->semester,
                        'academic_year' => $enrollment->academicTerm?->academic_year,
                        'is_enrolled' => $enrollment->is_enrolled,
                        'is_current' => $term !== null && $enrollment->academic_term_id === $term->id,
                    ] : null,
                    'organizations' => $user->organizations->map(fn (Organization $org) => [
                        'id' => $org->id,
                        'code' => $org->code,
                        'name' => $org->name,
                        'role' => $org->pivot->role?->value,
                    ]),
                ];
            });

        return Inertia::render('admin/users/Index', [
            'users' => $users,
            'current_term' => $term ? [
                'id' => $term->id,
                'display' => $term->displayName(),
            ] : null,
            'filters' => ['search' => $search, 'role' => $role],
        ]);
    }

    public function show(int $id)
    {
        $user = User::with([
            'organizations:id,code,name,type',
            'studentEnrollments' => fn ($q) => $q
                ->with(['academicTerm', 'institute:id,name', 'program:id,name'])
                ->orderByDesc('academic_term_id'),
        ])->findOrFail($id);

        return Inertia::render('admin/users/Show', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'student_number' => $user->student_number,
                'is_enrolled' => $user->is_enrolled,
                'created_at' => $user->created_at,
                'email_verified_at' => $user->email_verified_at,
                'organizations' => $user->organizations->map(fn (Organization $org) => [
                    'id' => $org->id,
                    'code' => $org->code,
                    'name' => $org->name,
                    'role' => $org->pivot->role?->value,
                ]),
                'enrollments' => $user->studentEnrollments->map(fn (StudentEnrollment $enrollment) => [
                    'id' => $enrollment->id,
                    'term' => $enrollment->academicTerm?->displayName(),
                    'academic_year' => $enrollment->academicTerm?->academic_year,
                    'semester' => $enrollment->academicTerm?->semester,
                    'year_level' => $enrollment->year_level,
                    'institute' => $enrollment->institute?->name,
                    'program' => $enrollment->program?->name,
                    'is_enrolled' => $enrollment->is_enrolled,
                ]),
            ],
        ]);
    }
}
