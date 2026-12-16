<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketEvent;
use App\Services\InAppNotificationService;

/**
 * Staff-initiated tickets (warnings, dismissal decisions, …) are internal drafts until they are
 * released to the student: when the chain reaches the student's acknowledgement step, or when the
 * ticket is fully approved. Releasing makes the ticket visible in the student portal and notifies
 * the student. Student-opened tickets are visible from the start.
 */
class StudentReleaseService
{
    public function release(Ticket $ticket, ?User $actor, string $reason): void
    {
        if ($ticket->isVisibleToStudent() || !$ticket->student_user_id) {
            return;
        }

        $ticket->student_visible_at = now();
        $ticket->save();

        TicketEvent::query()->create([
            'ticket_id' => (int) $ticket->id,
            'actor_user_id' => $actor?->id,
            'event_type' => 'released_to_student',
            'metadata' => ['reason' => $reason],
        ]);

        app(InAppNotificationService::class)->notifyStudentReleased($ticket, $actor, $reason === 'acknowledgement_required');
    }
}
