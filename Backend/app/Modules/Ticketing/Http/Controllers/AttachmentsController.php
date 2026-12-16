<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Http\Resources\TicketAttachmentResource;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketAttachment;
use App\Modules\Ticketing\Services\TicketAttachmentStorage;
use App\Services\AuditLogService;
use App\Services\InAppNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AttachmentsController extends Controller
{
    /**
     * POST /api/tickets/{id}/attachments — add files to an existing ticket
     * (e.g. the student uploads a payment receipt after submitting).
     * The ticket's student, or staff who can view tickets; not on closed/cancelled tickets.
     */
    public function store(Request $request, string $id)
    {
        $ticket = Ticket::query()->findOrFail($id);
        $user = $request->user();

        $allowed = $this->canView($user, $ticket);

        if (!$allowed) {
            return response()->json(['message' => 'Ticket not found.'], 404);
        }

        if (in_array((string) $ticket->status, ['closed', 'cancelled'], true)) {
            return response()->json(['message' => 'Files cannot be added to a closed ticket.'], 422);
        }

        $request->validate([
            'attachments' => ['required', 'array', 'min:1', 'max:' . TicketAttachmentStorage::MAX_FILES],
            'attachments.*' => TicketAttachmentStorage::FILE_RULES,
        ]);

        $stored = app(TicketAttachmentStorage::class)->storeMany($ticket, $request->file('attachments'), $user);

        app(AuditLogService::class)->record(
            $user,
            'TICKET_ATTACHMENTS_ADDED',
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            'Files added to ticket.',
            ['count' => count($stored)],
            $request
        );

        app(InAppNotificationService::class)->notifyTicketAttachmentsAdded($ticket, $user, count($stored));

        return response()->json([
            'data' => TicketAttachmentResource::collection(collect($stored))->toArray($request),
        ], 201);
    }

    /** Same visibility rule as the ticket endpoints (students: their released tickets; staff: scope). */
    private function canView($user, Ticket $ticket): bool
    {
        return app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($user, $ticket);
    }

    public function download(Request $request, string $attachmentId)
    {
        $attachment = TicketAttachment::query()->with('ticket')->findOrFail($attachmentId);
        $user = $request->user();
        $ticket = $attachment->ticket;

        // SECURITY: students may only download attachments of their own tickets; staff need a
        // ticket-viewing permission. 404 (not 403) so attachment IDs can't be probed.
        $allowed = $ticket && (
            $this->canView($user, $ticket)
        );

        if (!$allowed) {
            return response()->json(['error' => 'Attachment not found'], 404);
        }

        $disk = $attachment->storage_disk ?: 'public';
        $path = $attachment->storage_path;

        if (!$path || !Storage::disk($disk)->exists($path)) {
            return response()->json(['error' => 'Attachment not found'], 404);
        }

        return Storage::disk($disk)->download($path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
        ]);
    }
}
