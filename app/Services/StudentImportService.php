<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AcademicTerm;
use App\Models\Institute;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class StudentImportService
{
    public const TEMP_PASSWORD = 'student';

    /**
     * Canonical column => accepted header aliases (already normalized).
     */
    private const COLUMN_ALIASES = [
        'student_number' => ['student number', 'student no', 'student id', 'id number', 'id no'],
        'lastname' => ['lastname', 'last name', 'surname', 'family name'],
        'firstname' => ['firstname', 'first name', 'given name'],
        'middlename' => ['middlename', 'middle name', 'middle initial', 'mi'],
        'email' => ['email', 'email address'],
        'phone' => ['phone', 'phone number', 'contact', 'contact number', 'mobile', 'mobile number'],
        'year_level' => ['year level', 'year'],
        'sex' => ['sex', 'gender'],
        'institute' => ['institute', 'institute code', 'institute name', 'college'],
        'program' => ['program', 'program code', 'program name', 'course'],
    ];

    /**
     * Columns that must be present in the file header (all aliases above
     * except these).
     *
     * @var array<int, string>
     */
    private const OPTIONAL_COLUMNS = ['middlename'];

    public function __construct(
        private AcademicTermService $academicTermService
    ) {}

    /**
     * Import students from an uploaded spreadsheet.
     *
     * Existing accounts are matched by student number and updated without
     * touching their password. New accounts receive the temporary password and
     * must change it on first login. Every student in the file becomes
     * enrolled; students absent from the file are deactivated and lose any
     * student-officer assignment for the active term.
     *
     * @return array{created: int, updated: int, deactivated: int, officers_revoked: int, failed: int, rows: int, errors: array, term: ?string}
     */
    public function import(string $path, ?callable $onProgress = null): array
    {
        try {
            $spreadsheet = IOFactory::load($path);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file could not be read as a spreadsheet.'],
            ]);
        }

        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = $sheet->getHighestDataColumn();
        $totalRows = max(1, $highestRow - 1);

        $headerMap = $this->resolveHeaderMap(
            $sheet->rangeToArray('A1:'.$highestColumn.'1', null, true, true)[0] ?? []
        );

        $instituteLookup = $this->instituteLookup();
        $programs = Program::all();
        $term = $this->academicTermService->current();

        $created = 0;
        $updated = 0;
        $processed = 0;
        $errors = [];
        $seenStudentNumbers = [];

        for ($rowNumber = 2; $rowNumber <= $highestRow; $rowNumber++) {
            $row = $sheet->rangeToArray(
                'A'.$rowNumber.':'.$highestColumn.$rowNumber,
                null,
                true,
                true
            )[0] ?? [];

            $values = [];

            foreach ($headerMap as $column => $index) {
                $values[$column] = trim((string) ($row[$index] ?? ''));
            }

            $values['middlename'] ??= '';

            if (collect($values)->every(fn (string $value) => $value === '')) {
                continue;
            }

            $processed++;

            if ($onProgress) {
                $onProgress($processed, $totalRows);
            }

            $studentNumber = $values['student_number'];

            if ($studentNumber === '') {
                $errors[] = $this->rowError($rowNumber, null, 'Student number is required.');

                continue;
            }

            if (isset($seenStudentNumbers[$studentNumber])) {
                $errors[] = $this->rowError($rowNumber, $studentNumber, 'Duplicate student number in the file.');

                continue;
            }

            $seenStudentNumbers[$studentNumber] = true;

            $institute = $instituteLookup[$this->normalize($values['institute'])] ?? null;

            if (! $institute) {
                $errors[] = $this->rowError(
                    $rowNumber,
                    $studentNumber,
                    $values['institute'] === ''
                        ? 'Institute is required.'
                        : "Institute [{$values['institute']}] was not found."
                );

                continue;
            }

            $program = $this->resolveProgram($programs, $institute, $values['program']);

            if (! $program) {
                $errors[] = $this->rowError(
                    $rowNumber,
                    $studentNumber,
                    $values['program'] === ''
                        ? 'Program is required.'
                        : "Program [{$values['program']}] does not belong to institute [{$institute->name}]."
                );

                continue;
            }

            $sex = $this->parseSex($values['sex']);

            if ($sex === false) {
                $errors[] = $this->rowError($rowNumber, $studentNumber, 'Sex must be M or F.');

                continue;
            }

            $yearLevel = $this->parseYearLevel($values['year_level']);

            if ($yearLevel === false) {
                $errors[] = $this->rowError($rowNumber, $studentNumber, 'Year level must be a number between 1 and 6.');

                continue;
            }

            $email = strtolower($values['email']);
            $validator = Validator::make([
                'lastname' => $values['lastname'],
                'firstname' => $values['firstname'],
                'middlename' => $values['middlename'],
                'email' => $email,
                'phone' => $values['phone'],
            ], [
                'lastname' => ['required', 'string', 'max:255'],
                'firstname' => ['required', 'string', 'max:255'],
                'middlename' => ['nullable', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'phone' => ['nullable', 'string', 'max:20'],
            ]);

            if ($validator->fails()) {
                $errors[] = $this->rowError(
                    $rowNumber,
                    $studentNumber,
                    implode(' ', $validator->errors()->all())
                );

                continue;
            }

            $user = User::withTrashed()->where('student_number', $studentNumber)->first();

            if ($user && ($user->isSuperAdmin() || $user->hasRole(UserRole::headRoles()))) {
                $errors[] = $this->rowError(
                    $rowNumber,
                    $studentNumber,
                    'This student number belongs to a staff account and cannot be imported.'
                );

                continue;
            }

            $emailTaken = User::withTrashed()
                ->where('email', $email)
                ->when($user, fn ($query) => $query->where('id', '!=', $user->id))
                ->exists();

            if ($emailTaken) {
                $errors[] = $this->rowError(
                    $rowNumber,
                    $studentNumber,
                    "Email [{$email}] is already used by another account."
                );

                continue;
            }

            try {
                DB::transaction(function () use (
                    $user,
                    $studentNumber,
                    $values,
                    $email,
                    $sex,
                    $yearLevel,
                    $institute,
                    $program,
                    $term,
                    &$created,
                    &$updated
                ) {
                    $attributes = [
                        'name' => $this->composeFullName($values['firstname'], $values['middlename'], $values['lastname']),
                        'lastname' => $values['lastname'],
                        'firstname' => $values['firstname'],
                        'middlename' => $values['middlename'] !== '' ? $values['middlename'] : null,
                        'email' => $email,
                        'phone' => $values['phone'] !== '' ? $values['phone'] : null,
                        'year_level' => $yearLevel,
                        'sex' => $sex,
                        // Every student in the semester file is enrolled — no
                        // matter what the previous status (or file value) was.
                        'is_enrolled' => true,
                        'institute_id' => $institute->id,
                        'program_id' => $program->id,
                    ];

                    if ($user) {
                        if ($user->trashed()) {
                            $user->restore();
                        }

                        $user->update($attributes);
                        $updated++;
                    } else {
                        $user = User::create([
                            'student_number' => $studentNumber,
                            ...$attributes,
                            'password' => Hash::make(self::TEMP_PASSWORD),
                            'must_change_password' => true,
                        ]);
                        $created++;
                    }

                    if ($term) {
                        $this->academicTermService->syncEnrollment($user, $term, [
                            'is_enrolled' => true,
                            'year_level' => $yearLevel,
                            'institute_id' => $institute->id,
                            'program_id' => $program->id,
                        ]);
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                $errors[] = $this->rowError(
                    $rowNumber,
                    $studentNumber,
                    'This row could not be saved.'
                );
            }
        }

        // Semester sync: the uploaded file is the authoritative list of
        // enrolled students. Any student account that is not present in the
        // file is no longer enrolled, so deactivate it automatically.
        $deactivation = $this->deactivateAbsentStudents($seenStudentNumbers, $term);

        return [
            'created' => $created,
            'updated' => $updated,
            'deactivated' => $deactivation['students'],
            'officers_revoked' => $deactivation['officers'],
            'failed' => count($errors),
            'rows' => $processed,
            'errors' => array_slice($errors, 0, 50),
            'term' => $term?->displayName(),
        ];
    }

    /**
     * Mark every student account whose student number is absent from the
     * imported file as not enrolled. Students who hold a student-officer post
     * also lose their assignment for the active term (and legacy untagged
     * assignments), since they are no longer students this semester. Past-term
     * assignments are kept as historical records. Staff accounts (heads /
     * super admin) are never deactivated, and an empty file never deactivates
     * anyone.
     *
     * @param  array<string, bool>  $seenStudentNumbers
     * @return array{students: int, officers: int}
     */
    private function deactivateAbsentStudents(array $seenStudentNumbers, ?AcademicTerm $term): array
    {
        if ($seenStudentNumbers === []) {
            return ['students' => 0, 'officers' => 0];
        }

        $staffRoles = array_map(
            fn (UserRole $role) => $role->value,
            array_merge(UserRole::headRoles(), [UserRole::SUPER_ADMIN])
        );

        $absent = User::query()
            ->whereNotNull('student_number')
            ->whereNotIn('student_number', array_keys($seenStudentNumbers))
            ->where('is_enrolled', true)
            ->whereDoesntHave('organizations', fn (Builder $query) => $query->whereIn('organization_user.role', $staffRoles))
            ->get();

        if ($absent->isEmpty()) {
            return ['students' => 0, 'officers' => 0];
        }

        $revokedOfficers = 0;

        DB::transaction(function () use ($absent, $term, &$revokedOfficers) {
            $userIds = $absent->pluck('id');

            User::whereIn('id', $userIds)->update(['is_enrolled' => false]);

            $revokedOfficers = DB::table('organization_user')
                ->whereIn('user_id', $userIds)
                ->whereIn('role', array_map(
                    fn (UserRole $role) => $role->value,
                    UserRole::staffRoles()
                ))
                ->where(function ($query) use ($term) {
                    $query->whereNull('academic_term_id');

                    if ($term) {
                        $query->orWhere('academic_term_id', $term->id);
                    }
                })
                ->delete();

            if (! $term) {
                return;
            }

            foreach ($absent as $student) {
                $this->academicTermService->syncEnrollment($student, $term, [
                    'is_enrolled' => false,
                    'year_level' => $student->year_level,
                    'institute_id' => $student->institute_id,
                    'program_id' => $student->program_id,
                ]);
            }
        });

        return ['students' => $absent->count(), 'officers' => $revokedOfficers];
    }

    public function buildTemplate(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Students');

        $headers = [
            'student_number', 'lastname', 'firstname', 'middlename', 'email', 'phone',
            'year_level', 'sex', 'institute', 'program',
        ];

        $sheet->fromArray($headers, null, 'A1');

        $sheet->getStyle('A1:J1')->applyFromArray([
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'DCFCE7'],
            ],
        ]);

        foreach (range('A', 'J') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $instructions = $spreadsheet->createSheet();
        $instructions->setTitle('Instructions');
        $instructions->fromArray([
            ['Student Import Instructions'],
            [],
            ['1. Enter student data on the "Students" sheet only, starting at row 2.'],
            ['2. Do not rename or reorder the header columns.'],
            ['3. Names are split into lastname, firstname, and middlename columns. Lastname and firstname are required; middlename is optional.'],
            ['4. Institute and program accept either the code or the full name.'],
            ['5. Format the student_number column as Text if the values have leading zeros.'],
            ['6. Existing accounts are matched by student number; passwords are never changed.'],
            ['7. New accounts receive the temporary password "student" and must change it on first login.'],
            ['8. Year level accepts 1-6 or 1st-6th. Sex accepts M/F or Male/Female.'],
            ['9. Every student in this file is marked enrolled. Students in the database who are NOT in this file are automatically marked not enrolled, and any student-officer assignment they hold for this semester is revoked.'],
            ['10. Upload the complete list of enrolled students for the semester. Staff (head) accounts are never deactivated.'],
            [],
            ['Example row (do not include this row in the Students sheet)'],
            $headers,
            ['2026-00001', 'Dela Cruz', 'Juan', 'Santos', 'juan@example.com', '09171234567', 1, 'M', 'ICS', 'BSCS'],
        ], null, 'A1');

        $instructions->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $instructions->getStyle('A13:J14')->getFont()->setBold(true);
        $instructions->getColumnDimension('A')->setWidth(80);

        foreach (range('B', 'J') as $column) {
            $instructions->getColumnDimension($column)->setWidth(18);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @param  array<int, mixed>  $headerRow
     * @return array<string, int>
     */
    private function resolveHeaderMap(array $headerRow): array
    {
        $headerMap = [];

        foreach ($headerRow as $index => $header) {
            $normalized = $this->normalize((string) $header);

            if ($normalized === '') {
                continue;
            }

            foreach (self::COLUMN_ALIASES as $column => $aliases) {
                if (in_array($normalized, $aliases, true)) {
                    $headerMap[$column] = $index;
                    break;
                }
            }
        }

        $missing = array_diff(
            array_diff(array_keys(self::COLUMN_ALIASES), self::OPTIONAL_COLUMNS),
            array_keys($headerMap)
        );

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'file' => ['The file is missing required column(s): '.implode(', ', $missing).'.'],
            ]);
        }

        return $headerMap;
    }

    /**
     * @return array<string, Institute>
     */
    private function instituteLookup(): array
    {
        $lookup = [];

        foreach (Institute::orderBy('name')->get() as $institute) {
            foreach ([$institute->code, $institute->name] as $value) {
                $key = $this->normalize($value);

                if ($key !== '' && ! isset($lookup[$key])) {
                    $lookup[$key] = $institute;
                }
            }
        }

        return $lookup;
    }

    private function resolveProgram($programs, Institute $institute, string $value): ?Program
    {
        $key = $this->normalize($value);

        if ($key === '') {
            return null;
        }

        return $programs
            ->filter(fn (Program $program) => $program->institute_id === $institute->id)
            ->first(fn (Program $program) => $this->normalize($program->code) === $key
                || $this->normalize($program->name) === $key);
    }

    private function parseSex(string $value): string|false|null
    {
        return match (strtoupper($value)) {
            '', 'N/A', 'NA' => null,
            'M', 'MALE', 'MAN' => 'M',
            'F', 'FEMALE', 'WOMAN' => 'F',
            default => false,
        };
    }

    private function parseYearLevel(string $value): int|false|null
    {
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\s*([1-6])(?:st|nd|rd|th)?(?:\s*year)?\s*$/i', $value, $matches)) {
            return (int) $matches[1];
        }

        return false;
    }

    private function composeFullName(string $firstname, string $middlename, string $lastname): string
    {
        $parts = array_filter(
            [$firstname, $middlename, $lastname],
            fn (string $part) => $part !== ''
        );

        return implode(' ', $parts);
    }

    private function normalize(string $value): string
    {
        $value = str_replace("\xEF\xBB\xBF", '', $value);
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';
        $value = preg_replace('/\s+/', ' ', $value) ?? '';

        return trim($value);
    }

    /**
     * @return array{row: int, student_number: ?string, message: string}
     */
    private function rowError(int $row, ?string $studentNumber, string $message): array
    {
        return [
            'row' => $row,
            'student_number' => $studentNumber,
            'message' => $message,
        ];
    }
}
