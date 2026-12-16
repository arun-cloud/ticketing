<?php

namespace App\Services;

use App\Models\InAppNotification;
use App\Models\User;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketApprovalService;

class InAppNotificationService
{
    /** @var array<int,int>|null remembered while handling one (bulk) action */
    private ?array $authorityIds = null;

    /**
     * @param array<int,int|string> $userIds
     * @param array<string,mixed> $payload
     */
    public function sendToUsers(array $userIds, array $payload): void
    {
        $uniqueIds = collect($userIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($uniqueIds->isEmpty()) {
            return;
        }

        // Never notify suspended accounts.
        $uniqueIds = User::query()
            ->whereIn('id', $uniqueIds->all())
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'suspended'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();

        if ($uniqueIds->isEmpty()) {
            return;
        }

        $rows = $uniqueIds->map(function (int $userId) use ($payload) {
            return [
                'user_id' => $userId,
                'type' => (string) ($payload['type'] ?? 'info'),
                'title' => (string) ($payload['title'] ?? 'Notification'),
                'message' => (string) ($payload['message'] ?? ''),
                'entity_type' => isset($payload['entity_type']) ? (string) $payload['entity_type'] : null,
                'entity_id' => isset($payload['entity_id']) ? (string) $payload['entity_id'] : null,
                'data' => isset($payload['data']) ? json_encode($payload['data']) : null,
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        })->all();

        InAppNotification::query()->insert($rows);
    }

    public function notifyTicketCreated(Ticket $ticket, User $actor): void
    {
        $recipientIds = $this->resolveTicketStakeholderUserIds($ticket, $actor->id);

        $this->sendToUsers($recipientIds, [
            'type' => 'info',
            'title' => 'New Ticket Submitted',
            'message' => "{$actor->name} created ticket {$ticket->ticket_number}.",
            'entity_type' => 'ticket',
            'entity_id' => (string) $ticket->id,
            'data' => [
                'ticketNumber' => $ticket->ticket_number,
                'actorName' => $actor->name,
                'action' => 'ticket_created',
            ],
        ]);
    }

    public function notifyTicketAssigned(Ticket $ticket, User $actor, int $assigneeUserId): void
    {
        $recipientIds = array_unique(array_merge(
            [$assigneeUserId, (int) $ticket->created_by],
            $this->studentRecipientIds($ticket)
        ));

        $recipientIds = array_values(array_filter($recipientIds, fn ($id) => $id > 0 && $id !== (int) $actor->id));

        $this->sendToUsers($recipientIds, [
            'type' => 'warning',
            'title' => 'Ticket Assignment Updated',
            'message' => "{$actor->name} assigned ticket {$ticket->ticket_number}.",
            'entity_type' => 'ticket',
            'entity_id' => (string) $ticket->id,
            'data' => [
                'ticketNumber' => $ticket->ticket_number,
                'actorName' => $actor->name,
                'action' => 'ticket_assigned',
            ],
        ]);
    }

    public function notifyTicketCommented(Ticket $ticket, User $actor, bool $internal = false): void
    {
        $recipientIds = $this->resolveTicketStakeholderUserIds($ticket, $actor->id);

        // Internal (staff-only) notes must not reach the student.
        if ($internal) {
            $student = (int) $ticket->student_user_id;
            $recipientIds = array_values(array_filter(
                $recipientIds,
                fn ($id) => (int) $id !== $student
            ));
        }

        $this->sendToUsers($recipientIds, [
            'type' => 'info',
            'title' => 'New Ticket Comment',
            'message' => "{$actor->name} commented on {$ticket->ticket_number}.",
            'entity_type' => 'ticket',
            'entity_id' => (string) $ticket->id,
            'data' => [
                'ticketNumber' => $ticket->ticket_number,
                'actorName' => $actor->name,
                'action' => 'ticket_commented',
            ],
        ]);
    }

    public function notifyTicketStatusChanged(Ticket $ticket, User $actor, string $status, string $action): void
    {
        $recipientIds = $this->resolveTicketStakeholderUserIds($ticket, $actor->id);
        $statusLabel = str_replace('_', ' ', strtolower($status));

        $this->sendToUsers($recipientIds, [
            'type' => $status === 'rejected' ? 'error' : ($status === 'approved' ? 'success' : 'warning'),
            'title' => 'Ticket Status Updated',
            'message' => "{$ticket->ticket_number} is now {$statusLabel}.",
            'entity_type' => 'ticket',
            'entity_id' => (string) $ticket->id,
            'data' => [
                'ticketNumber' => $ticket->ticket_number,
                'actorName' => $actor->name,
                'status' => $status,
                'action' => $action,
            ],
        ]);
    }

    public function notifyTicketAttachmentsAdded(Ticket $ticket, User $actor, int $count): void
    {
        $this->sendToUsers($this->resolveTicketStakeholderUserIds($ticket, $actor->id), [
            'type' => 'info',
            'title' => 'New Attachment',
            'message' => "{$actor->name} added {$count} file(s) to {$ticket->ticket_number}.",
            'entity_type' => 'ticket',
            'entity_id' => (string) $ticket->id,
            'data' => [
                'ticketNumber' => $ticket->ticket_number,
                'actorName' => $actor->name,
                'count' => $count,
                'action' => 'ticket_attachment_added',
            ],
        ]);
    }

    /** Payment confirmed (or the confirmation reverted) — the student and the ticket's staff. */
    public function notifyPaymentUpdated(Ticket $ticket, User $actor, bool $paid): void
    {
        $this->sendToUsers($this->resolveTicketStakeholderUserIds($ticket, $actor->id), [
            'type' => $paid ? 'success' : 'warning',
            'title' => $paid ? 'Payment Confirmed' : 'Payment Confirmation Reverted',
            'message' => $paid
                ? "The payment for {$ticket->ticket_number} was confirmed."
                : "The payment confirmation for {$ticket->ticket_number} was reverted.",
            'entity_type' => 'ticket',
            'entity_id' => (string) $ticket->id,
            'data' => [
                'ticketNumber' => $ticket->ticket_number,
                'actorName' => $actor->name,
                'action' => $paid ? 'fee_marked_paid' : 'fee_marked_unpaid',
            ],
        ]);
    }

    /**
     * Who should hear about something happening on a ticket:
     *  - the student who created it and the assignee;
     *  - organisation-wide ticket authorities (built-in admin role, or any role with
     *    "view all tickets" — permission-based so custom roles are included);
     *  - the people who must act on the CURRENT approval step. Steps are normally assigned to
     *    a department (not a person), so this resolves the staff of that department who are
     *    actually allowed to approve it (same rules as approve: permission, assignment,
     *    specific approver, gender mode). After a step is approved, the current step is the
     *    next one, so the next department is notified.
     * Suspended accounts are filtered out centrally in sendToUsers().
     *
     * @return array<int,int>
     */
    private function resolveTicketStakeholderUserIds(Ticket $ticket, int $excludeUserId): array
    {
        // The author (the student, or the staff member who opened a staff form) and — once the
        // ticket has been released to them — the student it is about.
        $ids = array_merge(
            $this->isStudentAccount((int) $ticket->created_by) ? [] : [(int) $ticket->created_by],
            $this->studentRecipientIds($ticket),
            $ticket->assigned_to ? [(int) $ticket->assigned_to] : [],
            $this->organisationWideAuthorityIds(),
            $this->currentStepActorIds($ticket)
        );

        return collect($ids)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && $id !== $excludeUserId)
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<int,int> The ticket's student — only once the ticket is visible to them. */
    private function studentRecipientIds(Ticket $ticket): array
    {
        return $ticket->student_user_id && $ticket->student_visible_at !== null ? [(int) $ticket->student_user_id] : [];
    }

    private function isStudentAccount(int $userId): bool
    {
        return $userId > 0 && User::query()->whereKey($userId)->where('role', 'student')->exists();
    }

    /** A bulk upload finished: one summary for the people who must act (not one per ticket). */
    public function notifyBatchCreated(Ticket $sample, User $actor, int $count): void
    {
        $student = (int) $sample->student_user_id;
        $recipients = array_values(array_filter(
            $this->resolveTicketStakeholderUserIds($sample, $actor->id),
            fn ($id) => (int) $id !== $student
        ));

        $this->sendToUsers($recipients, [
            'type' => 'info',
            'title' => 'New Tickets Submitted',
            'message' => "{$actor->name} opened {$count} tickets.",
            'data' => ['actorName' => $actor->name, 'count' => $count, 'action' => 'tickets_bulk_created'],
        ]);
    }

    /**
     * Several tickets approved together: each student hears about their own ticket, and staff get
     * one summary. Students whose ticket was just released were already told by the release.
     *
     * @param array<int, Ticket> $tickets
     */
    public function notifyBatchApproved(array $tickets, User $actor): void
    {
        $staff = [];
        foreach ($tickets as $ticket) {
            foreach ($this->resolveTicketStakeholderUserIds($ticket, $actor->id) as $id) {
                if ((int) $id !== (int) $ticket->student_user_id) {
                    $staff[(int) $id] = true;
                }
            }

            if ($ticket->student_visible_at !== null && $ticket->isStaffInitiated() === false) {
                $this->sendToUsers([(int) $ticket->student_user_id], [
                    'type' => $ticket->status === 'approved' ? 'success' : 'warning',
                    'title' => 'Ticket Status Updated',
                    'message' => "{$ticket->ticket_number} is now " . str_replace('_', ' ', (string) $ticket->status) . '.',
                    'entity_type' => 'ticket',
                    'entity_id' => (string) $ticket->id,
                    'data' => [
                        'ticketNumber' => $ticket->ticket_number,
                        'actorName' => $actor->name,
                        'status' => (string) $ticket->status,
                        'action' => 'approval_step_actioned',
                    ],
                ]);
            }
        }

        $count = count($tickets);
        $this->sendToUsers(array_keys($staff), [
            'type' => 'info',
            'title' => 'Tickets Approved',
            'message' => "{$actor->name} approved {$count} tickets.",
            'data' => ['actorName' => $actor->name, 'count' => $count, 'action' => 'tickets_bulk_approved'],
        ]);
    }

    /**
     * A staff-initiated ticket (warning, decision, …) was released to the student.
     * $needsAcknowledgement: the student must confirm reading it.
     */
    public function notifyStudentReleased(Ticket $ticket, ?User $actor, bool $needsAcknowledgement): void
    {
        $this->sendToUsers($this->studentRecipientIds($ticket), [
            'type' => $needsAcknowledgement ? 'warning' : 'info',
            'title' => $needsAcknowledgement ? 'Action Required' : 'New Notice',
            'message' => $needsAcknowledgement
                ? "Please review and acknowledge {$ticket->ticket_number}."
                : "A new notice was issued to you: {$ticket->ticket_number}.",
            'entity_type' => 'ticket',
            'entity_id' => (string) $ticket->id,
            'data' => [
                'ticketNumber' => $ticket->ticket_number,
                'actorName' => $actor?->name,
                'action' => $needsAcknowledgement ? 'acknowledgement_required' : 'notice_issued',
            ],
        ]);
    }

    /** @return array<int,int> Built-in admins plus any role granted "view all tickets". */
    private function organisationWideAuthorityIds(): array
    {
        if ($this->authorityIds !== null) {
            return $this->authorityIds;
        }

        // Same check the API uses for org-wide ticket access, so the two can never drift.
        return $this->authorityIds = User::query()
            ->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', 'student'))
            ->with('roles')
            ->get()
            ->filter(fn (User $user) => $user->hasFullTicketAccess())
            ->map(fn (User $user) => (int) $user->id)
            ->values()
            ->all();
    }

    /** @return array<int,int> Users allowed to action the ticket's current approval step. */
    private function currentStepActorIds(Ticket $ticket): array
    {
        $steps = $ticket->approvalSteps()->orderBy('step_order')->get();
        $step = $ticket->status === 'rejected'
            ? $steps->firstWhere('status', 'rejected')
            : $steps->firstWhere('status', 'pending');

        if (!$step || in_array((string) $ticket->status, ['approved', 'closed', 'cancelled'], true)) {
            return [];
        }

        $step->setRelation('ticket', $ticket);
        $approvals = app(TicketApprovalService::class);

        // The student's acknowledgement step: the student is the one who must act.
        if ($step->isStudentAcknowledgement()) {
            return $this->studentRecipientIds($ticket);
        }

        // A step assigned to a specific person: just that person (if they may act).
        if ($step->approver_user_id !== null) {
            $approver = User::query()->find($step->approver_user_id);
            return $approver && $approvals->canUserActOnStep($step, $approver) ? [(int) $approver->id] : [];
        }

        if (!$step->department_id) {
            return [];
        }

        // Department step: non-student staff of that department who may approve it.
        return User::query()
            ->where('department_id', $step->department_id)
            ->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', 'student'))
            ->get()
            ->filter(fn (User $user) => $approvals->canUserActOnStep($step, $user))
            ->map(fn (User $user) => (int) $user->id)
            ->values()
            ->all();
    }
}
