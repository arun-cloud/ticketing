<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Http\Resources\TicketResource;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketClosureService;
use Illuminate\Http\Request;

class TicketStatusController extends Controller
{
    /**
     * POST /api/tickets/{id}/close   Body: { reason }
     *
     * Requires the "tickets.close" permission and responsibility for the ticket (assigned to the
     * user or waiting on their department); organisation-wide authorities may close any ticket.
     */
    public function close(Request $request, string $id, TicketClosureService $closure)
    {
        $ticket = Ticket::query()->findOrFail($id);
        $user = $request->user();

        if (!$closure->hasAuthority($ticket, $user)) {
            return response()->json(['message' => 'You are not allowed to close this ticket.'], 403);
        }

        if (in_array((string) $ticket->status, ['closed', 'cancelled'], true)) {
            return response()->json([
                'message' => 'Ticket is already closed or cancelled.',
                'status' => (string) $ticket->status,
            ], 422);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $closure->close($ticket, $user, trim($data['reason']));

        return $this->ticketResponse($ticket);
    }

    /**
     * POST /api/tickets/{id}/reopen   Body: { reason }
     * Same permission and scope as closing; restores the status the ticket had before closing.
     */
    public function reopen(Request $request, string $id, TicketClosureService $closure)
    {
        $ticket = Ticket::query()->findOrFail($id);
        $user = $request->user();

        if (!$closure->hasAuthority($ticket, $user)) {
            return response()->json(['message' => 'You are not allowed to reopen this ticket.'], 403);
        }

        if ((string) $ticket->status !== 'closed') {
            return response()->json([
                'message' => 'Only closed tickets can be reopened.',
                'status' => (string) $ticket->status,
            ], 422);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $closure->reopen($ticket, $user, trim($data['reason']));

        return $this->ticketResponse($ticket);
    }

    private function ticketResponse(Ticket $ticket): TicketResource
    {
        $ticket->load([
            'createdBy', 'student.studentProfile',
            'assignedTo',
            'attachments',
            'comments.author',
            'approvalSteps.approver',
            'approvalSteps.department',
            'approvalSteps.actionedBy',
            'department',
            'registrationRequest',
            'payment',
            'periodDetail',
        ]);

        return new TicketResource($ticket);
    }
}
