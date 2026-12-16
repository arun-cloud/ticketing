<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Modules\Ticketing\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleDepartmentScopesController extends Controller
{
    /**
     * GET /api/admin/roles/{roleId}/departments
     */
    public function index(Request $request, string $roleId): JsonResponse
    {
        $role = Role::query()->with(['departments:id,name'])->findOrFail($roleId);

        return response()->json([
            'data' => $role->departments
                ->map(fn (Department $d) => [
                    'id' => (string) $d->id,
                    'name' => $d->name,
                ])
                ->values(),
        ]);
    }

    /**
     * PUT /api/admin/roles/{roleId}/departments
     * Body: { departmentIds: number[] }
     */
    public function update(Request $request, string $roleId): JsonResponse
    {
        $role = Role::query()->findOrFail($roleId);

        $data = $request->validate([
            'departmentIds' => ['array'],
            'departmentIds.*' => ['integer', 'exists:departments,id'],
        ]);

        $departmentIds = collect($data['departmentIds'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $role->departments()->sync($departmentIds);

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'ROLE_DEPARTMENT_SCOPE_UPDATED',
            'role',
            (string) $role->id,
            $role->name,
            'Admin updated role department scope.',
            [
                'department_ids' => array_map('strval', $departmentIds),
            ],
            $request
        );

        $role->load(['departments:id,name']);

        return response()->json([
            'data' => $role->departments
                ->map(fn (Department $d) => [
                    'id' => (string) $d->id,
                    'name' => $d->name,
                ])
                ->values(),
        ]);
    }
}
