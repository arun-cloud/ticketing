<?php

namespace App\Modules\Registration\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CourseCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class CoursesController extends Controller
{
    /**
     * GET /api/courses
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $isArabic = app()->getLocale() === 'ar';
        $studentProfile = $user?->studentProfile;
        $userRole = strtolower((string) ($user?->role ?? ''));
        $normalizedRole = match ($userRole) {
            'student' => 'student',
            'admin' => 'admin',
            default => 'staff',
        };
        $isStudent = $normalizedRole === 'student';

        $programName = trim((string) ($studentProfile?->program_name ?? $studentProfile?->program ?? ''));

        $query = CourseCatalog::query();

        if ($isStudent && $programName !== '') {
            $query->whereRaw('LOWER(TRIM(program_name)) = ?', [mb_strtolower($programName)]);
        }

        if ($isStudent && $programName === '') {
            return response()->json([
                'data' => [],
                'meta' => [
                    'program_name' => null,
                    'filtered_for_student' => true,
                    'message' => 'Student profile program is not set.',
                ],
            ]);
        }

        $courses = $query
            ->orderBy('year')
            ->orderBy('semester')
            ->orderBy('code')
            ->get([
                'id',
                'code',
                'title',
                ...(Schema::hasColumn('course_catalog', 'title_ar') ? ['title_ar'] : []),
                'credit_hours',
                'program_name',
                ...(Schema::hasColumn('course_catalog', 'program_name_ar') ? ['program_name_ar'] : []),
                'year',
                'semester',
            ]);

        return response()->json([
            'data' => $courses->map(function (CourseCatalog $c) use ($isArabic) {
                $titleEn = (string) $c->title;
                $titleAr = Schema::hasColumn('course_catalog', 'title_ar') ? (string) ($c->title_ar ?? '') : '';
                $programNameEn = (string) ($c->program_name ?? '');
                $programNameAr = Schema::hasColumn('course_catalog', 'program_name_ar') ? (string) ($c->program_name_ar ?? '') : '';

                return [
                    'id' => (int) $c->id,
                    'code' => (string) $c->code,
                    'title' => $isArabic && $titleAr !== '' ? $titleAr : $titleEn,
                    'title_en' => $titleEn,
                    'title_ar' => $titleAr,
                    'credit_hours' => $c->credit_hours !== null ? (int) $c->credit_hours : null,
                    'program_name' => $isArabic && $programNameAr !== '' ? $programNameAr : $programNameEn,
                    'program_name_en' => $programNameEn,
                    'program_name_ar' => $programNameAr,
                    'year' => $c->year !== null ? (int) $c->year : null,
                    'semester' => $c->semester !== null ? (int) $c->semester : null,
                ];
            }),
            'meta' => [
                'program_name' => $programName !== '' ? $programName : null,
                'filtered_for_student' => $isStudent,
            ],
        ]);
    }
}
