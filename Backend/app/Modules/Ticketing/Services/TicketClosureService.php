<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketComment;
use App\Modules\Ticketing\Models\TicketEvent;
use App\Services\AuditLogService;
use App\Services\InAppNotificationService;

/**
 * Closing and reopening tickets.
 *
 * Requires the dedicated "tickets.close" permission (granted per role) and is scoped:
 * organisation-wide authorities may close/reopen any ticket; everyone else only tickets they are
 * responsible for — assigned to them, or currently waiting on their department. A reason is
 * required and is posted to the ticket's discussion so the student knows why.
 * (Students don't close tickets; they can cancel their own while it's in progress.)
 */
class TicketClosureService
{
    public const PERMISSION = 'tickets.close';

    public function canClose(Ticket $ticket, User $user): bool
    {
        return !in_array((string) $ticket->status, ['closed', 'cancelled'], true)
            && $this->hasAuthority($ticket, $user);
    }

    public function canReopen(Ticket $ticket, User $user): bool
    {
        return (string) $ticket->status === 'closed' && $this->hasAuthority($ticket, $user);
    }

    /** Permission + responsibility for this particular ticket. */
    public function hasAuthority(Ticket $ticket, User $user): bool
    {
        if ($user->isStudent()) {
            return false;
        }

        // The close permission is always required; org-wide visibility only widens the scope.
        if (!$user->canPerform(self::PERMISSION)) {
            return false;
        }

        if ($user->hasFullTicketAccess()) {
            return true;
        }

        if ($ticket->assigned_to !== null && (int) $ticket->assigned_to === (int) $user->id) {
            return true;
        }

        $currentDepartmentId = $ticket->approvalSteps()
            ->where('status', $ticket->status === 'rejected' ? 'rejected' : 'pending')
            ->orderBy('step_order')
            ->value('department_id');

        if (!$currentDepartmentId) {
            return false;
        }

        return in_array((int) $currentDepartmentId, $this->userDepartmentIds($user), true);
    }

    /** The user's own department plus any departments their roles are scoped to. */
    private function userDepartmentIds(User $user): array
    {
        $ids = $user->department_id ? [(int) $user->department_id] : [];

        $scoped = $user->roles()
            ->join('role_department_scopes', 'role_department_scopes.role_id', '=', 'roles.id')
            ->pluck('role_department_scopes.department_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($ids, $scoped)));
    }

    public function close(Ticket $ticket, User $user, string $reason): void
    {
        $this->transition($ticket, $user, $reason, 'closed', 'ticket_closed', 'TICKET_CLOSED', 'Ticket closed.');
    }

    /** Reopens to the status the ticket had before it was closed. */
    public function reopen(Ticket $ticket, User $user, string $reason): void
    {
        $lastClose = TicketEvent::query()
            ->where('ticket_id', $ticket->id)
            ->where('event_type', 'ticket_closed')
            ->latest('id')
            ->first();

        $previous = (string) (($lastClose?->metadata['from_status'] ?? null) ?: 'open');
        if (in_array($previous, ['closed', 'cancelled'], true)) {
            $previous = 'open';
        }

        $this->transition($ticket, $user, $reason, $previous, 'ticket_reopened', 'TICKET_REOPENED', 'Ticket reopened.');
    }

    private function transition(Ticket $ticket, User $user, string $reason, string $toStatus, string $event, string $auditAction, string $auditText): void
    {
        $fromStatus = (string) $ticket->status;
        $ticket->status = $toStatus;
        $ticket->save();

        // The reason is part of the ticket's visible history (the student sees why).
        TicketComment::query()->create([
            'ticket_id' => (int) $ticket->id,
            'author_user_id' => (int) $user->id,
            'content' => $reason,
            'is_internal' => false,
        ]);

        $metadata = ['from_status' => $fromStatus, 'to_status' => $toStatus, 'reason' => $reason];

        TicketEvent::query()->create([
            'ticket_id' => (int) $ticket->id,
            'actor_user_id' => (int) $user->id,
            'event_type' => $event,
            'metadata' => $metadata,
        ]);

        app(AuditLogService::class)->record(
            $user,
            $auditAction,
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            $auditText,
            $metadata,
        );

        app(InAppNotificationService::class)->notifyTicketStatusChanged($ticket, $user, $toStatus, $event);
    }
}
