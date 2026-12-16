<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Ticketing\Exceptions\TicketApprovalException;
use App\Modules\Ticketing\Http\Resources\TicketResource;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Services\TicketApprovalService;
use App\Modules\Ticketing\Services\TicketInitiationService;
use Illuminate\Http\Request;

/**
 * Staff-initiated tickets: the forms a staff member may open, finding the student a ticket is
 * about, and the student's electronic acknowledgement. (Creation itself is POST /api/tickets with
 * `studentId` — the same endpoint and validation students use.)
 */
class TicketFormsController extends Controller
{
    /** GET /api/admin/ticket-forms — forms the signed-in staff member may open. */
    public function forms(Request $request, TicketInitiationService $initiation)
    {
        $user = $request->user();
        if (!$user || $user->isStudent() || !$user->canPerform('tickets.create')) {
            return response()->json(['message' => 'You are not allowed to open tickets.'], 403);
        }

        $isArabic = app()->getLocale() === 'ar';
        $departments = Department::query()->get()->keyBy('id');

        return response()->json([
            'data' => $initiation->formsFor($user)->map(function (TicketCategory $c) use ($isArabic, $departments) {
                $nameAr = (string) ($c->name_ar ?? '');
                $instructionEn = (string) ($c->student_instruction ?? '');
                $instructionAr = (string) ($c->student_instruction_ar ?? '');
                $department = $c->initiator_department_id ? ($departments[$c->initiator_department_id] ?? null) : null;

                return [
                    'id' => (string) $c->id,
                    'key' => $c->code ?: $c->name,
                    'name' => $isArabic && $nameAr !== '' ? $nameAr : (string) $c->name,
                    'nameEn' => (string) $c->name,
                    'nameAr' => $nameAr,
                    'initiator' => $c->initiator ?: TicketCategory::INITIATOR_STUDENT,
                    'initiatorDepartment' => $department
                        ? ($isArabic && $department->name_ar ? $department->name_ar : $department->name)
                        : null,
                    'hasPeriodFields' => (bool) $c->has_period_fields,
                    'studentInstruction' => $isArabic && $instructionAr !== '' ? $instructionAr : $instructionEn,
                ];
            })->values(),
        ]);
    }

    /** GET /api/admin/students?q= — find the student a ticket is about (name, email or student number). */
    public function students(Request $request)
    {
        $user = $request->user();
        if (!$user || $user->isStudent() || !$user->canPerform('tickets.create')) {
            return response()->json(['message' => 'You are not allowed to open tickets.'], 403);
        }

        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => []]);
        }

        $students = User::query()
            ->where('role', 'student')
            ->where(fn ($s) => $s->whereNull('status')->orWhere('status', '!=', 'suspended'))
            ->where(fn ($s) => $s->where('name', 'like', "%{$q}%")
                ->orWhere('email', 'like', "%{$q}%")
                ->orWhere('student_id', 'like', "%{$q}%"))
            ->with('studentProfile')
            ->orderBy('name')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => $students->map(fn (User $s) => [
                'id' => (string) $s->id,
                'name' => $s->name,
                'email' => $s->email,
                'studentId' => $s->student_id,
                'program' => $s->studentProfile?->program,
            ])->values(),
        ]);
    }

    /** POST /api/tickets/{id}/acknowledge — the student confirms they have read the ticket. */
    public function acknowledge(Request $request, string $id, TicketApprovalService $approvals)
    {
        $user = $request->user();
        $ticket = Ticket::query()->findOrFail($id);

        if (!$user->isStudent() || (int) $ticket->student_user_id !== (int) $user->id || !$ticket->isVisibleToStudent()) {
            return response()->json(['message' => 'Ticket not found.'], 404);
        }
        if (in_array((string) $ticket->status, ['closed', 'cancelled', 'rejected'], true)) {
            return response()->json(['message' => 'This ticket is no longer active.'], 422);
        }

        $step = $ticket->approvalSteps()->where('status', 'pending')->orderBy('step_order')->first();
        if (!$step || !$step->isStudentAcknowledgement()) {
            return response()->json(['message' => 'There is nothing to acknowledge on this ticket.'], 422);
        }

        try {
            $result = $approvals->acknowledgeStep($step, $user);
        } catch (TicketApprovalException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode);
        }

        app(\App\Services\InAppNotificationService::class)
            ->notifyTicketStatusChanged($result['ticket'], $user, (string) $result['ticket']->status, 'student_acknowledged');

        $ticket = $result['ticket']->fresh();
        $ticket->load(['createdBy', 'student.studentProfile', 'assignedTo', 'attachments', 'comments.author',
            'approvalSteps.approver', 'approvalSteps.department', 'approvalSteps.actionedBy', 'payment', 'periodDetail']);

        return new TicketResource($ticket);
    }
}
