<?php

namespace App\Modules\Ticketing\Http\Resources;

use App\Modules\Ticketing\Models\TicketApprovalStep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketApprovalStepResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var TicketApprovalStep $step */
        $step = $this->resource;
        $isArabic = app()->getLocale() === 'ar';
        // PRIVACY: students see the department and status of each step, not which staff
        // member is assigned to or acted on it (no staff names, emails or roles).
        $hideStaff = (bool) $request->user()?->isStudent();
        $approver = $hideStaff ? null : $step->approver;
        $department = $step->department;
        $actionedBy = $hideStaff ? null : $step->actionedBy;
        $departmentNameEn = (string) ($department?->name ?? '');
        $departmentNameAr = (string) ($department?->name_ar ?? '');
        $departmentName = $isArabic && $departmentNameAr !== '' ? $departmentNameAr : $departmentNameEn;

        return [
            'id' => (string) $step->id,
            'stepOrder' => $step->step_order,
            'department' => $department ? [
                'id' => (string) $department->id,
                'name' => $departmentName,
                'nameEn' => $departmentNameEn,
                'nameAr' => $departmentNameAr,
            ] : null,
            'approver' => $approver ? [
                'id' => (string) $approver->id,
                'name' => $approver->name,
                'email' => $approver->email,
                'role' => $approver->role,
                'department' => $approver->department,
                'avatar' => null,
                'studentId' => $approver->student_id,
            ] : null,
            'actionedBy' => $actionedBy ? [
                'id' => (string) $actionedBy->id,
                'name' => $actionedBy->name,
                'email' => $actionedBy->email,
                'role' => $actionedBy->role,
                'department' => $actionedBy->department,
            ] : null,
            'status' => $step->status,
            'requiresPayment' => (bool) $step->requires_payment,
            'stepType' => $step->step_type ?: 'approval',
            'comment' => $step->comment,
            'actionedAt' => $step->actioned_at ? optional($step->actioned_at)->toIso8601String() : null,
        ];
    }
}
