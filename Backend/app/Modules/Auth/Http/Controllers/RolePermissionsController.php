<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RolePermissionsController extends Controller
{
    /**
     * GET /api/admin/roles/{roleId}/permissions
     */
    public function index(Request $request, string $roleId): JsonResponse
    {
        $role = Role::query()->findOrFail($roleId);

        $permissions = $role->permissions()
            ->orderBy('permissions.id', 'desc')
            ->get(['permissions.id as id', 'permissions.name', 'permissions.guard_name']);

        return response()->json([
            'data' => $permissions->map(fn (Permission $p) => [
                'id' => (string) $p->id,
                'name' => $p->name,
                'guardName' => $p->guard_name,
            ]),
        ]);
    }

    /**
     * POST /api/admin/roles/{roleId}/permissions
     * Body: { "permissionIds": [1,2,3] }
     */
    public function attach(Request $request, string $roleId): JsonResponse
    {
        $role = Role::query()->findOrFail($roleId);

        $data = $request->validate([
            // An empty array is allowed: it clears every permission from the role.
            'permissionIds' => ['present', 'array'],
            'permissionIds.*' => ['integer', 'min:1'],
        ]);

        $permissionIds = array_map('intval', $data['permissionIds']);

        // Only attach existing permissions
        $permissions = Permission::query()
            ->whereIn('id', $permissionIds)
            ->get(['id']);

        // sync() replaces the role's whole permission set with exactly this list.
        $role->permissions()->sync($permissions->pluck('id')->toArray());

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'ROLE_PERMISSIONS_UPDATED',
            'role',
            (string) $role->id,
            $role->name,
            'Admin updated the permissions assigned to a role.',
            [
                'permission_ids' => $permissions->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            ],
            $request
        );

        return response()->json([
            'data' => true,
        ]);
    }
}
