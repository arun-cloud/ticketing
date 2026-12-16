<?php

namespace App\Modules\Ticketing\Http\Resources;

use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketClosureService;
use App\Modules\Ticketing\Services\TicketPaymentService;
use App\Services\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Ticket $ticket */
        $ticket = $this->resource;
        $isArabic = app()->getLocale() === 'ar';
        $departmentRelation = $ticket->getRelationValue('department');
        $departmentEn = (string) ($departmentRelation?->name ?? '');
        $departmentAr = (string) ($departmentRelation?->name_ar ?? '');

        if ($departmentEn === '' || $departmentAr === '') {
            $pendingStep = $ticket->relationLoaded('approvalSteps')
                ? $ticket->approvalSteps
                    ->where('status', 'pending')
                    ->sortBy('step_order')
                    ->first()
                : $ticket->approvalSteps()
                    ->where('status', 'pending')
                    ->orderBy('step_order')
                    ->with('department')
                    ->first();

            $stepDepartment = $pendingStep?->getRelationValue('department')
                ?? $pendingStep?->department;

            if ($departmentEn === '') {
                $departmentEn = (string) ($stepDepartment?->name ?? '');
            }
            if ($departmentAr === '') {
                $departmentAr = (string) ($stepDepartment?->name_ar ?? '');
            }
        }

        if ($departmentEn === '') {
            $departmentEn = (string) ($ticket->department ?? '');
        }

        $departmentLabel = $isArabic && $departmentAr !== '' ? $departmentAr : $departmentEn;

        // SLA target from admin settings (cached); a real due_date always wins.
        $slaHours = SystemSettings::slaHoursFor($ticket->priority);
        $dueDate = $ticket->due_date
            ?? ($ticket->created_at ? $ticket->created_at->copy()->addHours($slaHours) : null);

        return [
            'id' => (string) $ticket->id,
            'ticketNumber' => $ticket->ticket_number,

            // An auto title (none was typed) is the service name in the viewer's language.
            'title' => $this->displayTitle($ticket, $request),
            'titleIsAuto' => (bool) $ticket->title_is_auto,
            'batchId' => $ticket->batch_id,
            'description' => $ticket->description,

            'category' => $ticket->category,
            ...$this->categoryNames((string) $ticket->category, $request),
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'isEscalated' => \App\Modules\Ticketing\Models\TicketEvent::query()
                ->where('ticket_id', $ticket->id)
                ->where('event_type', 'escalated')
                ->exists(),

            'department' => $departmentLabel,
            'departmentEn' => $departmentEn,
            'departmentAr' => $departmentAr,

            // Who opened it. Students don't see which staff member opened a staff-initiated form.
            'createdBy' => $ticket->createdBy && !($request->user()?->isStudent() && $ticket->isStaffInitiated()) ? [
                'id' => (string) $ticket->createdBy->id,
                'name' => $ticket->createdBy->name,
                'email' => $ticket->createdBy->email,
                'role' => $ticket->createdBy->role,
                'department' => $ticket->createdBy->department,
                'avatar' => $ticket->createdBy->avatar_url,
                'studentId' => $ticket->createdBy->student_id,
            ] : null,

            // The student the ticket is about (same as createdBy for student-opened tickets).
            'student' => $ticket->student ? $this->studentPayload($ticket->student) : null,
            'origin' => $ticket->origin ?? 'student',
            'studentVisibleAt' => $ticket->student_visible_at?->toIso8601String(),
            'studentAcknowledgedAt' => $ticket->student_acknowledged_at?->toIso8601String(),
            // True when the ticket is waiting for the student to confirm reading it.
            'awaitingAcknowledgement' => $this->awaitingAcknowledgement($ticket),

            'assignedTo' => $ticket->assignedTo ? [
                'id' => (string) $ticket->assignedTo->id,
                'name' => $ticket->assignedTo->name,
                'email' => $ticket->assignedTo->email,
                'role' => $ticket->assignedTo->role,
                'department' => $ticket->assignedTo->department,
                'avatar' => $ticket->assignedTo->avatar_url,
                'studentId' => $ticket->assignedTo->student_id,
            ] : null,

            'attachments' => TicketAttachmentResource::collection($ticket->attachments),
            // SECURITY: internal (staff-only) comments are never sent to students.
            'comments' => TicketCommentResource::collection(
                $request->user()?->isStudent()
                    ? $ticket->comments->where('is_internal', false)->values()
                    : $ticket->comments
            ),
            'approvalChain' => TicketApprovalStepResource::collection($ticket->approvalSteps),
            'registrationRequest' => $ticket->relationLoaded('registrationRequest') && $ticket->registrationRequest ? [
                'action' => (string) $ticket->registrationRequest->action,
                'courseId' => $ticket->registrationRequest->course_id ? (string) $ticket->registrationRequest->course_id : null,
                'swapWithCourseId' => $ticket->registrationRequest->swap_with_course_id ? (string) $ticket->registrationRequest->swap_with_course_id : null,
            ] : null,
            'permissions' => $this->viewerPermissions($ticket, $request),
            'payment' => $ticket->relationLoaded('payment') && $ticket->payment
                ? $this->paymentPayload($ticket, $request)
                : null,
            'periodDetail' => $ticket->relationLoaded('periodDetail') && $ticket->periodDetail ? [
                'periodStartDate' => $ticket->periodDetail->period_start_date
                    ? optional($ticket->periodDetail->period_start_date)->toDateString()
                    : null,
                'periodEndDate' => $ticket->periodDetail->period_end_date
                    ? optional($ticket->periodDetail->period_end_date)->toDateString()
                    : null,
            ] : null,
            'tags' => [],

            'createdAt' => optional($ticket->created_at)->toIso8601String(),
            'updatedAt' => optional($ticket->updated_at)->toIso8601String(),
            'dueDate' => $dueDate ? $dueDate->toIso8601String() : null,
            'slaHours' => $slaHours,
        ];
    }

    /**
     * The category's display names from the database, so any category (including ones admins add
     * later) shows in the right language. Looked up once per request, not once per ticket.
     */
    private function categoryNames(string $category, Request $request): array
    {
        $map = $request->attributes->get('ticketCategoryNames');
        if ($map === null) {
            $map = [];
            foreach (\App\Modules\Ticketing\Models\TicketCategory::query()->get() as $c) {
                $names = ['categoryNameEn' => (string) $c->name, 'categoryNameAr' => (string) ($c->name_ar ?? '')];
                $map[(string) $c->name] = $names;
                if ($c->code) {
                    $map[(string) $c->code] = $names;
                }
            }
            $request->attributes->set('ticketCategoryNames', $map);
        }

        return $map[$category] ?? ['categoryNameEn' => $category, 'categoryNameAr' => ''];
    }

    private function displayTitle($ticket, Request $request): string
    {
        if (!$ticket->title_is_auto) {
            return (string) $ticket->title;
        }

        $names = $this->categoryNames((string) $ticket->category, $request);

        return app()->getLocale() === 'ar' && $names['categoryNameAr'] !== ''
            ? $names['categoryNameAr']
            : \Illuminate\Support\Str::headline($names['categoryNameEn']);
    }

    private function studentPayload($student): array
    {
        $profile = $student->studentProfile;

        return [
            'id' => (string) $student->id,
            'name' => $student->name,
            'email' => $student->email,
            'studentId' => $student->student_id,
            'avatar' => $student->avatar_url,
            'program' => $profile?->program,
            'mobile' => $profile?->mobile,
            'nationalId' => $profile?->national_id,
        ];
    }

    private function awaitingAcknowledgement($ticket): bool
    {
        if (in_array((string) $ticket->status, ['approved', 'closed', 'cancelled', 'rejected'], true)) {
            return false;
        }

        $steps = $ticket->relationLoaded('approvalSteps') ? $ticket->approvalSteps : $ticket->approvalSteps()->get();
        $current = $steps->sortBy('step_order')->firstWhere('status', 'pending');

        return (bool) $current?->isStudentAcknowledgement();
    }

    /**
     * What the current (staff) user may do on this ticket — computed with the exact checks the
     * API enforces, so the admin UI shows only actions that will succeed.
     */
    private function viewerPermissions($ticket, Request $request): array
    {
        $none = ['canApprove' => false, 'canAssign' => false, 'canEscalate' => false, 'canClose' => false, 'canReopen' => false, 'canAttach' => false];
        $user = $request->user();
        if (!$user || $user->isStudent()) {
            return $none;
        }

        $closure = app(TicketClosureService::class);
        $open = !in_array((string) $ticket->status, ['approved', 'closed', 'cancelled'], true);
        $step = $open ? app(\App\Modules\Ticketing\Services\TicketAssignmentService::class)->currentStep($ticket) : null;
        if ($step) {
            $step->setRelation('ticket', $ticket);
        }

        return [
            'canApprove' => $step !== null
                && app(\App\Modules\Ticketing\Services\TicketApprovalService::class)->canUserActOnStep($step, $user),
            'canAssign' => $open && $user->canPerform('tickets.assign'),
            'canEscalate' => $open && $user->canPerform('tickets.escalate'),
            'canClose' => $closure->canClose($ticket, $user),
            'canReopen' => $closure->canReopen($ticket, $user),
            // Staff can add files until the ticket is closed — including after the final approval.
            'canAttach' => !in_array((string) $ticket->status, ['closed', 'cancelled'], true),
        ];
    }

    /**
     * Payment state for chains with a "requires payment" step. `canManage` / `atPaymentStep` are
     * computed server-side for the current user so the UI never has to guess.
     * Null when the ticket's chain has no payment step.
     */
    private function paymentPayload($ticket, Request $request): ?array
    {
        $payments = app(TicketPaymentService::class);
        $step = $payments->paymentStep($ticket);
        if (!$step) {
            return null;
        }

        $payment = $ticket->payment;
        $user = $request->user();
        $isStaff = $user && !$user->isStudent();
        $confirmedBy = $isStaff && $payment->confirmed_by ? $payment->confirmedBy : null;
        $isArabic = app()->getLocale() === 'ar';
        $department = $step->department;

        return [
            'paid' => (bool) $payment->paid,
            'confirmedAt' => $payment->confirmed_at?->toIso8601String(),
            'confirmedBy' => $confirmedBy ? ['id' => (string) $confirmedBy->id, 'name' => $confirmedBy->name] : null,
            'stepOrder' => (int) $step->step_order,
            'departmentName' => $department
                ? ($isArabic && $department->name_ar ? $department->name_ar : $department->name)
                : null,
            'atPaymentStep' => $payments->isAtPaymentStep($ticket),
            'canManage' => $isStaff && $payments->canManage($ticket, $user),
        ];
    }
}
