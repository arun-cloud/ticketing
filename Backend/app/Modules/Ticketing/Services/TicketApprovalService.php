<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Exceptions\TicketApprovalException;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketApprovalStep;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketCategoryApprovalTemplate;
use App\Modules\Ticketing\Models\TicketEvent;
use Illuminate\Support\Facades\Schema;

class TicketApprovalService
{
    public function escalate(Ticket $ticket, User $actor, ?string $reason): void
    {
        TicketEvent::create([
            'ticket_id' => $ticket->id,
            'actor_user_id' => $actor->id,
            'event_type' => 'escalated',
            'metadata' => ['reason' => $reason],
        ]);

        $ticket->update(['priority' => 'high']);

        app(\App\Services\AuditLogService::class)->record(
            $actor,
            'TICKET_ESCALATED',
            'ticket',
            (string) $ticket->id,
            $ticket->ticket_number,
            'Ticket priority was escalated.',
            ['reason' => $reason],
        );
    }

    /**
     * Materialize the approval chain for a newly-created ticket from its category's
     * approval template. Fully data-driven — no per-category branching here.
     *
     * Inactive chains and categories without a template get no approval steps.
     */
    public function materializeSteps(Ticket $ticket): void
    {
        $category = TicketCategory::query()
            ->where(function ($q) use ($ticket) {
                if (Schema::hasColumn('ticket_categories', 'code')) {
                    $q->where('code', $ticket->category)
                        ->orWhere('name', $ticket->category);
                } else {
                    $q->where('name', $ticket->category);
                }
            })
            ->first();

        if (!$category?->approval_chain_active) {
            return;
        }

        $templates = TicketCategoryApprovalTemplate::query()
            ->where('category_id', $category->id)
            ->orderBy('step_order')
            ->get();

        foreach ($templates as $template) {
            TicketApprovalStep::query()->create([
                'ticket_id' => $ticket->id,
                'step_order' => $template->step_order,
                'department_id' => $template->department_id,
                'approver_user_id' => $template->approver_user_id,
                'gender_mode' => $template->gender_mode ?? $this->resolveLegacyGenderMode($template->gender),
                'gender' => $template->gender,
                'requires_payment' => (bool) $template->requires_payment,
                'step_type' => $template->step_type ?: TicketApprovalStep::TYPE_APPROVAL,
                'status' => 'pending',
            ]);
        }
    }

    /**
     * Approve a specific step, advancing the chain sequentially.
     *
     * @throws TicketApprovalException
     */
    public function approveStep(TicketApprovalStep $step, User $approver, ?string $comment = null): array
    {
        $this->assertAuthorized($step, $approver);

        if (!in_array($step->status, ['pending', 'rejected'], true)) {
            throw new TicketApprovalException('This approval step has already been actioned.');
        }

        $ticket = $step->ticket;

        // A step flagged "requires payment" waits for the payment to be confirmed.
        $this->assertPaymentConfirmed($ticket, $step);

        return $this->completeStep($step, $approver, $comment, 'APPROVAL_GRANTED', 'Approval step granted.');
    }

    /**
     * The student confirms they have read a staff-initiated ticket (academic warning, …).
     * Completes the "student acknowledgement" step and moves the chain on (e.g. to Student Support).
     *
     * @throws TicketApprovalException
     */
    public function acknowledgeStep(TicketApprovalStep $step, User $student): array
    {
        $ticket = $step->ticket;

        if (!$step->isStudentAcknowledgement() || (int) $ticket->student_user_id !== (int) $student->id || !$ticket->isVisibleToStudent()) {
            throw new TicketApprovalException('There is nothing for you to acknowledge on this ticket.', 403);
        }
        if ($step->status !== 'pending') {
            throw new TicketApprovalException('This ticket has already been acknowledged.');
        }

        $ticket->student_acknowledged_at = now();
        $ticket->save();

        return $this->completeStep($step, $student, null, 'STUDENT_ACKNOWLEDGED', 'Student acknowledged the ticket.');
    }

    /** Mark a step approved and advance the chain (next step, or the ticket is approved). */
    private function completeStep(TicketApprovalStep $step, User $actor, ?string $comment, string $auditAction, string $auditText): array
    {
        // Feature-coupled license check (see TicketCreationService). No-op
        // unless enforcement is on; disable, never destroy.
        app(\App\Modules\Licensing\LicenseService::class)->assertActive();

        $ticket = $step->ticket;
        $approver = $actor;

        $step->status = 'approved';
        $step->actioned_by = $approver->id;
        $step->actioned_at = now();
        $step->comment = $comment;
        $step->save();

        app(\App\Services\AuditLogService::class)->record(
            $approver,
            $auditAction,
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            $auditText,
            [
                'step_id' => (string) $step->id,
                'step_order' => $step->step_order,
                'department_id' => $step->department_id !== null ? (string) $step->department_id : null,
            ]
        );

        $nextStep = $this->nextPendingStep($ticket, $step->step_order);

        if ($nextStep) {
            // More steps remain — ticket stays in review.
            if (in_array($ticket->status, ['open', 'rejected'], true)) {
                $ticket->status = 'in_review';
                $ticket->save();
            }

            // The assignment belongs to the current step: release it unless the assignee can
            // also act on the next one, so the next department can see and approve the ticket.
            app(TicketAssignmentService::class)->releaseIfNotEligible($ticket, $nextStep, $approver);

            // Staff-initiated tickets become visible to the student when it's their turn to acknowledge.
            if ($nextStep->isStudentAcknowledgement()) {
                app(StudentReleaseService::class)->release($ticket, $approver, 'acknowledgement_required');
            }
        } else {
            // Final step — ticket fully approved.
            $ticket->status = 'approved';
            $ticket->save();

            // A fully approved staff-initiated ticket is shown to the student (if not already).
            app(StudentReleaseService::class)->release($ticket, $approver, 'approved');

            $this->logEvent($ticket, $approver, 'ticket_approved', [
                'step_id' => $step->id,
                'step_order' => $step->step_order,
            ]);

            app(\App\Services\AuditLogService::class)->record(
                $approver,
                'TICKET_APPROVED',
                'ticket',
                (string) $ticket->id,
                $ticket->ticket_number,
                'Ticket approval step completed.',
                [
                    'step_id' => (string) $step->id,
                    'step_order' => $step->step_order,
                ]
            );
        }

        return [
            'ticket' => $ticket,
            'step' => $step,
        ];
    }

    /**
     * Reject a step. A rejection at any point rejects the whole ticket and stops the chain.
     *
     * @throws TicketApprovalException
     */
    public function rejectStep(TicketApprovalStep $step, User $approver, ?string $comment = null): array
    {
        $this->assertAuthorized($step, $approver);

        if ($step->status !== 'pending') {
            throw new TicketApprovalException('This approval step has already been actioned.');
        }

        $ticket = $step->ticket;

        $step->status = 'rejected';
        $step->actioned_by = $approver->id;
        $step->actioned_at = now();
        $step->comment = $comment;
        $step->save();

        app(\App\Services\AuditLogService::class)->record(
            $approver,
            'APPROVAL_REJECTED',
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            'Approval step rejected.',
            [
                'step_id' => (string) $step->id,
                'step_order' => $step->step_order,
                'department_id' => $step->department_id !== null ? (string) $step->department_id : null,
            ]
        );

        // Chain stops here — no auto-advance past a rejection.
        // Keep later steps pending so the chain can resume if this step is approved later.
        $ticket->status = 'rejected';
        $ticket->save();

        $this->logEvent($ticket, $approver, 'ticket_rejected', [
            'step_id' => $step->id,
            'step_order' => $step->step_order,
        ]);

        app(\App\Services\AuditLogService::class)->record(
            $approver,
            'TICKET_REJECTED',
            'ticket',
            (string) $ticket->id,
            $ticket->ticket_number,
            'Ticket approval step rejected.',
            [
                'step_id' => (string) $step->id,
                'step_order' => $step->step_order,
            ]
        );

        return [
            'ticket' => $ticket,
            'step' => $step,
        ];
    }

    /**
     * Authorization: any user with tickets.approve whose department matches the step's
     * department can action it. Organisation-wide authority (hasFullTicketAccess: the built-in
     * admin role or any role granted "view all tickets") bypasses the assignment/department checks.
     *
     * @throws TicketApprovalException
     */
    private function assertAuthorized(TicketApprovalStep $step, User $approver): void
    {
        if ($step->isStudentAcknowledgement()) {
            throw new TicketApprovalException('This step is completed by the student acknowledging the ticket.', 403);
        }

        $fullAccess = $approver->hasFullTicketAccess();

        // The approve permission is always required; org-wide visibility only lifts the
        // department/assignment restrictions below.
        if (!$approver->canPerform('tickets.approve')) {
            throw new TicketApprovalException('You are not authorized to action approval steps.', 403);
        }

        if (
            !$fullAccess
            && $step->ticket
            && $step->ticket->assigned_to !== null
            && (int) $step->ticket->assigned_to !== (int) $approver->id
        ) {
            throw new TicketApprovalException('This ticket is assigned to another staff member.', 403);
        }

        if ($step->approver_user_id !== null && (int) $step->approver_user_id !== (int) $approver->id) {
            throw new TicketApprovalException('This approval step is assigned to another approver.', 403);
        }

        if (!$fullAccess && (!$approver->department_id || !$step->department_id)) {
            throw new TicketApprovalException(
                'You are not assigned to the department that must approve this step.',
                403
            );
        }

        if (!$fullAccess && (int) $approver->department_id !== (int) $step->department_id) {
            throw new TicketApprovalException(
                'This step must be approved by the assigned department.',
                403
            );
        }

        if (!$this->isApproverEligibleForGenderMode($step, $approver)) {
            throw new TicketApprovalException('This step is restricted to an eligible staff gender.', 403);
        }
    }

    /**
     * Whether the user may action this step — exactly the rules approve/reject enforce
     * (permission, assignment, specific approver, department, gender mode).
     * Used e.g. to notify the people who must act on a ticket.
     */
    public function canUserActOnStep(TicketApprovalStep $step, User $user): bool
    {
        try {
            $this->assertAuthorized($step, $user);
            return true;
        } catch (TicketApprovalException) {
            return false;
        }
    }

    /**
     * Find the next pending step after the given step_order for a ticket.
     */
    private function nextPendingStep(Ticket $ticket, int $currentStepOrder): ?TicketApprovalStep
    {
        return TicketApprovalStep::query()
            ->where('ticket_id', $ticket->id)
            ->where('step_order', '>', $currentStepOrder)
            ->where('status', 'pending')
            ->orderBy('step_order')
            ->first();
    }

    /**
     * Gate: a step flagged "requires payment confirmation" can't be approved until the
     * ticket's payment is confirmed (see TicketPaymentService).
     *
     * @throws TicketApprovalException
     */
    private function assertPaymentConfirmed(Ticket $ticket, TicketApprovalStep $step): void
    {
        if (app(TicketPaymentService::class)->blocksApproval($ticket, $step)) {
            throw new TicketApprovalException(
                'The payment must be confirmed before this step can be approved.'
            );
        }
    }

    private function logEvent(Ticket $ticket, User $actor, string $eventType, array $metadata = []): void
    {
        TicketEvent::query()->create([
            'ticket_id' => $ticket->id,
            'actor_user_id' => $actor->id,
            'event_type' => $eventType,
            'metadata' => $metadata,
        ]);
    }

    private function isApproverEligibleForGenderMode(TicketApprovalStep $step, User $approver): bool
    {
        $mode = strtolower(trim((string) ($step->gender_mode ?? '')));
        if ($mode === '') {
            $mode = $this->resolveLegacyGenderMode($step->gender);
        }

        if ($mode === 'any') {
            return true;
        }

        $studentGender = $this->normalizeGender($step->ticket->student?->studentProfile?->gender ?? null);
        $approverGender = $this->normalizeGender($approver->gender ?? null);

        if ($studentGender === null || $approverGender === null) {
            return false;
        }

        if ($mode === 'same_as_ticket') {
            return $studentGender === $approverGender;
        }

        if ($mode === 'female_to_female_else_any') {
            if ($studentGender === 'female') {
                return $approverGender === 'female';
            }

            return $studentGender === 'male';
        }

        if ($mode === 'male_to_male_else_any') {
            if ($studentGender === 'male') {
                return $approverGender === 'male';
            }

            return $studentGender === 'female';
        }

        return false;
    }

    private function normalizeGender(?string $value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        if (in_array($normalized, ['female', 'f'], true)) {
            return 'female';
        }
        if (in_array($normalized, ['male', 'm'], true)) {
            return 'male';
        }

        return null;
    }

    private function resolveLegacyGenderMode(?string $legacyGender): string
    {
        $value = strtolower(trim((string) $legacyGender));
        if ($value === 'female' || $value === 'male') {
            return 'same_as_ticket';
        }

        return 'any';
    }
}
