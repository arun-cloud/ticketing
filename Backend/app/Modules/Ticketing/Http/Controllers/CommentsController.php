<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketComment;
use Illuminate\Http\Request;

class CommentsController extends Controller
{
    public function store(Request $request, string $id)
    {
        $ticket = Ticket::findOrFail($id);
        $actor = $request->user();

        // SECURITY: students may only comment on their own tickets (404 so other students'
        // ticket IDs can't be probed). This route's group also admits students.
        if ($actor->isStudent() && !app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($actor, $ticket)) {
            return response()->json(['message' => 'Ticket not found.'], 404);
        }

        // Staff: only tickets within their visibility scope.
        if (!$actor->isStudent() && !app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($actor, $ticket)) {
            return response()->json(['message' => 'Ticket not found.'], 404);
        }

        $data = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
            'isInternal' => ['sometimes', 'boolean'],
        ]);

        // SECURITY: internal (staff-only) notes can only be written by staff, never by students.
        $isInternal = !$actor->isStudent() && (bool) ($data['isInternal'] ?? false);

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'author_user_id' => $actor->id,
            'content' => $data['content'],
            'is_internal' => $isInternal,
        ]);

        app(\App\Services\AuditLogService::class)->record(
            $actor,
            'TICKET_COMMENT_ADDED',
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            'Comment added to ticket.',
            [
                'comment_id' => (string) $comment->id,
                'is_internal' => (bool) $comment->is_internal,
            ],
            $request
        );

        // Internal notes don't notify the student who owns the ticket.
        app(\App\Services\InAppNotificationService::class)
            ->notifyTicketCommented($ticket, $actor, $isInternal);

        // In skeleton phase we return created comment in a future response resource
        return response()->json([
            'id' => (string) $comment->id,
            'ticketId' => (string) $ticket->id,
            'content' => $comment->content,
            'isInternal' => (bool) $comment->is_internal,
            'createdAt' => optional($comment->created_at)->toIso8601String(),
        ], 201);
    }
}
