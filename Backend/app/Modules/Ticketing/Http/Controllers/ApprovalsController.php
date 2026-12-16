<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Exceptions\TicketApprovalException;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketComment;
use App\Modules\Ticketing\Services\TicketApprovalService;
use App\Modules\Ticketing\Services\TicketPaymentService;
use Illuminate\Http\Request;

class ApprovalsController extends Controller
{
    public function escalate(Request $request, string $ticket)
    {
        $actor = $request->user();
        $ticketModel = Ticket::query()->with(['approvalSteps'])->findOrFail($ticket);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:5000'],
        ]);

        // Permission AND visibility: staff can only escalate tickets within their scope.
        $canEscalateByPermission = $actor
            && $actor->canPerform('tickets.escalate')
            && app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($actor, $ticketModel);

        if (!$canEscalateByPermission) {
            return response()->json([
                'message' => 'You are not authorized to escalate this ticket.',
            ], 403);
        }

        app(TicketApprovalService::class)->escalate($ticketModel, $actor, $data['reason'] ?? null);

        app(\App\Services\InAppNotificationService::class)
            ->notifyTicketStatusChanged($ticketModel, $actor, 'in_review', 'ticket_escalated');

        return response()->json([
            'ticketId' => (string) $ticketModel->id,
            'priority' => 'High',
            'message' => 'Ticket escalated.',
        ]);
    }

    /**
     * PATCH  /api/tickets/{ticket}/payment — confirm the payment (after checking the receipt).
     * DELETE /api/tickets/{ticket}/payment — revert a confirmation made by mistake.
     *
     * Staff of the payment step's department or organisation-wide authorities, only while the
     * open ticket is at its payment step. This does NOT approve the step itself.
     */
    public function confirmPayment(Request $request, string $ticket)
    {
        return $this->setPayment($request, $ticket, true);
    }

    public function revertPayment(Request $request, string $ticket)
    {
        return $this->setPayment($request, $ticket, false);
    }

    private function setPayment(Request $request, string $ticket, bool $paid)
    {
        $ticketModel = Ticket::query()->findOrFail($ticket);

        try {
            app(TicketPaymentService::class)->setPaid($ticketModel, $request->user(), $paid);
        } catch (TicketApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode);
        }

        return response()->json([
            'ticketId' => (string) $ticketModel->id,
            'paid' => $paid,
            'message' => $paid ? 'Payment confirmed.' : 'Payment confirmation reverted.',
        ]);
    }

    private function processEnrollment(Ticket $ticket): void
    {
        $regRequest = $ticket->registrationRequest;
        if (!$regRequest) {
            // Ticket has no registration request — nothing to process
            return;
        }

        switch ($regRequest->action) {
            case 'add':
                \App\Models\Enrollment::updateOrCreate([
                    'student_id' => $ticket->student_user_id,
                    'course_id' => $regRequest->course_id,
                ], [
                    'student_id' => $ticket->student_user_id,
                    'course_id' => $regRequest->course_id,
                    'status' => 'active',
                    'enrolled_at' => now(),
                ]);
                break;

            case 'drop':
                \App\Models\Enrollment::where('student_id', $ticket->student_user_id)
                    ->where('course_id', $regRequest->course_id)
                    ->update([
                        'status' => 'dropped',
                        'dropped_at' => now(),
                    ]);
                break;

            case 'swap':
                // Drop the current course
                \App\Models\Enrollment::where('student_id', $ticket->student_user_id)
                    ->where('course_id', $regRequest->course_id)
                    ->update([
                        'status' => 'dropped',
                        'dropped_at' => now(),
                    ]);

                // Enroll in the new (swap) course
                if ($regRequest->swap_with_course_id) {
                    \App\Models\Enrollment::updateOrCreate([
                        'student_id' => $ticket->student_user_id,
                        'course_id' => $regRequest->swap_with_course_id,
                    ], [
                        'student_id' => $ticket->student_user_id,
                        'course_id' => $regRequest->swap_with_course_id,
                        'status' => 'active',
                        'enrolled_at' => now(),
                    ]);
                }
                break;
        }
    }

    public function approve(Request $request, string $id)
    {
        $ticket = Ticket::with('approvalSteps')->findOrFail($id);
        $user = $request->user();

        // Only tickets within the user's scope, and never closed/cancelled ones.
        if ($user->isStudent() || !app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($user, $ticket)) {
            return response()->json(['message' => 'Ticket not found.'], 404);
        }
        if (in_array((string) $ticket->status, ['closed', 'cancelled'], true)) {
            return response()->json([
                'message' => 'This ticket is closed. Reopen it before acting on its approval steps.',
                'status' => (string) $ticket->status,
            ], 422);
        }

        // Idempotency guard: avoid re-processing approvals/enrollments.
        if ($ticket->status === 'approved') {
            return response()->json([
                'ticketId' => (string) $ticket->id,
                'status' => $ticket->status,
                'message' => 'Ticket is already approved.',
            ]);
        }

        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:5000'],
        ]);

        // Sequential gating:
        // - rejected ticket => re-approve the first rejected step to resume the chain
        // - otherwise => first pending step
        $sortedSteps = $ticket->approvalSteps->sortBy('step_order');
        $step = $ticket->status === 'rejected'
            ? $sortedSteps->firstWhere('status', 'rejected')
            : $sortedSteps->firstWhere('status', 'pending');

        if (!$step) {
            // No actionable approval step — allow direct approval only for organisation-wide authority.
            if (!$user->hasFullTicketAccess()) {
                return response()->json([
                    'message' => 'No pending approval step exists for this ticket.',
                ], 422);
            }

            $ticket->status = 'approved';
            $ticket->save();

            // No approval step to hold the comment, so keep it in the ticket's discussion history.
            $this->recordDecisionComment($ticket, $user, $data['comment'] ?? null);

            app(\App\Services\AuditLogService::class)->record(
                $user,
                'TICKET_APPROVED',
                'ticket',
                (string) $ticket->id,
                (string) $ticket->ticket_number,
                'Ticket approved by direct admin action.',
                [
                    'mode' => 'direct_admin',
                    'comment' => $data['comment'] ?? null,
                ],
                $request
            );

            $this->processEnrollment($ticket);

            app(\App\Services\InAppNotificationService::class)
                ->notifyTicketStatusChanged($ticket, $user, 'approved', 'ticket_approved_direct');

            return response()->json([
                'ticketId' => (string) $ticket->id,
                'status' => $ticket->status,
                'message' => 'Ticket approved (direct admin action)',
            ]);
        }

        try {
            $result = app(TicketApprovalService::class)
                ->approveStep($step, $user, $data['comment'] ?? null);
        } catch (TicketApprovalException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], $e->statusCode);
        }

        $ticket = $result['ticket'];

        // Category-specific downstream effect after full approval.
        if ($ticket->status === 'approved' && (string) $ticket->category === 'registration') {
            $this->processEnrollment($ticket);
        }

        app(\App\Services\InAppNotificationService::class)
            ->notifyTicketStatusChanged($ticket, $user, (string) $ticket->status, 'approval_step_actioned');

        return response()->json([
            'ticketId' => (string) $ticket->id,
            'status' => $ticket->status,
            'stepStatus' => $result['step']->status,
            'message' => $ticket->status === 'approved' ? 'Ticket approved' : 'Step approved',
        ]);
    }

    public function reject(Request $request, string $id)
    {
        $ticket = Ticket::with('approvalSteps')->findOrFail($id);
        $user = $request->user();

        // Only tickets within the user's scope, and never closed/cancelled ones.
        if ($user->isStudent() || !app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($user, $ticket)) {
            return response()->json(['message' => 'Ticket not found.'], 404);
        }
        if (in_array((string) $ticket->status, ['closed', 'cancelled'], true)) {
            return response()->json([
                'message' => 'This ticket is closed. Reopen it before acting on its approval steps.',
                'status' => (string) $ticket->status,
            ], 422);
        }

        // Idempotency guard: avoid re-processing repeated reject actions.
        if ($ticket->status === 'rejected') {
            return response()->json([
                'ticketId' => (string) $ticket->id,
                'status' => $ticket->status,
                'message' => 'Ticket is already rejected.',
            ]);
        }

        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:5000'],
        ]);

        // Sequential gating: only the first pending step is actionable.
        $step = $ticket->approvalSteps
            ->where('status', 'pending')
            ->sortBy('step_order')
            ->first();

        if (!$step) {
            // No pending approval step — allow direct rejection only for organisation-wide authority.
            if (!$user->hasFullTicketAccess()) {
                return response()->json([
                    'message' => 'No pending approval step exists for this ticket.',
                ], 422);
            }

            $ticket->status = 'rejected';
            $ticket->save();

            // No approval step to hold the reason, so keep it in the ticket's discussion history.
            $this->recordDecisionComment($ticket, $user, $data['comment'] ?? null);

            app(\App\Services\AuditLogService::class)->record(
                $user,
                'TICKET_REJECTED',
                'ticket',
                (string) $ticket->id,
                (string) $ticket->ticket_number,
                'Ticket rejected by direct admin action.',
                [
                    'mode' => 'direct_admin',
                    'comment' => $data['comment'] ?? null,
                ],
                $request
            );

            app(\App\Services\InAppNotificationService::class)
                ->notifyTicketStatusChanged($ticket, $user, 'rejected', 'ticket_rejected_direct');

            return response()->json([
                'ticketId' => (string) $ticket->id,
                'status' => $ticket->status,
                'message' => 'Ticket rejected (direct admin action)',
            ]);
        }

        try {
            $result = app(TicketApprovalService::class)
                ->rejectStep($step, $user, $data['comment'] ?? null);
        } catch (TicketApprovalException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], $e->statusCode);
        }

        app(\App\Services\InAppNotificationService::class)
            ->notifyTicketStatusChanged($result['ticket'], $user, (string) $result['ticket']->status, 'approval_rejected');

        return response()->json([
            'ticketId' => (string) $result['ticket']->id,
            'status' => $result['ticket']->status,
            'stepStatus' => $result['step']->status,
            'message' => 'Ticket rejected',
        ]);
    }

    /**
     * Direct (stepless) approve/reject has no approval step whose `comment` column can hold the
     * decision note (step decisions store it there via TicketApprovalService), so store it as a
     * regular, student-visible ticket comment so it shows in the ticket's discussion history.
     */
    private function recordDecisionComment(Ticket $ticket, $user, ?string $comment): void
    {
        $comment = trim((string) $comment);
        if ($comment === '') {
            return;
        }

        TicketComment::query()->create([
            'ticket_id' => (int) $ticket->id,
            'author_user_id' => (int) $user->id,
            'content' => $comment,
            'is_internal' => false,
        ]);
    }
}
