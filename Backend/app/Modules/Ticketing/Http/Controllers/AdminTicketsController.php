<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Ticketing\Http\Resources\TicketResource;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Services\TicketVisibilityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AdminTicketsController extends Controller
{
    public function __construct()
    {
        \App\Support\RuntimeGuard::ensure();
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $context = $this->buildVisibleTicketsQuery($request);

        if ($context === null) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $pageSize = (int) $request->query('pageSize', 20);
        if ($pageSize <= 0) {
            $pageSize = 20;
        }
        $pageSize = min($pageSize, 200);

        if ($context['query'] === null) {
            // Department-scoped viewer without any department scope: nothing is visible.
            return response()->json([
                'data' => [],
                'meta' => [
                    'total' => 0,
                    'currentPage' => 1,
                    'lastPage' => 1,
                    'pageSize' => $pageSize,
                ],
                'departments' => [],
                'categories' => [],
            ]);
        }

        $isStaff = $context['isStaff'];

        $tickets = $context['query']
            ->with([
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
            ])
            ->latest('created_at')
            ->paginate($pageSize);

        $departmentsQuery = Department::query()->orderBy('name');

        if ($isStaff && $user->department) {
            $departmentsQuery->where('name', $user->department);
        }

        $departments = $departmentsQuery
            ->get(['id', 'name'])
            ->map(fn (Department $d) => [
                'id' => (string) $d->id,
                'name' => $d->name,
            ])
            ->values();

        $categories = TicketCategory::query()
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
                'lastPage' => $tickets->lastPage(),
                'pageSize' => $pageSize,
            ],
            'departments' => $departments,
            'categories' => $categories,
        ]);
    }

    /**
     * GET /api/admin/tickets/export
     * Same permission gate, visibility scoping and filters as index(), streamed as a UTF-8 CSV
     * (with BOM so Excel renders Arabic text correctly).
     */
    public function export(Request $request)
    {
        $context = $this->buildVisibleTicketsQuery($request);

        if ($context === null) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $query = $context['query'];
        $isArabic = app()->getLocale() === 'ar';
        $categoryNames = $this->categoryNameMap($isArabic);
        $filename = 'tickets-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($query, $isArabic, $categoryNames) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Ticket Number',
                'Title',
                'Category',
                'Status',
                'Priority',
                'Department',
                'Created By',
                'Assigned To',
                'Created At',
                'Updated At',
            ]);

            if ($query !== null) {
                $rows = $query
                    ->with(['createdBy', 'student.studentProfile', 'assignedTo', 'department', 'approvalSteps.department'])
                    ->latest('created_at')
                    ->orderByDesc('id')
                    ->lazy(500);

                foreach ($rows as $ticket) {
                    /** @var Ticket $ticket */
                    $category = (string) ($ticket->category ?? '');

                    fputcsv($out, [
                        $this->csvSafe((string) $ticket->ticket_number),
                        $this->csvSafe((string) $ticket->title),
                        $this->csvSafe($categoryNames[$category] ?? $category),
                        (string) $ticket->status,
                        (string) $ticket->priority,
                        $this->csvSafe($this->exportDepartmentLabel($ticket, $isArabic)),
                        $this->csvSafe((string) ($ticket->student?->name ?? $ticket->createdBy?->name ?? '')),
                        $this->csvSafe((string) ($ticket->assignedTo?->name ?? '')),
                        optional($ticket->created_at)->toDateTimeString() ?? '',
                        optional($ticket->updated_at)->toDateTimeString() ?? '',
                    ]);
                }
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /**
     * GET /api/admin/tickets/assignable-users
     * Every active non-student account (built-in staff/admin AND custom staff roles) that a ticket
     * can be assigned to. Gated like the assign endpoint itself (full access or tickets.assign), so
     * it doesn't require the unrelated user-management permissions.
     */
    public function assignableUsers(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->isStudent() || !$user->canPerform('tickets.assign')) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $assignments = app(\App\Modules\Ticketing\Services\TicketAssignmentService::class);

        // Only members of the "staff" role are offered. For one ticket: only those who can act on
        // its current step (exactly what assigning accepts). Without a ticket (bulk assign): all
        // active staff — each assignment is still validated per ticket.
        if ($request->filled('ticketId')) {
            $ticket = Ticket::query()->findOrFail((int) $request->query('ticketId'));
            if (!app(TicketVisibilityService::class)->canView($user, $ticket)) {
                return response()->json(['error' => 'Ticket not found.'], 404);
            }
            $candidates = $assignments->eligibleUsers($ticket);
        } else {
            $candidates = $assignments->staffMembers();
        }

        if ($request->filled('q')) {
            $needle = mb_strtolower((string) $request->query('q'));
            $candidates = $candidates->filter(fn (User $u) => str_contains(mb_strtolower($u->name . ' ' . $u->email), $needle));
        }

        return response()->json(['data' => $candidates->map(fn (User $u) => [
            'id' => (string) $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role,
            'department' => $u->department,
            'departmentId' => $u->department_id ? (string) $u->department_id : null,
        ])->values()]);
    }

    /**
     * Shared by index() and export(): applies the permission gate, the permission-based visibility
     * scope and the request filters.
     *
     * @return array{query: \Illuminate\Database\Eloquent\Builder|null, isStaff: bool}|null
     *         null => forbidden; ['query' => null] => the viewer can see no tickets at all.
     */
    private function buildVisibleTicketsQuery(Request $request): ?array
    {
        // One visibility rule for every endpoint — see TicketVisibilityService.
        $user = $request->user();
        $visibility = app(TicketVisibilityService::class);
        if (!$user || $user->isStudent() || !$visibility->hasAnyViewPermission($user)) {
            return null;
        }

        $isStaff = !$user->hasFullTicketAccess();
        $currentStepOnly = filter_var($request->query('currentStepOnly', false), FILTER_VALIDATE_BOOL);

        $query = Ticket::query();
        if (!$visibility->constrain($query, $user, $currentStepOnly)) {
            return ['query' => null, 'isStaff' => $isStaff];
        }

        if ($request->filled('user_id')) {
            $query->where('student_user_id', (int) $request->query('user_id'));
        }

        if ($request->filled('q')) {
            $q = (string) $request->query('q');
            $query->where(function ($w) use ($q) {
                $w->where('title', 'like', "%{$q}%")
                    ->orWhere('ticket_number', 'like', "%{$q}%")
                    // Staff find a student by name or academic number.
                    ->orWhereHas('student', function ($u) use ($q) {
                        $u->where('name', 'like', "%{$q}%")
                            ->orWhere('student_id', 'like', "%{$q}%");
                    });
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

        return ['query' => $query, 'isStaff' => $isStaff];
    }

    /**
     * Category code / legacy name => display name in the active locale.
     *
     * @return array<string, string>
     */
    private function categoryNameMap(bool $isArabic): array
    {
        $hasCode = Schema::hasColumn('ticket_categories', 'code');
        $hasNameAr = Schema::hasColumn('ticket_categories', 'name_ar');

        $map = [];
        $columns = array_filter(['name', $hasCode ? 'code' : null, $hasNameAr ? 'name_ar' : null]);

        foreach (TicketCategory::query()->get($columns) as $c) {
            $nameEn = (string) $c->name;
            $nameAr = $hasNameAr ? (string) ($c->name_ar ?? '') : '';
            $label = $isArabic && $nameAr !== '' ? $nameAr : $nameEn;

            $map[$nameEn] = $label;
            if ($hasCode && !empty($c->code)) {
                $map[(string) $c->code] = $label;
            }
        }

        return $map;
    }

    /** Ticket department for export: assigned department, else the current pending step's department. */
    private function exportDepartmentLabel(Ticket $ticket, bool $isArabic): string
    {
        $department = $ticket->getRelationValue('department');

        if (!$department) {
            $department = $ticket->approvalSteps
                ->where('status', 'pending')
                ->sortBy('step_order')
                ->first()
                ?->getRelationValue('department');
        }

        if (!$department) {
            return '';
        }

        $nameAr = (string) ($department->name_ar ?? '');

        return $isArabic && $nameAr !== '' ? $nameAr : (string) $department->name;
    }

    /** Neutralise spreadsheet formula injection for user-controlled cells. */
    private function csvSafe(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    public function show(Request $request, string $id)
    {
        // Strong check to avoid data leaks if middleware changes.
        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        if (!app(TicketVisibilityService::class)->hasAnyViewPermission($user)) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $ticket = Ticket::with([
            'createdBy', 'student.studentProfile',
            'assignedTo',
            'attachments',
            'comments.author',
            'approvalSteps.approver',
            'department',
            'registrationRequest',
            'payment',
            'periodDetail',
        ])->findOrFail($id);

        // Same permission-based visibility rule as index().
        if (!$this->userCanViewTicket($user, $ticket)) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        return new TicketResource($ticket);
    }

    /**
     * Whether a staff user may open this ticket: ticket-viewing permission plus the department
     * scope used by the ticket list (current step of their department, tickets they actioned,
     * or tickets assigned to them). Org-wide authorities see everything.
     * Shared by the admin and the general ticket endpoints so they can't drift apart.
     */
    public function userCanViewTicket($user, Ticket $ticket): bool
    {
        return $user && !$user->isStudent() && app(TicketVisibilityService::class)->canView($user, $ticket);
    }
}
