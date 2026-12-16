<?php

namespace Database\Seeders;

use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketCategoryApprovalTemplate;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Fills the Arabic names (name_ar) of the seeded ticket categories and departments.
 *
 * Only empty values are filled, so names an admin has already edited are never
 * overwritten. Safe to run repeatedly.
 */
class ArabicNamesSeeder extends Seeder
{
    use WithoutModelEvents;

    /** @var array<string, string> category name (key) => Arabic name */
    private const CATEGORIES = [
        'academic' => 'أكاديمي',
        'financial' => 'مالي',
        'registration' => 'التسجيل',
        'training' => 'التدريب',
        'it_support' => 'الدعم التقني',
        'administrative' => 'إداري',
        'appeal' => 'تظلم',
        'document_request' => 'طلب وثيقة',
        'clearance' => 'إخلاء طرف',
        'withdrawal' => 'الانسحاب',
        'deferral' => 'التأجيل عن الدراسة',
        'excuse_from_study' => 'الاعتذار عن الدراسة',
        'enrollment_certificate' => 'إفادة انتظام',
        'academic_transcript' => 'السجل الأكاديمي',
        're_enrollment' => 'إعادة القيد',
        'update_student_data' => 'تحديث بيانات الطالب',
        'student_summons' => 'استدعاء طالب',
    ];

    /** @var array<string, string> department name => Arabic name */
    private const DEPARTMENTS = [
        'Academic Affairs' => 'الشؤون الأكاديمية',
        'Finance' => 'المالية',
        'Registration' => 'التسجيل',
        'IT Support' => 'الدعم التقني',
        'Training' => 'التدريب',
        'Administration' => 'الإدارة',
        'Library' => 'المكتبة',
        'Student Services' => 'خدمات الطلاب',
        'Admissions & Registration' => 'القبول والتسجيل',
        'Quality' => 'الجودة',
        "Dean's Office" => 'مكتب العميد',
    ];

    public function run(): void
    {
        if (Schema::hasColumn('ticket_categories', 'name_ar')) {
            foreach (self::CATEGORIES as $name => $nameAr) {
                TicketCategory::query()
                    ->where('name', $name)
                    ->where(fn ($q) => $q->whereNull('name_ar')->orWhere('name_ar', ''))
                    ->update(['name_ar' => $nameAr]);
            }
        }

        if (Schema::hasColumn('departments', 'name_ar')) {
            foreach (self::DEPARTMENTS as $name => $nameAr) {
                Department::query()
                    ->where('name', $name)
                    ->where(fn ($q) => $q->whereNull('name_ar')->orWhere('name_ar', ''))
                    ->update(['name_ar' => $nameAr]);
            }
        }

        // Approval-step labels seeded with a department name (e.g. "Admissions & Registration").
        if (Schema::hasColumn('ticket_category_approval_templates', 'label_ar')) {
            foreach (self::DEPARTMENTS as $name => $nameAr) {
                TicketCategoryApprovalTemplate::query()
                    ->where('label', $name)
                    ->where(fn ($q) => $q->whereNull('label_ar')->orWhere('label_ar', ''))
                    ->update(['label_ar' => $nameAr]);
            }
        }
    }
}
