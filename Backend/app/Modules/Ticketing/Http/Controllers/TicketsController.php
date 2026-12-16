<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Http\Resources\TicketResource;
use App\Modules\Ticketing\Http\Requests\CreateTicketRequest;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketAttachment;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketEvent;
use App\Modules\Ticketing\Services\TicketApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TicketsController extends Controller
{
    public function __construct()
    {
        \App\Support\RuntimeGuard::ensure();
    }

    public function index(Request $request)
    {
        $query = Ticket::query();

        // "My tickets": tickets about the signed-in student that have been released to them
        // (staff-initiated forms stay hidden while they are internal drafts).
        $query->where('student_user_id', (int) $request->user()->id)->whereNotNull('student_visible_at');

        if ($request->filled('q')) {
            $q = (string) $request->query('q');
            $query->where(function ($w) use ($q) {
                $w->where('title', 'like', "%{$q}%")
                  ->orWhere('ticket_number', 'like', "%{$q}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('category')) {
            $selectedCategory = (string) $request->query('category');
            $legacyName = null;
            if (Schema::hasColumn('ticket_categories', 'code')) {
                $legacyName = TicketCategory::query()->where('code', $selectedCategory)->value('name');
            }

            $query->where(function ($q) use ($selectedCategory, $legacyName) {
                $q->where('category', $selectedCategory);
                if (is_string($legacyName) && $legacyName !== '') {
                    $q->orWhere('category', $legacyName);
                }
            });
        }

        if ($request->filled('department')) {
            $departmentName = (string) $request->query('department');

            // Department filter now maps to the current pending approval step's department.
            $query->whereHas('approvalSteps', function ($s) use ($departmentName) {
                $s->where('status', 'pending')
                    ->whereRaw(
                        'ticket_approval_steps.step_order = (
                            select min(t2.step_order)
                            from ticket_approval_steps t2
                            where t2.ticket_id = ticket_approval_steps.ticket_id
                              and t2.status = ?
                        )',
                        ['pending']
                    )
                    ->whereHas('department', function ($d) use ($departmentName) {
                        $d->where('name', $departmentName);
                    });
            });
        }

        if ($request->filled('priority')) {
            $query->where('priority', (string) $request->query('priority'));
        }

        $pageSize = (int) $request->query('pageSize', 20);
        if ($pageSize <= 0) $pageSize = 20;

        $tickets = $query
            ->latest('created_at')
            ->paginate($pageSize);

        $departments = Department::query()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Department $d) => [
                'id' => (string) $d->id,
                'name' => $d->name,
            ])
            ->values();

        // Students only see the forms they can open themselves (staff forms are opened by the
        // administration, e.g. academic warnings).
        $categories = TicketCategory::query()
            ->when(
                Schema::hasColumn('ticket_categories', 'approval_chain_active'),
                fn ($q) => $q->where('approval_chain_active', true)
            )
            ->when($request->user()->isStudent() && Schema::hasColumn('ticket_categories', 'initiator'), fn ($q) => $q->where(
                fn ($w) => $w->whereNull('initiator')->orWhere('initiator', TicketCategory::INITIATOR_STUDENT)
            ))
            ->orderBy('name')
            ->get(array_filter([
                'id',
                'name',
                Schema::hasColumn('ticket_categories', 'name_ar') ? 'name_ar' : null,
                Schema::hasColumn('ticket_categories', 'code') ? 'code' : null,
                Schema::hasColumn('ticket_categories', 'has_period_fields') ? 'has_period_fields' : null,
                Schema::hasColumn('ticket_categories', 'student_instruction') ? 'student_instruction' : null,
                Schema::hasColumn('ticket_categories', 'student_instruction_ar') ? 'student_instruction_ar' : null,
            ]))
            ->map(function (TicketCategory $c) {
                $isArabic = app()->getLocale() === 'ar';
                $nameAr = (string) ($c->name_ar ?? '');
                $nameEn = (string) $c->name;
                $instructionAr = (string) ($c->student_instruction_ar ?? '');
                $instructionEn = (string) ($c->student_instruction ?? '');

                return [
                    'id' => (string) $c->id,
                    'name' => $isArabic && $nameAr !== '' ? $nameAr : $nameEn,
                    'nameEn' => $nameEn,
                    'nameAr' => $nameAr,
                    'key' => $c->code ?: $c->name,
                    'hasPeriodFields' => (bool) $c->has_period_fields,
                    'studentInstruction' => $isArabic && $instructionAr !== '' ? $instructionAr : $instructionEn,
                    'studentInstructionEn' => $instructionEn,
                    'studentInstructionAr' => $instructionAr,
                ];
            })
            ->values();

        return response()->json([
            'data' => TicketResource::collection($tickets)->toArray($request),
            'meta' => [
                'total' => $tickets->total(),
                'currentPage' => $tickets->currentPage(),
                'pageSize' => $pageSize,
            ],
            'departments' => $departments,
            'categories' => $categories,
        ]);
    }

    public function show(Request $request, string $id)
    {
        // Students may only open their own tickets. Respond 404 (not 403) so ticket IDs
        // belonging to other students can't be probed. Staff/admin access is unchanged.
        $user = $request->user();
        if ((string) ($user->role ?? 'student') === 'student') {
            Ticket::query()
                ->whereKey($id)
                ->where('student_user_id', (int) $user->id)
                ->whereNotNull('student_visible_at')
                ->firstOrFail();
        } elseif (!app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->canView($user, Ticket::query()->findOrFail($id))) {
            // SECURITY: staff only see tickets within their scope (same rule as the admin endpoint).
            return response()->json(['message' => 'Ticket not found.'], 404);
        }

        $ticket = Ticket::with([
            'createdBy', 'student.studentProfile',
            'assignedTo',
            'attachments',
            'comments.author',
            'approvalSteps.approver',
            'approvalSteps.department',
            'approvalSteps.actionedBy',
            'registrationRequest',
            'payment',
            'periodDetail',
        ])->findOrFail($id);

        return new TicketResource($ticket);
    }

    /**
     * POST /api/tickets/{id}/cancel
     */
    public function cancel(Request $request, string $id)
    {
        $ticket = Ticket::query()->findOrFail($id);
        $user = $request->user();

        if ((int) $ticket->created_by !== (int) $user->id) {
            return response()->json(['message' => 'You can only cancel your own ticket.'], 403);
        }

        // A staff-initiated form (e.g. a warning) can be withdrawn only while it is still an
        // internal draft — not after it has been issued to the student.
        if ($ticket->isStaffInitiated() && $ticket->isVisibleToStudent()) {
            return response()->json(['message' => 'This ticket has already been issued to the student and can no longer be withdrawn.'], 422);
        }

        if (in_array((string) $ticket->status, ['closed', 'approved', 'rejected', 'cancelled'], true)) {
            return response()->json([
                'message' => 'Ticket cannot be cancelled in its current state.',
                'status' => (string) $ticket->status,
            ], 422);
        }

        $ticket->status = 'cancelled';
        $ticket->save();

        TicketEvent::query()->create([
            'ticket_id' => (int) $ticket->id,
            'actor_user_id' => (int) $user->id,
            'event_type' => 'ticket_cancelled',
            'metadata' => [
                'from_status' => (string) $ticket->getOriginal('status'),
                'to_status' => 'cancelled',
            ],
        ]);

        app(\App\Services\AuditLogService::class)->record(
            $user,
            'TICKET_CANCELLED',
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            'Ticket was cancelled by its creator.',
            [
                'from_status' => (string) $ticket->getOriginal('status'),
                'to_status' => 'cancelled',
            ],
            $request
        );

        $ticket->load([
            'createdBy', 'student.studentProfile',
            'assignedTo',
            'attachments',
            'comments.author',
            'approvalSteps.approver',
            'approvalSteps.department',
            'approvalSteps.actionedBy',
            'registrationRequest',
            'payment',
            'periodDetail',
        ]);

        return new TicketResource($ticket);
    }

    /**
     * POST /api/tickets
     */
    public function store(CreateTicketRequest $request)
    {
        $actor = $request->user();
        $initiation = app(\App\Modules\Ticketing\Services\TicketInitiationService::class);
        $categoryModel = $initiation->findCategory((string) $request->input('category'));

        // Who may open this form (students: student forms only; staff: tickets.create + department).
        if ($reason = $initiation->denialReason($actor, $categoryModel)) {
            return response()->json(['message' => $reason], 403);
        }

        // Staff open tickets ABOUT a student; students open their own.
        if ($actor->isStudent()) {
            $student = $actor;
        } else {
            $student = $initiation->resolveStudent($request->filled('studentId') ? (int) $request->input('studentId') : null);
            if (!$student) {
                $message = 'Choose the student this ticket is about.';

                return response()->json(['message' => $message, 'errors' => ['studentId' => [$message]]], 422);
            }
        }

        $ticket = app(\App\Modules\Ticketing\Services\TicketCreationService::class)->create($actor, $categoryModel, $student, [
            'title' => $request->input('title'),
            'description' => (string) $request->input('description'),
            'category' => (string) $request->input('category'),
            'status' => (string) $request->input('status', 'open'),
            'priority' => $request->input('priority'),
            'due_date' => $request->filled('due_date') ? $request->input('due_date') : null,
            'period_start_date' => $request->input('period_start_date'),
            'period_end_date' => $request->input('period_end_date'),
        ]);

        // Upload attachments (S3 by default — see filesystems.attachments_disk).
        $uploadedAttachments = $request->hasFile('attachments')
            ? app(\App\Modules\Ticketing\Services\TicketAttachmentStorage::class)
                ->storeMany($ticket, $request->file('attachments'), $request->user())
            : [];

        $ticket->load([
            'attachments',
            'approvalSteps',
            'registrationRequest',
            'payment',
            'periodDetail',
            'student.studentProfile',
        ]);

        app(\App\Services\InAppNotificationService::class)
            ->notifyTicketCreated($ticket, $request->user());

        return (new TicketResource($ticket))
            ->response()
            ->setStatusCode(201);
    }
}
