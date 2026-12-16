<?php

namespace Database\Seeders;

use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketCategoryApprovalTemplate;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Seeds the real administrative service categories and their departmental
 * approval chains (data-driven — the application logic never hardcodes a chain).
 *
 * Chains marked "document-confirmed" come directly from the college's
 * administrative-services document. Chains marked "pending confirmation"
 * only have their category seeded; templates will be added once the exact
 * department sequence is confirmed.
 */
class ApprovalChainSeeder extends Seeder
{
    use WithoutModelEvents;

    /** @var array<string, string> slug => canonical department name */
    private const DEPARTMENTS = [
        'admissions' => 'Admissions & Registration',
        'academic_affairs' => 'Academic Affairs',
        'finance' => 'Finance',
        'library' => 'Library',
        'quality' => 'Quality',
        'dean' => "Dean's Office",
    ];

    public function run(): void
    {
        // Ensure the departments referenced by service chains exist.
        foreach (self::DEPARTMENTS as $name) {
            Department::query()->firstOrCreate(['name' => $name]);
        }

        // Real administrative services (categories) from the college document.
        $serviceCategories = [
            'clearance',
            'withdrawal',
            'deferral',
            'excuse_from_study',
            'enrollment_certificate',
            'academic_transcript',
            're_enrollment',
            'update_student_data',
            'student_summons',
        ];

        foreach ($serviceCategories as $name) {
            TicketCategory::query()->firstOrCreate(['name' => $name]);
        }

        // ────────────────────────────────────────────────────────────────────────
        // STAGE 1 (current): single-step enrollment_certificate only.
        // Build order requires testing template → materialize → approve end to end
        // on the simple case BEFORE expanding to complex multi-step chains.
        // ────────────────────────────────────────────────────────────────────────
        // Enrollment certificate (طلب إفادة انتظام): 1 step — Admissions only.
        $this->wireChain('enrollment_certificate', [
            ['admissions', 'Admissions & Registration', true],
        ]);

        // ────────────────────────────────────────────────────────────────────────
        // STAGE 2 (deferred until simple case is confirmed working):
        // Document-confirmed approval chains — uncomment after end-to-end test.
        // ────────────────────────────────────────────────────────────────────────
        // Deferral (التأجيل عن الدراسة): Admissions → Academic Affairs.
        // $this->wireChain('deferral', [
        //     ['admissions', 'Admissions & Registration', false],
        //     ['academic_affairs', 'Academic Affairs', true],
        // ]);
        //
        // // Excuse from study: same pattern as deferral.
        // $this->wireChain('excuse_from_study', [
        //     ['admissions', 'Admissions & Registration', false],
        //     ['academic_affairs', 'Academic Affairs', true],
        // ]);
        //
        // // Clearance (إخلاء طرف): 5 sequential department approvals, then a final
        // // approval from the College Dean / Admissions Manager.
        // $this->wireChain('clearance', [
        //     ['admissions', 'Admissions & Registration', false],
        //     ['academic_affairs', 'Academic Affairs', false],
        //     ['finance', 'Finance', false],
        //     ['library', 'Library', false],
        //     ['quality', 'Quality', false],
        //     ['dean', "Dean's Office / Admissions Manager (final approval)", true],
        // ]);
        //
        // // Academic transcript (طلب السجل الأكاديمي): fee (100 SAR + tax) must be
        // // paid before Finance's step — has_paid_fee boolean gate on academic_transcript_requests.
        // $this->wireChain('academic_transcript', [
        //     ['admissions', 'Admissions & Registration', false],
        //     ['academic_affairs', 'Academic Affairs', false],
        //     ['finance', 'Finance', true],
        // ]);

        // ────────────────────────────────────────────────────────────────────────
        // Pending chains — categories exist, templates await document confirmation
        // ────────────────────────────────────────────────────────────────────────
        // withdrawal            → TBD
        // re_enrollment         → TBD
        // update_student_data   → TBD
        // student_summons       → TBD
    }

    private function wireChain(string $categoryName, array $steps): void
    {
        $category = TicketCategory::query()->where('name', $categoryName)->first();
        if (!$category) {
            return;
        }

        $order = 1;
        foreach ($steps as [$slug, $label, $isFinal]) {
            $departmentName = self::DEPARTMENTS[$slug] ?? $slug;
            $department = Department::query()->where('name', $departmentName)->first();
            if (!$department) {
                continue;
            }

            TicketCategoryApprovalTemplate::query()->updateOrCreate(
                ['category_id' => $category->id, 'step_order' => $order],
                [
                    'department_id' => $department->id,
                    'label' => $label,
                    'is_final' => (bool) $isFinal,
                ]
            );

            $order++;
        }
    }
}
