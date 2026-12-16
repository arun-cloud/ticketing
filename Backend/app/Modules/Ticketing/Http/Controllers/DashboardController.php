<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Models\User;
use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Http\Resources\TicketResource;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Services\TicketVisibilityService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct()
    {
        \App\Support\RuntimeGuard::ensure();
    }

    private const TERMINAL_STATUSES = ['approved', 'closed', 'rejected', 'cancelled'];

    public function stats(Request $request)
    {
        $userId = (int) $request->user()->id;
        $baseQuery = Ticket::query()->where('student_user_id', $userId)->whereNotNull('student_visible_at');

        $total = (clone $baseQuery)->count();

        $open = (clone $baseQuery)->where('status', 'open')->count();
        $inProgress = (clone $baseQuery)->where('status', 'in_progress')->count();
        $inReview = (clone $baseQuery)->where('status', 'in_review')->count();
        $pendingApproval = (clone $baseQuery)
            ->whereIn('status', ['pending', 'pending_approval'])
            ->count();
        $closed = (clone $baseQuery)->where('status', 'closed')->count();
        $cancelled = (clone $baseQuery)->where('status', 'cancelled')->count();
        $resolved = (clone $baseQuery)->whereIn('status', ['approved', 'closed'])->count();

        $urgent = (clone $baseQuery)->where('priority', 'urgent')->count();

        return response()->json([
            'total' => $total,
            'open' => $open,
            'inProgress' => $inProgress,
            'inReview' => $inReview,
            'pendingApproval' => $pendingApproval,
            'resolved' => $resolved,
            'cancelled' => $cancelled,
            'closed' => $closed,
            'urgent' => $urgent,
        ]);
    }

    /**
     * GET /api/admin/dashboard
     * Admin: all tickets. Staff: only own department tickets.
     */
    public function adminOverview(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $canDashboardAll = $user->hasPermission('admin.dashboard.view');
        $canDashboardScoped = $user->hasPermission('admin.dashboard.view_scoped');

        if (!$canDashboardAll && !$canDashboardScoped) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $visibility = app(TicketVisibilityService::class);
        if (!$visibility->hasAnyViewPermission($user)) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        $base = Ticket::query();
        // Organisation-wide dashboard needs the full dashboard permission AND full ticket
        // visibility (permission-based, so custom roles work); otherwise it is scoped.
        $mustScopeDashboard = !$canDashboardAll || !$user->hasFullTicketAccess();

        // Scoped dashboard = exactly the tickets this user sees in the tickets list
        // (shared rule — see TicketVisibilityService), so the numbers always match.
        if ($mustScopeDashboard && !$visibility->constrain($base, $user)) {
            return response()->json([
                'stats' => [
                    'totalTickets' => 0,
                    'open' => 0,
                    'pendingApproval' => 0,
                    'unassigned' => 0,
                    'resolved' => 0,
                    'escalated' => 0,
                    'urgent' => 0,
                    'totalUsers' => 0,
                ],
                'recentTickets' => [],
                'pendingApprovals' => [],
                'alertTickets' => [],
            ]);
        }

        $stats = [
            'totalTickets' => (clone $base)->count(),
            'open' => (clone $base)->where('status', 'open')->count(),
            'pendingApproval' => (clone $base)
                ->whereHas('approvalSteps', function ($s) {
                    $s->where('status', 'pending')
                        ->whereRaw(
                            'ticket_approval_steps.step_order = (
                                select min(t2.step_order)
                                from ticket_approval_steps t2
                                where t2.ticket_id = ticket_approval_steps.ticket_id
                                  and t2.status = ?
                            )',
                            ['pending']
                        );
                })
                ->count(),
            'unassigned' => (clone $base)->whereNull('assigned_to')->whereNotIn('status', ['closed', 'approved'])->count(),
            'resolved' => (clone $base)->whereIn('status', ['approved', 'closed'])->count(),
            // Real escalations: tickets with an "escalated" event (TicketApprovalService::escalate).
            'escalated' => $this->whereEscalated(clone $base)->count(),
            // Urgent priority among tickets still in flight.
            'urgent' => (clone $base)->where('priority', 'urgent')->whereNotIn('status', self::TERMINAL_STATUSES)->count(),
            'totalUsers' => ($canDashboardAll && $user->hasFullTicketAccess() && $user->hasPermission('admin.users.view')) ? User::query()->count() : 0,
        ];

        $recentTickets = (clone $base)
            ->with(['createdBy', 'student.studentProfile', 'assignedTo', 'attachments', 'comments.author', 'approvalSteps.approver', 'approvalSteps.department', 'department'])
            ->latest('updated_at')
            ->limit(6)
            ->get();

        $pendingApprovals = (clone $base)
            ->with(['createdBy', 'student.studentProfile', 'assignedTo', 'attachments', 'comments.author', 'approvalSteps.approver', 'approvalSteps.department', 'department'])
            ->whereHas('approvalSteps', function ($s) {
                $s->where('status', 'pending')
                    ->whereRaw(
                        'ticket_approval_steps.step_order = (
                            select min(t2.step_order)
                            from ticket_approval_steps t2
                            where t2.ticket_id = ticket_approval_steps.ticket_id
                              and t2.status = ?
                        )',
                        ['pending']
                    );
            })
            ->latest('updated_at')
            ->limit(6)
            ->get();

        // Alerts: in-flight tickets that were actually escalated or are urgent priority.
        $alertTickets = (clone $base)
            ->with(['createdBy', 'student.studentProfile', 'assignedTo', 'attachments', 'comments.author', 'approvalSteps.approver', 'approvalSteps.department', 'department'])
            ->whereNotIn('status', self::TERMINAL_STATUSES)
            ->where(function ($q) {
                $q->where('priority', 'urgent');
                $this->whereEscalated($q, 'or');
            })
            ->latest('updated_at')
            ->limit(5)
            ->get();

        return response()->json([
            'stats' => $stats,
            'recentTickets' => TicketResource::collection($recentTickets)->toArray($request),
            'pendingApprovals' => TicketResource::collection($pendingApprovals)->toArray($request),
            'alertTickets' => TicketResource::collection($alertTickets)->toArray($request),
        ]);
    }

    /**
     * Restrict to tickets that have an "escalated" ticket event.
     */
    private function whereEscalated($query, string $boolean = 'and')
    {
        $sub = fn ($q) => $q->select('ticket_id')->from('ticket_events')->where('event_type', 'escalated');

        return $boolean === 'or'
            ? $query->orWhereIn('tickets.id', $sub)
            : $query->whereIn('tickets.id', $sub);
    }
}
