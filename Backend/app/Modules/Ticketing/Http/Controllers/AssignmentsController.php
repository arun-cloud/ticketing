<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketAssignmentService;
use Illuminate\Http\Request;

class AssignmentsController extends Controller
{
    public function assign(Request $request, string $id)
    {
        $ticket = Ticket::query()->findOrFail($id);
        $actor = $request->user();

        // This route sits in a group that also admits students, so authorise explicitly.
        if (!$actor || $actor->isStudent() || !$actor->canPerform('tickets.assign')) {
            return response()->json(['message' => 'You are not allowed to assign tickets.'], 403);
        }

        if (!app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($actor, $ticket)) {
            return response()->json(['message' => 'Ticket not found.'], 404);
        }

        $data = $request->validate([
            'assignedToUserId' => ['required', 'integer', 'exists:users,id'],
        ]);

        // The assignee must be able to act on the current step (same rules as approving),
        // otherwise the ticket would be frozen for everyone but admins.
        $assignee = \App\Models\User::query()->find($data['assignedToUserId']);
        $error = app(TicketAssignmentService::class)->eligibilityError($ticket, $assignee);
        if ($error !== null) {
            return response()->json([
                'message' => $error,
                'errors' => ['assignedToUserId' => [$error]],
            ], 422);
        }

        $ticket->assigned_to = $data['assignedToUserId'];
        $ticket->save();

        // Reload relations so response includes assigned user data
        $ticket->load('assignedTo');

        app(\App\Services\AuditLogService::class)->record(
            $actor,
            'TICKET_ASSIGNED',
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            'Ticket assigned to user.',
            [
                'assigned_to_user_id' => (string) $data['assignedToUserId'],
            ],
            $request
        );

        app(\App\Services\InAppNotificationService::class)
            ->notifyTicketAssigned($ticket, $actor, (int) $data['assignedToUserId']);

        return response()->json([
            'ticketId' => (string) $ticket->id,
            'status' => $ticket->status,
            'assignedTo' => $ticket->assignedTo ? [
                'id' => (string) $ticket->assignedTo->id,
                'name' => $ticket->assignedTo->name,
                'email' => $ticket->assignedTo->email,
                'role' => $ticket->assignedTo->role,
                'department' => $ticket->assignedTo->department,
                'avatar' => null,
                'studentId' => $ticket->assignedTo->student_id,
            ] : null,
            'message' => 'Ticket assigned successfully',
        ]);
    }
}
