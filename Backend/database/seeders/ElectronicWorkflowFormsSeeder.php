<?php

namespace Database\Seeders;

use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketCategoryApprovalTemplate;
use Illuminate\Database\Seeder;

/**
 * The six forms of the college's electronic workflow document ("خطوات سير العمل الإلكتروني"),
 * built only from existing building blocks (categories, chains, payment / acknowledgement steps).
 *
 * Staff-initiated (opened by Academic Affairs about a student):
 *   academic_warning, academic_dismissal_warning : Dean → student acknowledgement → Student Services
 *   dismissal_decision, enrollment_withdrawal     : Dean → Admissions & Registration
 * Student-initiated:
 *   grade_review  : Finance (payment confirmation) → Academic Affairs (review with the exam committee)
 *   exam_absence  : Academic Affairs (documents) → Examinations Committee (decision)
 *
 * Safe to run more than once: an existing form is left untouched (admins may have edited it).
 *   php artisan db:seed --class=ElectronicWorkflowFormsSeeder
 */
class ElectronicWorkflowFormsSeeder extends Seeder
{
    public function run(): void
    {
        $dept = fn (string $name, string $nameAr) => Department::query()->firstOrCreate(['name' => $name], ['name_ar' => $nameAr]);

        $academic = $dept('Academic Affairs', 'الشؤون الأكاديمية');
        $dean = $dept("Dean's Office", 'مكتب العميد');
        $studentServices = $dept('Student Services', 'الدعم الطلابي');
        $admissions = $dept('Admissions & Registration', 'القبول والتسجيل');
        $finance = $dept('Finance', 'المالية');
        $examCommittee = $dept('Examinations Committee', 'لجنة الاختبارات');

        $ack = ['step_type' => 'student_acknowledgement'];

        $this->form('academic_warning', 'الإنذار الأكاديمي', 'staff', $academic, [
            [$dean, 'Dean review & approval', 'مراجعة واعتماد العميد'],
            [null, 'Student acknowledgement', 'تأكيد اطلاع الطالب', $ack],
            [$studentServices, 'Student support follow-up', 'متابعة الدعم الطلابي'],
        ]);

        $this->form('academic_dismissal_warning', 'الإنذار بالفصل الأكاديمي', 'staff', $academic, [
            [$dean, 'Dean approval', 'اعتماد العميد'],
            [null, 'Student acknowledgement', 'تأكيد اطلاع الطالب', $ack],
            [$studentServices, 'Student support follow-up', 'متابعة الدعم الطلابي'],
        ]);

        $this->form('dismissal_decision', 'قرار الفصل', 'staff', $academic, [
            [$dean, 'Dean approval', 'اعتماد العميد'],
            [$admissions, 'Admissions & Registration processing', 'معالجة القبول والتسجيل'],
        ]);

        $this->form('enrollment_withdrawal', 'نموذج طي القيد', 'staff', $academic, [
            [$dean, 'Dean approval', 'اعتماد العميد'],
            [$admissions, 'Admissions & Registration processing', 'معالجة القبول والتسجيل'],
        ]);

        $this->form('grade_review', 'نموذج مراجعة الدرجة', 'student', null, [
            [$finance, 'Fee payment confirmation', 'تأكيد سداد الرسوم', ['requires_payment' => true]],
            [$academic, 'Review with the examinations committee', 'المراجعة مع لجنة الاختبارات'],
        ], [
            'Pay the grade review fee, then upload the payment receipt to this request. After the review you will be asked to visit the Academic Affairs office to see the details.',
            'يرجى سداد رسوم مراجعة الدرجة ثم رفع إيصال السداد على هذا الطلب. بعد انتهاء المراجعة سيتم إبلاغك بمراجعة مكتب الشؤون الأكاديمية للاطلاع على التفاصيل.',
        ]);

        $this->form('exam_absence', 'نموذج غياب عن اختبار', 'student', null, [
            [$academic, 'Documents check', 'التحقق من اكتمال المستندات'],
            [$examCommittee, 'Committee decision', 'قرار اللجنة المختصة'],
        ], [
            'Attach your excuse (e.g. a medical report). The committee will study it and you will be notified of the decision.',
            'يرجى إرفاق العذر (مثل التقرير الطبي). ستدرس اللجنة المختصة العذر وسيتم إشعارك بنص القرار.',
        ]);
    }

    /**
     * @param array<int, array{0: ?Department, 1: string, 2: string, 3?: array}> $steps
     * @param array{0: string, 1: string}|null $instruction [en, ar]
     */
    private function form(string $key, string $nameAr, string $initiator, ?Department $initiatorDepartment, array $steps, ?array $instruction = null): void
    {
        if (TicketCategory::query()->where('name', $key)->exists()) {
            return; // keep whatever the admin has configured
        }

        $category = TicketCategory::query()->create([
            'name' => $key,
            'name_ar' => $nameAr,
            'initiator' => $initiator,
            'initiator_department_id' => $initiatorDepartment?->id,
            'student_instruction' => $instruction[0] ?? null,
            'student_instruction_ar' => $instruction[1] ?? null,
        ]);

        foreach (array_values($steps) as $i => $step) {
            [$department, $label, $labelAr] = $step;
            TicketCategoryApprovalTemplate::query()->create(array_merge([
                'category_id' => $category->id,
                'step_order' => $i + 1,
                'department_id' => $department?->id,
                'gender_mode' => 'any',
                'label' => $label,
                'label_ar' => $labelAr,
                'step_type' => 'approval',
            ], $step[3] ?? []));
        }
    }
}
