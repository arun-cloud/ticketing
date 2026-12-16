<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Exceptions\TicketApprovalException;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketApprovalStep;
use App\Modules\Ticketing\Models\TicketEvent;
use App\Modules\Ticketing\Models\TicketPayment;
use App\Services\AuditLogService;
use App\Services\InAppNotificationService;

/**
 * Payment gate for approval chains.
 *
 * An admin flags one step of a category's chain as "requires payment confirmation". The student
 * pays outside the system and uploads the receipt to the ticket (the category's student
 * instruction explains how). When the ticket reaches that step, staff of the step's department
 * (or an organisation-wide authority) check the receipt and confirm the payment; until then the
 * step can't be approved.
 */
class TicketPaymentService
{
    private const CLOSED_STATUSES = ['approved', 'closed', 'cancelled'];

    /** The ticket's payment step (one per chain), if any. */
    public function paymentStep(Ticket $ticket): ?TicketApprovalStep
    {
        return $ticket->approvalSteps()->where('requires_payment', true)->orderBy('step_order')->first();
    }

    /** The step the ticket is waiting on (the rejected one if the ticket was rejected). */
    public function currentStep(Ticket $ticket): ?TicketApprovalStep
    {
        $steps = $ticket->approvalSteps()->orderBy('step_order')->get();

        return $ticket->status === 'rejected'
            ? $steps->firstWhere('status', 'rejected')
            : $steps->firstWhere('status', 'pending');
    }

    public function isAtPaymentStep(Ticket $ticket): bool
    {
        return (bool) $this->currentStep($ticket)?->requires_payment;
    }

    /** Create the (unpaid) payment record for a new ticket whose chain needs one. */
    public function initialize(Ticket $ticket): void
    {
        if ($this->paymentStep($ticket)) {
            TicketPayment::query()->firstOrCreate(['ticket_id' => $ticket->id], ['paid' => false]);
        }
    }

    /** Whether this step must wait for a confirmed payment before it can be approved. */
    public function blocksApproval(Ticket $ticket, TicketApprovalStep $step): bool
    {
        if (!$step->requires_payment) {
            return false;
        }

        return !TicketPayment::query()->where('ticket_id', $ticket->id)->value('paid');
    }

    /**
     * Who may confirm/revert the payment: staff of the payment step's department, or anyone with
     * organisation-wide ticket authority — only while the open ticket is at that step.
     * Returns null when allowed, otherwise the reason.
     */
    public function denialReason(Ticket $ticket, User $user): ?string
    {
        $step = $this->paymentStep($ticket);

        if ($user->isStudent()) {
            return 'Only the responsible department can confirm the payment.';
        }

        if (!$step) {
            return 'This ticket does not require a payment.';
        }

        // Confirming a payment is part of approving that step: requires the approve permission,
        // and the step's department (or org-wide visibility).
        $isStepDepartment = $user->department_id && (int) $user->department_id === (int) $step->department_id;
        if (!$user->canPerform('tickets.approve') || (!$isStepDepartment && !$user->hasFullTicketAccess())) {
            return 'Only the responsible department can confirm the payment.';
        }

        if (in_array((string) $ticket->status, self::CLOSED_STATUSES, true)) {
            return 'This ticket is no longer open.';
        }

        if (!$this->isAtPaymentStep($ticket)) {
            return 'The payment can only be confirmed while the ticket is at the payment step.';
        }

        return null;
    }

    public function canManage(Ticket $ticket, User $user): bool
    {
        return $this->denialReason($ticket, $user) === null;
    }

    /** @throws TicketApprovalException */
    public function setPaid(Ticket $ticket, User $user, bool $paid): TicketPayment
    {
        if ($reason = $this->denialReason($ticket, $user)) {
            $status = str_starts_with($reason, 'Only the responsible') ? 403 : 422;
            throw new TicketApprovalException($reason, $status);
        }

        $payment = TicketPayment::query()->firstOrCreate(['ticket_id' => (int) $ticket->id], ['paid' => false]);

        if ((bool) $payment->paid === $paid) {
            return $payment;
        }

        $payment->forceFill([
            'paid' => $paid,
            'confirmed_by' => $user->id,
            'confirmed_at' => now(),
        ])->save();

        app(AuditLogService::class)->record(
            $user,
            $paid ? 'TICKET_FEE_MARKED_PAID' : 'TICKET_FEE_MARKED_UNPAID',
            'ticket',
            (string) $ticket->id,
            $ticket->ticket_number,
            $paid ? 'Payment confirmed.' : 'Payment confirmation reverted.',
            ['step_id' => (string) $this->paymentStep($ticket)?->id],
        );

        TicketEvent::query()->create([
            'ticket_id' => (int) $ticket->id,
            'actor_user_id' => (int) $user->id,
            'event_type' => $paid ? 'fee_marked_paid' : 'fee_marked_unpaid',
            'metadata' => ['source' => 'payment_endpoint'],
        ]);

        app(InAppNotificationService::class)->notifyPaymentUpdated($ticket, $user, $paid);

        return $payment;
    }
}
