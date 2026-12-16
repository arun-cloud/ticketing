<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;

class AuditLogsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $pageSize = (int) $request->query('pageSize', 50);
        if ($pageSize <= 0) {
            $pageSize = 50;
        }
        $pageSize = min($pageSize, 200);

        $query = $this->baseQuery($request);
        $logs = $query->paginate($pageSize);

        return response()->json([
            'data' => $logs->getCollection()->map(fn (AuditLog $log) => $this->payload($log))->values(),
            'meta' => [
                'total' => $logs->total(),
                'currentPage' => $logs->currentPage(),
                'lastPage' => $logs->lastPage(),
                'pageSize' => $pageSize,
            ],
            'actions' => AuditLog::query()->select('action')->distinct()->orderBy('action')->pluck('action')->values(),
        ]);
    }

    public function export(Request $request)
    {
        $logs = $this->baseQuery($request)
            ->orderByDesc('created_at')
            ->get();

        $rows = collect([
            ['Timestamp', 'Actor', 'Action', 'Target', 'Target ID', 'Details', 'IP Address', 'User Agent'],
        ])->concat($logs->map(function (AuditLog $log) {
            $payload = $this->payload($log);

            return [
                $payload['timestamp'],
                $payload['actor']['name'] ?? '',
                $payload['action'],
                $payload['target'],
                $payload['targetId'],
                $payload['details'] ?? '',
                $payload['ip'] ?? '',
                $log->user_agent ?? '',
            ];
        }));

        $csv = $rows->map(function (array $row) {
            return collect($row)
                ->map(fn ($value) => '"' . str_replace('"', '""', (string) $value) . '"')
                ->implode(',');
        })->implode("\n");

        return Response::streamDownload(function () use ($csv) {
            echo $csv;
        }, 'audit-log.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function baseQuery(Request $request)
    {
        $query = AuditLog::query()->with('actor')->orderByDesc('created_at');

        $action = $request->query('action');
        if (is_string($action) && $action !== 'all' && $action !== '') {
            $query->where('action', $action);
        }

        $search = $request->query('search');
        if (is_string($search) && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('action', 'like', '%' . $search . '%')
                    ->orWhere('target_id', 'like', '%' . $search . '%')
                    ->orWhere('target_name', 'like', '%' . $search . '%')
                    ->orWhere('details', 'like', '%' . $search . '%')
                    ->orWhereHas('actor', function ($actorQuery) use ($search) {
                        $actorQuery->where('name', 'like', '%' . $search . '%')
                            ->orWhere('email', 'like', '%' . $search . '%');
                    });
            });
        }

        return $query;
    }

    private function payload(AuditLog $log): array
    {
        $actor = $log->actor;

        return [
            'id' => (string) $log->id,
            'actor' => $actor ? [
                'id' => (string) $actor->id,
                'name' => $actor->name,
                'email' => $actor->email,
                'role' => $actor->role ?? 'staff',
                'department' => $actor->department,
                'departmentId' => $actor->department_id ? (string) $actor->department_id : null,
                'studentId' => $actor->student_id,
                'status' => $actor->status ?? 'active',
                'createdAt' => optional($actor->created_at)?->toISOString(),
                'lastLogin' => optional($actor->last_login_at)?->toISOString(),
            ] : [
                'id' => 'system',
                'name' => 'System',
                'email' => 'system@local',
                'role' => 'admin',
                'status' => 'active',
                'createdAt' => null,
                'lastLogin' => null,
            ],
            'action' => $log->action,
            'target' => $log->target_name ?? ucfirst((string) ($log->target_type ?? 'Item')),
            'targetId' => $log->target_id ?? '—',
            'details' => $log->details,
            'timestamp' => $log->created_at->toISOString(),
            'ip' => $log->ip_address,
        ];
    }
}
