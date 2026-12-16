<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketApprovalStep;
use App\Modules\Ticketing\Models\TicketEvent;
use Illuminate\Support\Collection;

/**
 * Ticket assignment rules, kept in line with approvals.
 * Only accounts with the "staff" role can be assigned (not admins, managers or other roles).
 *
 * approving a step requires being the assignee when a ticket is assigned, so an assignee who
 * can't act on the current step would freeze the ticket. Therefore an assignee must be able to
 * act on the ticket's CURRENT step (same rules as the approve button), and when the chain moves
 * on, the assignment is released unless the assignee can also act on the next step.
 */
class TicketAssignmentService
{
    private const NOT_ASSIGNABLE_STATUSES = ['approved', 'closed', 'cancelled'];

    /** The role whose members can be assigned tickets. */
    public const ASSIGNABLE_ROLE = 'staff';

    public function __construct(private TicketApprovalService $approvals)
    {
    }

    /** The step the ticket is waiting on (the rejected one if the ticket was rejected). */
    public function currentStep(Ticket $ticket): ?TicketApprovalStep
    {
        $steps = $ticket->approvalSteps()->orderBy('step_order')->get();

        return $ticket->status === 'rejected'
            ? $steps->firstWhere('status', 'rejected')
            : $steps->firstWhere('status', 'pending');
    }

    /** Null when the user may be assigned, otherwise the reason. */
    public function eligibilityError(Ticket $ticket, ?User $assignee): ?string
    {
        if (in_array((string) $ticket->status, self::NOT_ASSIGNABLE_STATUSES, true)) {
            return 'This ticket can no longer be assigned.';
        }

        if (!$assignee || $assignee->isStudent() || !$assignee->hasRoleNamed(self::ASSIGNABLE_ROLE)) {
            return 'Tickets can only be assigned to staff members.';
        }

        if ($assignee->isSuspended()) {
            return 'This account is suspended.';
        }

        $step = $this->currentStep($ticket);
        if ($step && !$this->canActOn($step, $ticket, $assignee)) {
            return 'This person cannot act on the ticket\'s current step (department, permission or gender rule).';
        }

        return null;
    }

    /**
     * Staff who may be assigned this ticket (for the assignee picker).
     *
     * @return Collection<int,User>
     */
    public function eligibleUsers(Ticket $ticket): Collection
    {
        if (in_array((string) $ticket->status, self::NOT_ASSIGNABLE_STATUSES, true)) {
            return collect();
        }

        $step = $this->currentStep($ticket);

        return $this->staffMembers()
            ->filter(fn (User $user) => !$step || $this->canActOn($step, $ticket, $user))
            ->values();
    }

    /**
     * Active members of the assignable ("staff") role — the bulk-assign picker, where tickets may
     * be at different steps (each assignment is still checked per ticket).
     *
     * @return Collection<int,User>
     */
    public function staffMembers(): Collection
    {
        return User::query()
            ->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', 'student'))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'suspended'))
            ->with('roles')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user) => $user->hasRoleNamed(self::ASSIGNABLE_ROLE))
            ->values();
    }

    /**
     * After a step is approved and the chain moves to $nextStep: keep the assignment only if the
     * assignee can act on that step too, otherwise release it so the next department sees it.
     */
    public function releaseIfNotEligible(Ticket $ticket, TicketApprovalStep $nextStep, ?User $actor): void
    {
        if ($ticket->assigned_to === null) {
            return;
        }

        $assignee = User::query()->find($ticket->assigned_to);
        if ($assignee && !$assignee->isSuspended() && $this->canActOn($nextStep, $ticket, $assignee)) {
            return;
        }

        $previous = (int) $ticket->assigned_to;
        $ticket->assigned_to = null;
        $ticket->save();

        TicketEvent::query()->create([
            'ticket_id' => (int) $ticket->id,
            'actor_user_id' => $actor?->id,
            'event_type' => 'assignment_released',
            'metadata' => [
                'previous_assignee_id' => $previous,
                'reason' => 'moved_to_next_step',
                'next_step_order' => (int) $nextStep->step_order,
            ],
        ]);
    }

    /**
     * Whether $user could approve $step — evaluated as if the ticket were unassigned
     * (the question is "could this person own it", not "is it already theirs").
     */
    private function canActOn(TicketApprovalStep $step, Ticket $ticket, User $user): bool
    {
        $unassigned = $ticket->replicate();
        $unassigned->id = $ticket->id;
        $unassigned->assigned_to = null;
        $unassigned->setRelation('student', $ticket->student);

        $probe = clone $step;
        $probe->setRelation('ticket', $unassigned);

        return $this->approvals->canUserActOnStep($probe, $user);
    }
}
