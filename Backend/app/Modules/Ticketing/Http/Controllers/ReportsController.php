<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketCategory;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /api/admin/reports/summary
 *
 * Aggregated ticket statistics for the admin Reports page. Visibility mirrors the admin
 * tickets list (AdminTicketsController::index): org-wide users see everything, everyone
 * else sees the department-scoped set they could open from that list.
 */
class ReportsController extends Controller
{
    public function __construct()
    {
        \App\Support\RuntimeGuard::ensure();
    }

    /** Ticket status buckets used across the report. */
    private const OPEN_STATUSES = ['open', 'pending', 'pending_approval'];
    private const IN_PROGRESS_STATUSES = ['in_progress', 'in_review'];
    private const RESOLVED_STATUSES = ['approved', 'closed'];
    private const TERMINAL_STATUSES = ['approved', 'closed', 'rejected', 'cancelled'];

    /** Statuses this system uses; others (legacy data) are listed only when tickets have them. */
    private const STATUSES = ['open', 'in_review', 'approved', 'closed', 'rejected', 'cancelled'];
    private const PRIORITIES = ['urgent', 'high', 'medium', 'low'];

    private const DEFAULT_SLA_HOURS = ['urgent' => 4, 'high' => 24, 'medium' => 48, 'low' => 72];
    private const SLA_WARNING_RATIO = 0.8;
    private const MONTHS = 6;

    public function summary(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        app(\App\Modules\Licensing\LicenseService::class)->assertActive();

        [$tickets, $seriesTickets, $seriesStart] = $this->filteredTickets($request, $user);
        $sla = $this->slaHours();
        $now = Carbon::now();

        return response()->json($this->buildPayload($tickets, $seriesTickets, $sla, $now, $seriesStart, $user));
    }

    /**
     * GET /api/admin/reports/export — the tickets behind the report (same filters and
     * visibility as the summary), one row per ticket, as CSV.
     */
    public function export(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'Forbidden.'], 403);
        }

        [$rows] = $this->filteredTickets($request, $user);
        $ids = $rows->pluck('id')->all();
        $isArabic = app()->getLocale() === 'ar';
        $categoryMeta = $this->categoryMeta();

        $details = Ticket::query()
            ->whereIn('id', $ids ?: [0])
            ->with(['student:id,name', 'assignedTo:id,name', 'payment'])
            ->get(['id', 'ticket_number', 'title', 'student_user_id', 'assigned_to'])
            ->keyBy('id');
        [$resolvedAt] = $this->resolvedAtMap($rows);
        // Payment status only for tickets whose chain has a payment step (same as the summary).
        $withPaymentStep = DB::table('ticket_approval_steps')
            ->whereIn('ticket_id', $ids ?: [0])
            ->where('requires_payment', true)
            ->pluck('ticket_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $lines = [[
            'Ticket', 'Title', 'Student', 'Category', 'Status', 'Priority', 'Department',
            'Assigned to', 'Payment', 'Created at', 'Resolved at', 'Resolution hours',
        ]];

        foreach ($rows->sortByDesc(fn ($r) => $r['createdAt']->getTimestamp()) as $row) {
            $ticket = $details[$row['id']] ?? null;
            $meta = $categoryMeta[(string) $row['category']] ?? null;
            $category = $isArabic && !empty($meta['nameAr']) ? $meta['nameAr'] : ($meta['nameEn'] ?? (string) $row['category']);
            $dept = $row['department'];
            $resolved = in_array($row['status'], self::RESOLVED_STATUSES, true)
                ? ($resolvedAt[$row['id']] ?? $row['updatedAt'])
                : null;
            $payment = isset($withPaymentStep[$row['id']]) ? $ticket?->payment : null;

            $lines[] = [
                $ticket?->ticket_number ?? (string) $row['id'],
                $ticket?->title ?? '',
                $ticket?->student?->name ?? '',
                $category,
                $row['status'],
                $row['priority'],
                $isArabic && $dept['nameAr'] !== '' ? $dept['nameAr'] : $dept['nameEn'],
                $ticket?->assignedTo?->name ?? '',
                $payment ? ($payment->paid ? 'paid' : 'pending') : '',
                $row['createdAt']->toDateTimeString(),
                $resolved?->toDateTimeString() ?? '',
                $resolved ? (string) round(max(0, $resolved->getTimestamp() - $row['createdAt']->getTimestamp()) / 3600, 1) : '',
            ];
        }

        // UTF-8 BOM so Excel shows Arabic correctly.
        $csv = "\u{FEFF}" . collect($lines)
            ->map(fn (array $line) => collect($line)
                ->map(fn ($v) => '"' . str_replace('"', '""', (string) $v) . '"')
                ->implode(','))
            ->implode("\n");

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, 'tickets-report-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * The visible tickets for the request's filters (date range on created_at, department),
     * plus the 6-month series set. Shared by the summary and the export.
     *
     * @return array{0: Collection, 1: Collection, 2: CarbonInterface}
     */
    private function filteredTickets(Request $request, $user): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'department' => ['nullable', 'string', 'max:255'],
        ]);

        $from = !empty($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : null;
        $to = !empty($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : null;
        $departmentFilter = trim((string) ($validated['department'] ?? ''));

        $now = Carbon::now();
        $seriesEnd = ($to && $to->lessThan($now) ? $to->copy() : $now->copy())->startOfMonth();
        $seriesStart = $seriesEnd->copy()->subMonths(self::MONTHS - 1)->startOfMonth();

        $base = $this->visibleTicketsQuery($user);
        if ($base === null) {
            return [collect(), collect(), $seriesStart];
        }

        $base->with(['department', 'approvalSteps.department'])
            ->select(['id', 'category', 'status', 'priority', 'department_id', 'assigned_to', 'created_at', 'updated_at']);

        // Range-filtered set feeds every block except the monthly series, which always shows
        // the 6 months ending at `to` (or now) so the trend is comparable across filters.
        $rangeQuery = clone $base;
        if ($from) {
            $rangeQuery->where('created_at', '>=', $from);
        }
        if ($to) {
            $rangeQuery->where('created_at', '<=', $to);
        }

        $seriesQuery = (clone $base)
            ->where('created_at', '>=', $seriesStart)
            ->where('created_at', '<', $seriesEnd->copy()->addMonth());

        $tickets = $this->withDerivedDepartment($rangeQuery->get());
        $seriesTickets = $this->withDerivedDepartment($seriesQuery->get());

        if ($departmentFilter !== '') {
            $matches = fn (array $row) => strcasecmp($row['department']['key'], $departmentFilter) === 0;
            $tickets = $tickets->filter($matches)->values();
            $seriesTickets = $seriesTickets->filter($matches)->values();
        }

        return [$tickets, $seriesTickets, $seriesStart];
    }

    /**
     * @param Collection<int, array> $tickets
     * @param Collection<int, array> $seriesTickets
     */
    private function buildPayload(Collection $tickets, Collection $seriesTickets, array $sla, CarbonInterface $now, CarbonInterface $seriesStart, $user): array
    {
        $isArabic = app()->getLocale() === 'ar';
        $total = $tickets->count();
        $countIn = fn (Collection $rows, array $statuses) => $rows->filter(fn ($r) => in_array($r['status'], $statuses, true))->count();

        $resolved = $countIn($tickets, self::RESOLVED_STATUSES);

        // ── Status / priority ────────────────────────────────────
        $byStatus = [];
        foreach (self::STATUSES as $status) {
            $byStatus[] = ['status' => $status, 'count' => $tickets->where('status', $status)->count()];
        }
        foreach ($tickets->pluck('status')->unique() as $status) {
            if (!in_array($status, self::STATUSES, true)) {
                $byStatus[] = ['status' => $status, 'count' => $tickets->where('status', $status)->count()];
            }
        }

        $byPriority = [];
        foreach (self::PRIORITIES as $priority) {
            $byPriority[] = ['priority' => $priority, 'count' => $tickets->where('priority', $priority)->count()];
        }

        // ── Category ─────────────────────────────────────────────
        $categoryMeta = $this->categoryMeta();
        $byCategory = $tickets->groupBy(fn ($r) => (string) $r['category'])
            ->map(function (Collection $rows, string $raw) use ($categoryMeta, $isArabic) {
                $meta = $categoryMeta[$raw] ?? null;
                $nameEn = $meta['nameEn'] ?? $raw;
                $nameAr = $meta['nameAr'] ?? '';

                return [
                    'key' => $meta['key'] ?? $raw,
                    'name' => $isArabic && $nameAr !== '' ? $nameAr : $nameEn,
                    'nameEn' => $nameEn,
                    'nameAr' => $nameAr,
                    'count' => $rows->count(),
                ];
            })
            // A category stored under both its code and legacy name collapses into one row.
            ->groupBy('key')
            ->map(fn (Collection $rows) => array_merge($rows->first(), ['count' => $rows->sum('count')]))
            ->sortByDesc('count')
            ->values()
            ->all();

        // ── Department ───────────────────────────────────────────
        $byDepartment = $tickets->groupBy(fn ($r) => $r['department']['key'])
            ->map(function (Collection $rows) use ($countIn, $isArabic) {
                $dept = $rows->first()['department'];
                $deptTotal = $rows->count();
                $deptResolved = $countIn($rows, self::RESOLVED_STATUSES);

                return [
                    'key' => $dept['key'],
                    'name' => $isArabic && $dept['nameAr'] !== '' ? $dept['nameAr'] : $dept['nameEn'],
                    'nameEn' => $dept['nameEn'],
                    'nameAr' => $dept['nameAr'],
                    'total' => $deptTotal,
                    'open' => $countIn($rows, self::OPEN_STATUSES),
                    'inProgress' => $countIn($rows, self::IN_PROGRESS_STATUSES),
                    'resolved' => $deptResolved,
                    'rejected' => $countIn($rows, ['rejected']),
                    'cancelled' => $countIn($rows, ['cancelled']),
                    'resolutionRate' => $this->rate($deptResolved, $deptTotal),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        // ── Monthly volume (last 6 months) ───────────────────────
        $monthCounts = $seriesTickets->groupBy(fn ($r) => $r['createdAt']->format('Y-m'))->map->count();
        $monthCreatedResolved = $seriesTickets
            ->filter(fn ($r) => in_array($r['status'], self::RESOLVED_STATUSES, true))
            ->groupBy(fn ($r) => $r['createdAt']->format('Y-m'))->map->count();
        $monthly = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $key = $seriesStart->copy()->addMonths($i)->format('Y-m');
            $monthly[] = [
                'month' => $key,
                'total' => (int) ($monthCounts[$key] ?? 0),
                'resolved' => (int) ($monthCreatedResolved[$key] ?? 0),
            ];
        }

        // ── Resolution time ──────────────────────────────────────
        [$avgResolutionHours, $resolutionBasis] = $this->averageResolutionHours($tickets);

        // ── SLA (open tickets only) ──────────────────────────────
        $slaCounts = ['onTrack' => 0, 'warning' => 0, 'breached' => 0];
        $openTickets = $tickets->filter(fn ($r) => !in_array($r['status'], self::TERMINAL_STATUSES, true));
        foreach ($openTickets as $row) {
            $hours = (float) ($sla['hours'][$row['priority']] ?? $sla['hours']['medium']);
            if ($hours <= 0) {
                $slaCounts['onTrack']++;
                continue;
            }
            $elapsedHours = max(0, $now->getTimestamp() - $row['createdAt']->getTimestamp()) / 3600;
            if ($elapsedHours >= $hours) {
                $slaCounts['breached']++;
            } elseif ($elapsedHours >= $hours * self::SLA_WARNING_RATIO) {
                $slaCounts['warning']++;
            } else {
                $slaCounts['onTrack']++;
            }
        }

        return [
            'totals' => [
                'total' => $total,
                'open' => $countIn($tickets, self::OPEN_STATUSES),
                'inProgress' => $countIn($tickets, self::IN_PROGRESS_STATUSES),
                'resolved' => $resolved,
                'rejected' => $countIn($tickets, ['rejected']),
                'cancelled' => $countIn($tickets, ['cancelled']),
            ],
            'resolutionRate' => $this->rate($resolved, $total),
            'avgResolutionHours' => $avgResolutionHours,
            'resolutionTimeBasis' => $resolutionBasis,
            'byStatus' => $byStatus,
            'byPriority' => $byPriority,
            'byCategory' => $byCategory,
            'byDepartment' => $byDepartment,
            'monthly' => $monthly,
            'sla' => array_merge([
                'source' => $sla['source'],
                'hours' => $sla['hours'],
                'warningRatio' => self::SLA_WARNING_RATIO,
                'tracked' => $openTickets->count(),
            ], $slaCounts),
            'slaSource' => $sla['source'],
            'payments' => $this->paymentStats($tickets, $isArabic),
            'byStaff' => $this->staffStats($tickets, $isArabic),
            'departments' => $this->departmentOptions($user, $isArabic),
            'generatedAt' => $now->toIso8601String(),
        ];
    }

    /**
     * Payments for chains with a "requires payment" step: waiting for the student / waiting for
     * the department to confirm (ticket is at the payment step) / confirmed, plus the queue per
     * confirming department.
     */
    private function paymentStats(Collection $tickets, bool $isArabic): array
    {
        $empty = ['total' => 0, 'awaitingStudent' => 0, 'pendingConfirmation' => 0, 'confirmed' => 0, 'byDepartment' => []];
        if (!Schema::hasTable('ticket_payments') || $tickets->isEmpty()) {
            return $empty;
        }

        $status = $tickets->pluck('status', 'id');
        $payments = DB::table('ticket_payments')->whereIn('ticket_id', $tickets->pluck('id')->all())->get(['ticket_id', 'paid']);
        if ($payments->isEmpty()) {
            return $empty;
        }

        $paymentSteps = DB::table('ticket_approval_steps')
            ->whereIn('ticket_id', $payments->pluck('ticket_id')->all())
            ->where('requires_payment', true)
            ->get(['ticket_id', 'department_id', 'step_order']);
        $currentOrders = DB::table('ticket_approval_steps')
            ->whereIn('ticket_id', $payments->pluck('ticket_id')->all())
            ->where('status', 'pending')
            ->groupBy('ticket_id')
            ->select('ticket_id', DB::raw('MIN(step_order) as step_order'))
            ->pluck('step_order', 'ticket_id');
        $departments = Department::query()->whereIn('id', $paymentSteps->pluck('department_id')->filter()->all())->get()->keyBy('id');

        $out = $empty;
        $queue = [];
        foreach ($payments as $payment) {
            $step = $paymentSteps->firstWhere('ticket_id', $payment->ticket_id);
            if (!$step) {
                continue;
            }
            $out['total']++;
            if ($payment->paid) {
                $out['confirmed']++;
                continue;
            }
            if (in_array($status[$payment->ticket_id] ?? '', self::TERMINAL_STATUSES, true)) {
                continue;
            }
            $atPaymentStep = (int) ($currentOrders[$payment->ticket_id] ?? 0) === (int) $step->step_order;
            if ($atPaymentStep) {
                $out['pendingConfirmation']++;
                $dept = $departments[$step->department_id] ?? null;
                $key = $dept?->name ?? '';
                $queue[$key] ??= [
                    'key' => $key,
                    'name' => $dept ? ($isArabic && $dept->name_ar ? $dept->name_ar : $dept->name) : '',
                    'pending' => 0,
                ];
                $queue[$key]['pending']++;
            } else {
                $out['awaitingStudent']++;
            }
        }

        $out['byDepartment'] = collect($queue)->sortByDesc('pending')->values()->all();

        return $out;
    }

    /**
     * Per staff member, over the report's tickets: steps approved / rejected, average time to
     * decide (from when the step became current — the previous decision, or ticket creation —
     * to the decision), and open tickets currently assigned to them.
     */
    private function staffStats(Collection $tickets, bool $isArabic): array
    {
        if ($tickets->isEmpty()) {
            return [];
        }

        $ids = $tickets->pluck('id')->all();
        $createdAt = $tickets->mapWithKeys(fn ($r) => [$r['id'] => $r['createdAt']]);
        $steps = DB::table('ticket_approval_steps')
            ->whereIn('ticket_id', $ids)
            ->orderBy('ticket_id')->orderBy('step_order')
            ->get(['ticket_id', 'step_order', 'status', 'actioned_by', 'actioned_at']);

        $stats = [];
        $previousDecision = [];
        foreach ($steps as $step) {
            if (!$step->actioned_by || !$step->actioned_at || !in_array($step->status, ['approved', 'rejected'], true)) {
                continue;
            }
            $decidedAt = Carbon::parse($step->actioned_at);
            $startedAt = $previousDecision[$step->ticket_id] ?? $createdAt[$step->ticket_id] ?? $decidedAt;
            $previousDecision[$step->ticket_id] = $decidedAt;

            $id = (int) $step->actioned_by;
            $stats[$id] ??= ['approved' => 0, 'rejected' => 0, 'hours' => 0.0, 'decisions' => 0, 'assignedOpen' => 0];
            $stats[$id][$step->status]++;
            $stats[$id]['decisions']++;
            $stats[$id]['hours'] += max(0, $decidedAt->getTimestamp() - $startedAt->getTimestamp()) / 3600;
        }

        foreach ($tickets as $row) {
            if (!empty($row['assignedTo']) && !in_array($row['status'], self::TERMINAL_STATUSES, true)) {
                $id = (int) $row['assignedTo'];
                $stats[$id] ??= ['approved' => 0, 'rejected' => 0, 'hours' => 0.0, 'decisions' => 0, 'assignedOpen' => 0];
                $stats[$id]['assignedOpen']++;
            }
        }

        if ($stats === []) {
            return [];
        }

        $users = \App\Models\User::query()->whereIn('id', array_keys($stats))->get(['id', 'name', 'department'])->keyBy('id');

        return collect($stats)
            ->map(fn (array $s, int $id) => [
                'userId' => (string) $id,
                'name' => $users[$id]->name ?? '—',
                'department' => $users[$id]->department ?? null,
                'approved' => $s['approved'],
                'rejected' => $s['rejected'],
                'decisions' => $s['decisions'],
                'avgDecisionHours' => $s['decisions'] > 0 ? round($s['hours'] / $s['decisions'], 1) : null,
                'assignedOpen' => $s['assignedOpen'],
            ])
            ->sortByDesc(fn ($s) => $s['decisions'] * 1000 + $s['assignedOpen'])
            ->values()
            ->all();
    }

    private function rate(int $part, int $total): float
    {
        return $total > 0 ? round(($part / $total) * 100, 1) : 0.0;
    }

    /**
     * Average hours from created_at to the moment a ticket was resolved.
     * Approved tickets: the `ticket_approved` event logged when the final approval step
     * completes. Anything resolved without such an event (closed tickets, legacy data)
     * falls back to updated_at, the best available approximation.
     *
     * @return array{0: float|null, 1: array{events: int, updatedAt: int}}
     */
    private function averageResolutionHours(Collection $tickets): array
    {
        $resolvedRows = $tickets->filter(fn ($r) => in_array($r['status'], self::RESOLVED_STATUSES, true));
        $basis = ['events' => 0, 'updatedAt' => 0];
        if ($resolvedRows->isEmpty()) {
            return [null, $basis];
        }

        [$resolvedAt] = $this->resolvedAtMap($resolvedRows);

        $sumHours = 0.0;
        foreach ($resolvedRows as $row) {
            $end = $resolvedAt[$row['id']] ?? null;
            if ($end) {
                $basis['events']++;
            } else {
                $end = $row['updatedAt'];
                $basis['updatedAt']++;
            }
            $sumHours += max(0, $end->getTimestamp() - $row['createdAt']->getTimestamp()) / 3600;
        }

        return [round($sumHours / $resolvedRows->count(), 1), $basis];
    }

    /**
     * ticket id => when it was resolved: the latest `ticket_approved` / `ticket_closed` event.
     * Tickets without such an event are absent (callers fall back to updated_at).
     *
     * @return array{0: array<int, CarbonInterface>}
     */
    private function resolvedAtMap(Collection $rows): array
    {
        $resolvedAt = [];
        $ids = $rows->filter(fn ($r) => in_array($r['status'], self::RESOLVED_STATUSES, true))->pluck('id');
        if ($ids->isEmpty() || !Schema::hasTable('ticket_events')) {
            return [$resolvedAt];
        }

        foreach ($ids->chunk(500) as $chunk) {
            DB::table('ticket_events')
                ->whereIn('ticket_id', $chunk->all())
                ->whereIn('event_type', ['ticket_approved', 'ticket_closed'])
                ->groupBy('ticket_id')
                ->select('ticket_id', DB::raw('MAX(created_at) as resolved_at'))
                ->get()
                ->each(function ($e) use (&$resolvedAt) {
                    $resolvedAt[(int) $e->ticket_id] = Carbon::parse($e->resolved_at);
                });
        }

        return [$resolvedAt];
    }

    /**
     * Flatten tickets into plain rows carrying the department the tickets list would show:
     * the ticket's own department, else the current pending approval step's department
     * (same order as TicketResource), else — for finished chains — the last step's department.
     *
     * @return Collection<int, array>
     */
    private function withDerivedDepartment(Collection $tickets): Collection
    {
        return $tickets->map(function (Ticket $ticket) {
            $dept = $ticket->getRelationValue('department');

            if (!$dept) {
                $steps = $ticket->approvalSteps->sortBy('step_order');
                $dept = $steps->where('status', 'pending')->first()?->department
                    ?? $steps->filter(fn ($s) => $s->department_id !== null)->last()?->department;
            }

            $nameEn = (string) ($dept?->name ?? '');

            return [
                'id' => (int) $ticket->id,
                'category' => (string) $ticket->category,
                'status' => strtolower((string) $ticket->status),
                'priority' => strtolower((string) $ticket->priority),
                'assignedTo' => $ticket->assigned_to ? (int) $ticket->assigned_to : null,
                'createdAt' => $ticket->created_at ?? Carbon::now(),
                'updatedAt' => $ticket->updated_at ?? $ticket->created_at ?? Carbon::now(),
                'department' => [
                    // Empty key = no department (rendered as "Unassigned" by the UI).
                    'key' => $nameEn,
                    'nameEn' => $nameEn,
                    'nameAr' => (string) ($dept?->name_ar ?? ''),
                ],
            ];
        })->values();
    }

    /**
     * Lookup of raw tickets.category value (code or legacy name) → category metadata.
     *
     * @return array<string, array{key: string, nameEn: string, nameAr: string}>
     */
    private function categoryMeta(): array
    {
        $hasCode = Schema::hasColumn('ticket_categories', 'code');
        $hasNameAr = Schema::hasColumn('ticket_categories', 'name_ar');

        $map = [];
        TicketCategory::query()
            ->get(array_filter(['id', 'name', $hasCode ? 'code' : null, $hasNameAr ? 'name_ar' : null]))
            ->each(function (TicketCategory $c) use (&$map, $hasCode, $hasNameAr) {
                $meta = [
                    'key' => (string) (($hasCode ? $c->code : null) ?: $c->name),
                    'nameEn' => (string) $c->name,
                    'nameAr' => $hasNameAr ? (string) ($c->name_ar ?? '') : '',
                ];
                $map[(string) $c->name] = $meta;
                if ($hasCode && $c->code) {
                    $map[(string) $c->code] = $meta;
                }
            });

        return $map;
    }

    /**
     * SLA hours per priority from system_settings (section "sla") when available,
     * otherwise built-in defaults.
     *
     * @return array{source: string, hours: array<string, float|int>}
     */
    private function slaHours(): array
    {
        $hours = self::DEFAULT_SLA_HOURS;
        $source = 'default';

        if (Schema::hasTable('system_settings')) {
            $raw = DB::table('system_settings')->where('section', 'sla')->value('value');
            $value = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

            if (is_array($value)) {
                // Accept {"urgent":4,...}, {"urgent":{"hours":4},...} or the same nested
                // under "hours"/"priorities".
                $candidates = $value['hours'] ?? $value['priorities'] ?? $value;
                $found = false;
                foreach (self::PRIORITIES as $priority) {
                    $entry = is_array($candidates) ? ($candidates[$priority] ?? null) : null;
                    if (is_array($entry)) {
                        $entry = $entry['hours'] ?? null;
                    }
                    if (is_numeric($entry) && (float) $entry > 0) {
                        $hours[$priority] = $entry + 0;
                        $found = true;
                    }
                }
                if ($found) {
                    $source = 'settings';
                }
            }
        }

        return ['source' => $source, 'hours' => $hours];
    }

    private function departmentOptions($user, bool $isArabic): array
    {
        $query = Department::query()->orderBy('name');

        if (!$user->hasFullTicketAccess()) {
            if ($user->hasPermission('tickets.view_selected_departments')) {
                $query->whereIn('id', app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->selectedDepartmentIds($user) ?: [0]);
            } elseif ($user->department) {
                $query->where('name', $user->department);
            } else {
                return [];
            }
        }

        return $query->get()
            ->map(function (Department $d) use ($isArabic) {
                $nameAr = (string) ($d->name_ar ?? '');

                return [
                    'key' => (string) $d->name,
                    'name' => $isArabic && $nameAr !== '' ? $nameAr : (string) $d->name,
                    'nameEn' => (string) $d->name,
                    'nameAr' => $nameAr,
                ];
            })
            ->values()
            ->all();
    }

    // ── Visibility (shared TicketVisibilityService) ──

    /**
     * Returns the base query of tickets the user may see, or null when they see none.
     */
    private function visibleTicketsQuery($user): ?Builder
    {
        // Same visibility rule as the ticket list and ticket pages.
        $query = Ticket::query();

        return app(\App\Modules\Ticketing\Services\TicketVisibilityService::class)->constrain($query, $user)
            ? $query
            : null;
    }
}
