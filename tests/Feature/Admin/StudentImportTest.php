<?php

use App\Enums\UserRole;
use App\Models\AcademicTerm;
use App\Models\Institute;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Program;
use App\Models\StudentEnrollment;
use App\Models\User;
use Database\Seeders\AcademicTermSeeder;
use Database\Seeders\InstituteSeeder;
use Database\Seeders\OrganizationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    $this->seed([
        InstituteSeeder::class,
        OrganizationSeeder::class,
        AcademicTermSeeder::class,
    ]);
});

function studentImportAdmin(): User
{
    $user = User::factory()->create();
    $user->organizations()->attach(Organization::where('code', 'SSC')->firstOrFail()->id, [
        'role' => UserRole::SUPER_ADMIN->value,
        'position' => 'System Administrator',
        'assigned_at' => now(),
    ]);

    return $user;
}

/**
 * @param  array<int, array<int, mixed>>  $rows
 * @param  array<int, string>|null  $headers
 */
function studentImportFile(array $rows, ?array $headers = null): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();

    $headers ??= [
        'student_number', 'lastname', 'firstname', 'middlename', 'email', 'phone',
        'year_level', 'sex', 'is_enrolled', 'institute', 'program',
    ];

    $sheet->fromArray($headers, null, 'A1');

    foreach ($rows as $index => $row) {
        $sheet->fromArray($row, null, 'A'.($index + 2));
    }

    $path = tempnam(sys_get_temp_dir(), 'student-import-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile(
        $path,
        'students.xlsx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        null,
        true
    );
}

test('super admin can view the student import page', function () {
    $admin = studentImportAdmin();

    $this->actingAs($admin)->get('/admin/students/import')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/students/Import')
            ->where('tempPassword', 'student')
            ->has('templateUrl'));
});

test('heads cannot access the student import', function () {
    $head = User::factory()->create();
    $head->organizations()->attach(Organization::where('code', 'SSC')->firstOrFail()->id, [
        'role' => UserRole::SSC_HEAD->value,
        'position' => 'Head',
        'assigned_at' => now(),
    ]);

    $this->actingAs($head)->get('/admin/students/import')->assertForbidden();
    $this->actingAs($head)->get('/admin/students/import/template')->assertForbidden();
    $this->actingAs($head)->post('/admin/students/import', [
        'file' => studentImportFile([]),
    ])->assertForbidden();
});

test('super admin can download the import template', function () {
    $admin = studentImportAdmin();

    $response = $this->actingAs($admin)->get('/admin/students/import/template');

    $response->assertOk();
    $response->assertDownload('student-import-template.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'student-template-').'.xlsx';
    file_put_contents($path, $response->streamedContent());

    $spreadsheet = IOFactory::load($path);
    $students = $spreadsheet->getSheetByName('Students');

    expect($students)->not->toBeNull();
    expect($students->rangeToArray('A1:J1')[0])->toBe([
        'student_number', 'lastname', 'firstname', 'middlename', 'email', 'phone',
        'year_level', 'sex', 'institute', 'program',
    ]);
    expect($spreadsheet->getSheetByName('Instructions'))->not->toBeNull();

    unlink($path);
});

test('super admin imports a new student with a temporary password and enrollment snapshot', function () {
    $admin = studentImportAdmin();

    $response = $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00001', 'Dela Cruz', 'Juan', 'Santos', 'JUAN@EXAMPLE.COM', '09171234567', 1, 'M', 1, 'ICS', 'BSCS'],
        ]),
    ]);

    $response->assertRedirect(route('admin.students.import.create'));
    $response->assertSessionHas('import_result');

    $result = session('import_result');

    expect($result['created'])->toBe(1);
    expect($result['updated'])->toBe(0);
    expect($result['failed'])->toBe(0);

    $user = User::where('student_number', '2026-00001')->firstOrFail();

    expect($user->name)->toBe('Juan Santos Dela Cruz');
    expect($user->lastname)->toBe('Dela Cruz');
    expect($user->firstname)->toBe('Juan');
    expect($user->middlename)->toBe('Santos');
    expect($user->email)->toBe('juan@example.com');
    expect($user->phone)->toBe('09171234567');
    expect($user->year_level)->toBe(1);
    expect($user->sex)->toBe('M');
    expect($user->is_enrolled)->toBeTrue();
    expect($user->institute_id)->toBe(Institute::where('code', 'ICS')->value('id'));
    expect($user->program_id)->toBe(Program::where('code', 'BSCS')->value('id'));
    expect($user->must_change_password)->toBeTrue();
    expect(Hash::check('student', $user->password))->toBeTrue();

    $term = AcademicTerm::active()->firstOrFail();
    $enrollment = $user->enrollmentForTerm($term);

    expect($enrollment)->not->toBeNull();
    expect($enrollment->institute_id)->toBe($user->institute_id);
    expect($enrollment->program_id)->toBe($user->program_id);
    expect($enrollment->year_level)->toBe(1);
    expect($enrollment->is_enrolled)->toBeTrue();
});

test('super admin can stream import progress and result events', function () {
    $admin = studentImportAdmin();

    $response = $this->actingAs($admin)->post('/admin/students/import/stream', [
        'file' => studentImportFile([
            ['2026-00003', 'Reyes', 'Nina', '', 'nina@example.com', '', 1, 'F', 1, 'ICS', 'BSCS'],
            ['2026-00004', 'Cruz', 'Paolo', '', 'paolo@example.com', '', 2, 'M', 1, 'ICS', 'BSCS'],
        ]),
    ]);

    $response->assertOk();
    $response->assertHeader('Content-Type', 'application/x-ndjson; charset=UTF-8');

    $content = $response->streamedContent();
    $events = collect(explode("\n", trim($content)))
        ->filter()
        ->map(fn (string $line) => json_decode($line, true));

    expect($events->first()['type'])->toBe('progress');
    expect($events->last()['type'])->toBe('result');
    expect($events->last()['created'])->toBe(2);
    expect($events->last()['failed'])->toBe(0);
    expect(User::where('student_number', '2026-00003')->exists())->toBeTrue();
    expect(User::where('student_number', '2026-00004')->exists())->toBeTrue();
});

test('import resolves institute and program by their full names', function () {
    $admin = studentImportAdmin();

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            [
                '2026-00002',
                'Santos',
                'Maria',
                '',
                'maria@example.com',
                '',
                2,
                'Female',
                'Yes',
                'Institute of Computer Studies',
                'Bachelor of Science in Computer Science',
            ],
        ]),
    ])->assertRedirect();

    $user = User::where('student_number', '2026-00002')->firstOrFail();

    expect($user->institute_id)->toBe(Institute::where('code', 'ICS')->value('id'));
    expect($user->program_id)->toBe(Program::where('code', 'BSCS')->value('id'));
    expect($user->year_level)->toBe(2);
    expect($user->sex)->toBe('F');
    expect($user->is_enrolled)->toBeTrue();
});

test('import updates an existing student without changing the password or payments', function () {
    $admin = studentImportAdmin();
    $ics = Institute::where('code', 'ICS')->firstOrFail();
    $bscs = Program::where('code', 'BSCS')->firstOrFail();
    $ias = Institute::where('code', 'IAS')->firstOrFail();
    $abPolSci = Program::where('code', 'AB PolSci')->firstOrFail();
    $term = AcademicTerm::active()->firstOrFail();

    $user = User::factory()->create([
        'student_number' => '2026-00003',
        'name' => 'Old Name',
        'email' => 'old@example.com',
        'password' => bcrypt('my-secret-password'),
        'must_change_password' => false,
        'is_enrolled' => true,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 1,
    ]);

    $payment = Payment::factory()->create([
        'user_id' => $user->id,
        'organization_id' => Organization::where('code', 'SSC')->value('id'),
    ]);

    StudentEnrollment::create([
        'user_id' => $user->id,
        'academic_term_id' => $term->id,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 1,
        'is_enrolled' => true,
    ]);

    $historicalTerm = AcademicTerm::factory()->create([
        'academic_year' => '2025-2026',
        'semester' => '1st',
        'is_active' => false,
    ]);
    $historicalEnrollment = StudentEnrollment::create([
        'user_id' => $user->id,
        'academic_term_id' => $historicalTerm->id,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 1,
        'is_enrolled' => true,
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00003', 'Reyes', 'New', 'Santos', 'new@example.com', '09991234567', 2, 'M', 1, 'IAS', 'AB PolSci'],
        ]),
    ])->assertRedirect();

    $user->refresh();

    expect($user->name)->toBe('New Santos Reyes');
    expect($user->lastname)->toBe('Reyes');
    expect($user->firstname)->toBe('New');
    expect($user->middlename)->toBe('Santos');
    expect($user->email)->toBe('new@example.com');
    expect($user->phone)->toBe('09991234567');
    expect($user->year_level)->toBe(2);
    expect($user->sex)->toBe('M');
    expect($user->institute_id)->toBe($ias->id);
    expect($user->program_id)->toBe($abPolSci->id);
    expect($user->must_change_password)->toBeFalse();
    expect(Hash::check('my-secret-password', $user->password))->toBeTrue();

    expect(Payment::find($payment->id))->not->toBeNull();

    $current = $user->enrollmentForTerm($term);

    expect($current->institute_id)->toBe($ias->id);
    expect($current->program_id)->toBe($abPolSci->id);
    expect($current->year_level)->toBe(2);

    expect($historicalEnrollment->fresh()->program_id)->toBe($bscs->id);
});

test('import restores a soft deleted student', function () {
    $admin = studentImportAdmin();
    $user = User::factory()->create(['student_number' => '2026-00004']);
    $user->delete();

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00004', 'Student', 'Restored', '', 'restored@example.com', '', 1, 'F', 1, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $user = User::withTrashed()->where('student_number', '2026-00004')->firstOrFail();

    expect($user->trashed())->toBeFalse();
    expect($user->name)->toBe('Restored Student');
});

test('import reports row errors without stopping valid rows', function () {
    $admin = studentImportAdmin();

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['', 'Number', 'Missing', '', 'missing@example.com', '', 1, 'M', 1, 'ICS', 'BSCS'],
            ['2026-00005', 'Institute', 'Unknown', '', 'unknown@example.com', '', 1, 'M', 1, 'NOPE', 'BSCS'],
            ['2026-00006', 'Email', 'Invalid', '', 'not-an-email', '', 1, 'M', 1, 'ICS', 'BSCS'],
            ['2026-00007', 'Student', 'Valid', '', 'valid@example.com', '', 1, 'M', 1, 'ICS', 'BSCS'],
            ['2026-00007', 'Student', 'Duplicate', '', 'duplicate@example.com', '', 1, 'M', 1, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['created'])->toBe(1);
    expect($result['failed'])->toBe(4);
    expect($result['errors'])->toHaveCount(4);
    expect(User::where('student_number', '2026-00007')->exists())->toBeTrue();
});

test('import refuses to overwrite a staff account', function () {
    $admin = studentImportAdmin();
    $ssc = Organization::where('code', 'SSC')->firstOrFail();

    $head = User::factory()->create([
        'student_number' => '2026-00008',
        'name' => 'Staff Member',
    ]);
    $head->organizations()->attach($ssc->id, [
        'role' => UserRole::SSC_HEAD->value,
        'position' => 'Head',
        'assigned_at' => now(),
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00008', 'Member', 'Staff', '', 'overwritten@example.com', '', 1, 'M', 1, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['failed'])->toBe(1);
    expect($head->fresh()->name)->toBe('Staff Member');
});

test('import updates a student officer without changing their officer designation', function () {
    $admin = studentImportAdmin();
    $ssc = Organization::where('code', 'SSC')->firstOrFail();

    $officer = User::factory()->create([
        'student_number' => '2026-00012',
        'name' => 'Old Officer Name',
        'email' => 'old.officer@example.com',
        'is_enrolled' => true,
        'institute_id' => Institute::where('code', 'ICS')->value('id'),
        'program_id' => Program::where('code', 'BSCS')->value('id'),
        'year_level' => 2,
    ]);

    $officer->organizations()->attach($ssc->id, [
        'role' => UserRole::SSC_OFFICER->value,
        'position' => 'Secretary',
        'assigned_at' => now()->subMonth(),
    ]);

    $assignedAt = $officer->organizations()->where('organization_id', $ssc->id)->first()->pivot->assigned_at;

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00012', 'Reyes', 'Updated', 'Santos', 'updated.officer@example.com', '', 3, 'F', 1, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['updated'])->toBe(1);
    expect($result['failed'])->toBe(0);

    $officer->refresh();

    expect($officer->name)->toBe('Updated Santos Reyes');
    expect($officer->lastname)->toBe('Reyes');
    expect($officer->firstname)->toBe('Updated');
    expect($officer->middlename)->toBe('Santos');
    expect($officer->email)->toBe('updated.officer@example.com');
    expect($officer->year_level)->toBe(3);

    $pivot = $officer->organizations()->where('organization_id', $ssc->id)->first()?->pivot;

    expect($pivot)->not->toBeNull();
    expect($pivot->role)->toBe(UserRole::SSC_OFFICER);
    expect($pivot->position)->toBe('Secretary');
    expect($pivot->assigned_at->equalTo($assignedAt))->toBeTrue();
});

test('import rejects a file with missing columns', function () {
    $admin = studentImportAdmin();

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile(
            [['2026-00009', 'Column', 'No Email', '', '', 1, 'M', 1, 'ICS', 'BSCS']],
            ['student_number', 'lastname', 'firstname', 'middlename', 'phone', 'year_level', 'sex', 'is_enrolled', 'institute', 'program']
        ),
    ])->assertSessionHasErrors('file');
});

test('import rejects a file that only has a single name column', function () {
    $admin = studentImportAdmin();

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile(
            [['2026-00010', 'Juan Dela Cruz', 'juan@example.com', '', 1, 'M', 1, 'ICS', 'BSCS']],
            ['student_number', 'name', 'email', 'phone', 'year_level', 'sex', 'is_enrolled', 'institute', 'program']
        ),
    ])->assertSessionHasErrors('file');

    expect(User::where('student_number', '2026-00010')->exists())->toBeFalse();
});

test('import allows a file without a middlename column', function () {
    $admin = studentImportAdmin();

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile(
            [['2026-00011', 'Ramos', 'Jose', 'jose@example.com', '', 1, 'M', 1, 'ICS', 'BSCS']],
            ['student_number', 'lastname', 'firstname', 'email', 'phone', 'year_level', 'sex', 'is_enrolled', 'institute', 'program']
        ),
    ])->assertRedirect();

    $user = User::where('student_number', '2026-00011')->firstOrFail();

    expect($user->name)->toBe('Jose Ramos');
    expect($user->lastname)->toBe('Ramos');
    expect($user->firstname)->toBe('Jose');
    expect($user->middlename)->toBeNull();
});

test('students absent from the semester import are deactivated', function () {
    $admin = studentImportAdmin();
    $term = AcademicTerm::active()->firstOrFail();
    $ics = Institute::where('code', 'ICS')->firstOrFail();
    $bscs = Program::where('code', 'BSCS')->firstOrFail();

    $returning = User::factory()->create([
        'student_number' => '2026-00101',
        'is_enrolled' => true,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 2,
    ]);

    $dropped = User::factory()->create([
        'student_number' => '2026-00102',
        'is_enrolled' => true,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 3,
    ]);

    StudentEnrollment::create([
        'user_id' => $dropped->id,
        'academic_term_id' => $term->id,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 3,
        'is_enrolled' => true,
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00101', 'Dela Cruz', 'Juan', '', 'juan.returning@example.com', '', 2, 'M', 1, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['updated'])->toBe(1);
    expect($result['deactivated'])->toBe(1);
    expect($returning->fresh()->is_enrolled)->toBeTrue();
    expect($dropped->fresh()->is_enrolled)->toBeFalse();

    $snapshot = $dropped->fresh()->enrollmentForTerm($term);
    expect($snapshot)->not->toBeNull();
    expect($snapshot->is_enrolled)->toBeFalse();
});

test('officer assignments are revoked for students missing from the semester import', function () {
    $admin = studentImportAdmin();
    $term = AcademicTerm::active()->firstOrFail();
    $ics = Institute::where('code', 'ICS')->firstOrFail();
    $bscs = Program::where('code', 'BSCS')->firstOrFail();
    $ssc = Organization::where('code', 'SSC')->firstOrFail();
    $iscOrg = Organization::where('code', 'ICS-ISC')->firstOrFail();

    $pastTerm = AcademicTerm::create([
        'academic_year' => '2025-2026',
        'semester' => '2nd',
        'start_date' => '2026-01-05',
        'end_date' => '2026-05-30',
        'is_active' => false,
    ]);

    $officer = User::factory()->create([
        'student_number' => '2026-00108',
        'is_enrolled' => true,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
        'year_level' => 3,
    ]);

    // Current-semester officer post.
    $officer->organizations()->attach($ssc->id, [
        'role' => UserRole::SSC_OFFICER->value,
        'position' => 'Secretary',
        'assigned_at' => now(),
        'academic_term_id' => $term->id,
    ]);

    // Legacy post without a term tag.
    $officer->organizations()->attach($iscOrg->id, [
        'role' => UserRole::ISC_OFFICER->value,
        'position' => 'Representative',
        'assigned_at' => now()->subMonth(),
    ]);

    // Historical post that must survive the import.
    $officer->organizations()->attach($iscOrg->id, [
        'role' => UserRole::ISC_OFFICER->value,
        'position' => 'Representative',
        'assigned_at' => now()->subYear(),
        'academic_term_id' => $pastTerm->id,
    ]);

    User::factory()->create([
        'student_number' => '2026-00109',
        'is_enrolled' => true,
        'institute_id' => $ics->id,
        'program_id' => $bscs->id,
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00109', 'Lim', 'Ana', '', 'ana.lim@example.com', '', 1, 'F', 1, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['deactivated'])->toBe(1);
    expect($result['officers_revoked'])->toBe(2);

    $officer->refresh();

    expect($officer->is_enrolled)->toBeFalse();
    expect($officer->organizations()->wherePivot('academic_term_id', $term->id)->exists())->toBeFalse();
    expect($officer->organizations()->wherePivotNull('academic_term_id')->exists())->toBeFalse();
    expect($officer->organizations()->wherePivot('academic_term_id', $pastTerm->id)->exists())->toBeTrue();
});

test('a returning student who was not enrolled becomes enrolled on import', function () {
    $admin = studentImportAdmin();

    $user = User::factory()->create([
        'student_number' => '2026-00103',
        'is_enrolled' => false,
        'institute_id' => Institute::where('code', 'ICS')->value('id'),
        'program_id' => Program::where('code', 'BSCS')->value('id'),
        'year_level' => 1,
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00103', 'Santos', 'Maria', '', 'maria.returning@example.com', '', 2, 'F', 0, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['updated'])->toBe(1);
    expect($result['deactivated'])->toBe(0);

    $user->refresh();

    expect($user->is_enrolled)->toBeTrue();

    $snapshot = $user->enrollmentForTerm(AcademicTerm::active()->firstOrFail());
    expect($snapshot)->not->toBeNull();
    expect($snapshot->is_enrolled)->toBeTrue();
});

test('staff accounts are never deactivated by the semester import', function () {
    $admin = studentImportAdmin();
    $ssc = Organization::where('code', 'SSC')->firstOrFail();

    $head = User::factory()->create([
        'student_number' => '2026-00104',
        'is_enrolled' => true,
    ]);
    $head->organizations()->attach($ssc->id, [
        'role' => UserRole::SSC_HEAD->value,
        'position' => 'Head',
        'assigned_at' => now(),
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00105', 'Cruz', 'Paolo', '', 'paolo@example.com', '', 1, 'M', 1, 'ICS', 'BSCS'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['deactivated'])->toBe(0);
    expect($head->fresh()->is_enrolled)->toBeTrue();
});

test('an empty import file does not deactivate existing students', function () {
    $admin = studentImportAdmin();

    $student = User::factory()->create([
        'student_number' => '2026-00106',
        'is_enrolled' => true,
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['deactivated'])->toBe(0);
    expect($student->fresh()->is_enrolled)->toBeTrue();
});

test('a student with a failed row is not deactivated', function () {
    $admin = studentImportAdmin();

    $student = User::factory()->create([
        'student_number' => '2026-00107',
        'is_enrolled' => true,
    ]);

    $this->actingAs($admin)->post('/admin/students/import', [
        'file' => studentImportFile([
            ['2026-00107', 'Broken', 'Row', '', 'broken@example.com', '', 1, 'M', 1, 'ICS', 'NOT-A-PROGRAM'],
        ]),
    ])->assertRedirect();

    $result = session('import_result');

    expect($result['failed'])->toBe(1);
    expect($result['deactivated'])->toBe(0);
    expect($student->fresh()->is_enrolled)->toBeTrue();
});
