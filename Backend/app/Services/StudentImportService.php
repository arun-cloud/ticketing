<?php

namespace App\Services;

use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Bulk student data, from the college's student export. Column names:
 *   required: st_id (academic number), st_name, email, nat_id
 *   optional: st_name_ar, gender, birth_date, mob_numb, nationality, prog_desc, status_desc
 *
 * New students get an account whose first password is their national ID. Students already in the
 * system (matched by academic number, then email) have their data refreshed — their password,
 * status and roles are never touched, so re-uploading a file is safe.
 */
class StudentImportService
{
    public const COLUMNS = ['st_id', 'st_name', 'st_name_ar', 'email', 'nat_id', 'gender', 'birth_date', 'mob_numb', 'nationality', 'prog_desc', 'status_desc'];
    public const REQUIRED = ['st_id', 'st_name', 'email', 'nat_id'];
    public const MAX_ROWS = 5000;

    /**
     * Validate without saving anything.
     *
     * @param array<int, array<string, string>> $rows
     * @return array{total:int, create:int, update:int, errors:array<int, array{row:int, studentId:string, code:string, message:string}>, missingColumns:array<int,string>, validRows:array<int, array<string,string>>}
     */
    public function preview(array $rows): array
    {
        $missing = $this->missingColumns($rows);
        if ($missing !== []) {
            return ['total' => count($rows), 'create' => 0, 'update' => 0, 'errors' => [], 'missingColumns' => $missing, 'validRows' => []];
        }

        [$valid, $errors] = $this->validate($rows);

        $update = 0;
        foreach ($valid as $row) {
            if ($this->findExisting($row)) {
                $update++;
            }
        }

        return [
            'total' => count($rows),
            'create' => count($valid) - $update,
            'update' => $update,
            'errors' => $errors,
            'missingColumns' => [],
            'validRows' => $valid,
        ];
    }

    /**
     * Save every valid row (invalid rows are reported and skipped).
     *
     * @param array<int, array<string, string>> $rows
     * @return array{created:int, updated:int, errors:array<int, array{row:int, studentId:string, code:string, message:string}>}
     */
    public function import(array $rows): array
    {
        [$valid, $errors] = $this->validate($rows);
        $result = $this->saveRows($valid);
        $errors = array_merge($errors, $result['errors']);
        usort($errors, fn ($a, $b) => $a['row'] <=> $b['row']);

        return ['created' => $result['created'], 'updated' => $result['updated'], 'errors' => $errors];
    }

    /**
     * Save rows already checked by preview() (one batch of a chunked upload).
     *
     * @param array<int, array<string, string>> $rows
     * @return array{created:int, updated:int, errors:array<int, array>}
     */
    public function saveRows(array $rows): array
    {
        $errors = [];
        $studentRoleId = Role::query()->where('name', 'student')->value('id');
        $created = 0;
        $updated = 0;

        foreach ($rows as $number => $row) {
            try {
                $isNew = DB::transaction(fn () => $this->saveRow($row, $studentRoleId));
                $isNew ? $created++ : $updated++;
            } catch (\Throwable $e) {
                report($e);
                $errors[] = $this->error($number, $row, 'save_failed', 'This row could not be saved.');
            }
        }

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    /** @return array<int,string> */
    private function missingColumns(array $rows): array
    {
        $first = reset($rows);

        return $first === false ? [] : array_values(array_diff(self::REQUIRED, array_keys($first)));
    }

    /** @return array{0: array<int, array<string,string>>, 1: array<int, array>} */
    private function validate(array $rows): array
    {
        $valid = [];
        $errors = [];
        $seenIds = [];
        $seenEmails = [];

        foreach ($rows as $number => $row) {
            $row['email'] = Str::lower(trim($row['email'] ?? ''));
            $studentId = trim($row['st_id'] ?? '');

            $empty = array_filter(self::REQUIRED, fn ($column) => trim($row[$column] ?? '') === '');
            if ($empty !== []) {
                $errors[] = $this->error($number, $row, 'missing_fields', 'Missing: ' . implode(', ', $empty));
                continue;
            }
            if (!filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = $this->error($number, $row, 'invalid_email', 'Invalid email address.');
                continue;
            }
            if (isset($seenIds[$studentId]) || isset($seenEmails[$row['email']])) {
                $errors[] = $this->error($number, $row, 'duplicate_in_file', 'This student appears more than once in the file.');
                continue;
            }

            $existing = $this->findExisting($row);
            if ($existing && !$existing->isStudent()) {
                $errors[] = $this->error($number, $row, 'not_a_student', 'This email belongs to a staff account.');
                continue;
            }
            // Matched by email but a different academic number: never silently re-number someone.
            if ($existing && $existing->student_id && (string) $existing->student_id !== $studentId) {
                $errors[] = $this->error($number, $row, 'id_conflict', 'This email belongs to a student with a different academic number.');
                continue;
            }
            if ($existing && $row['email'] !== Str::lower((string) $existing->email)
                && User::query()->where('email', $row['email'])->exists()) {
                $errors[] = $this->error($number, $row, 'email_taken', 'This email is already used by another account.');
                continue;
            }

            $seenIds[$studentId] = true;
            $seenEmails[$row['email']] = true;
            $valid[$number] = $row;
        }

        return [$valid, $errors];
    }

    private function findExisting(array $row): ?User
    {
        return User::query()->where('student_id', trim($row['st_id']))->first()
            ?? User::query()->where('email', $row['email'])->first();
    }

    /** @return bool true when a new account was created */
    private function saveRow(array $row, ?int $studentRoleId): bool
    {
        $user = $this->findExisting($row);
        $isNew = $user === null;
        $nationalId = trim($row['nat_id']);

        if ($isNew) {
            $user = User::query()->create([
                'name' => trim($row['st_name']),
                'email' => $row['email'],
                'password' => Hash::make($nationalId),
                'role' => 'student',
                'status' => 'active',
                'student_id' => trim($row['st_id']),
                'gender' => $this->gender($row['gender'] ?? ''),
            ]);
            if ($studentRoleId) {
                $user->roles()->syncWithoutDetaching([$studentRoleId]);
            }
        } else {
            $user->update([
                'name' => trim($row['st_name']),
                'email' => $row['email'],
                'student_id' => trim($row['st_id']),
                'gender' => $this->gender($row['gender'] ?? '') ?? $user->gender,
            ]);
        }

        // Optional columns left empty keep what the profile already has.
        $profile = array_filter([
            'national_id' => $nationalId,
            'name_ar' => trim($row['st_name_ar'] ?? ''),
            'gender' => $this->gender($row['gender'] ?? ''),
            'birth_date' => $this->date($row['birth_date'] ?? ''),
            'mobile' => trim($row['mob_numb'] ?? ''),
            'nationality' => trim($row['nationality'] ?? ''),
            'program' => trim($row['prog_desc'] ?? ''),
            'status_desc' => trim($row['status_desc'] ?? ''),
        ], fn ($value) => $value !== null && $value !== '');

        StudentProfile::query()->updateOrCreate(['user_id' => $user->id], $profile);

        return $isNew;
    }

    private function gender(string $value): ?string
    {
        $v = Str::lower(trim($value));

        return match (true) {
            in_array($v, ['m', 'male', 'ذكر'], true) => 'male',
            in_array($v, ['f', 'female', 'أنثى', 'انثى'], true) => 'female',
            default => null,
        };
    }

    /** Excel serial number, or any date text PHP can read. */
    private function date(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return gmdate('Y-m-d', (int) (((float) $value - 25569) * 86400));
        }

        $parsed = date_parse($value);

        return $parsed['error_count'] === 0 && checkdate((int) $parsed['month'], (int) $parsed['day'], (int) $parsed['year'])
            ? sprintf('%04d-%02d-%02d', $parsed['year'], $parsed['month'], $parsed['day'])
            : null;
    }

    private function error(int $number, array $row, string $code, string $message): array
    {
        return ['row' => $number, 'studentId' => trim($row['st_id'] ?? ''), 'code' => $code, 'message' => $message];
    }
}
