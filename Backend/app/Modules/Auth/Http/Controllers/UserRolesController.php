<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserRolesController extends Controller
{
    /**
     * GET /api/admin/users/{userId}/roles
     */
    public function index(Request $request, string $userId): JsonResponse
    {
        $user = User::query()->findOrFail($userId);

        $roles = $user->roles()
            ->orderBy('id', 'desc')
            ->get(['id', 'name', 'guard_name']);

        return response()->json([
            'data' => $roles->map(fn (Role $r) => [
                'id' => (string) $r->id,
                'name' => $r->name,
                'guardName' => $r->guard_name,
                'departmentId' => $r->pivot?->department_id !== null ? (string) $r->pivot->department_id : null,
            ]),
        ]);
    }

    /**
     * POST /api/admin/users/{userId}/roles
     * Body: { "roleId": 1, "departmentId": 10 }
     */
    public function attach(Request $request, string $userId): JsonResponse
    {
        $user = User::query()->findOrFail($userId);

        $data = $request->validate([
            'roleId' => ['required', 'integer', 'exists:roles,id'],
            'departmentId' => ['nullable', 'integer', 'exists:departments,id'],
        ]);

        $role = Role::query()->findOrFail((int) $data['roleId']);
        $departmentId = array_key_exists('departmentId', $data) && $data['departmentId'] !== null
            ? (int) $data['departmentId']
            : null;

        if ($role->name === 'department_manager' && $departmentId === null) {
            return response()->json([
                'message' => 'departmentId is required when assigning department_manager.',
            ], 422);
        }

        if ($role->name === 'head_supervisor' && $departmentId !== null) {
            return response()->json([
                'message' => 'head_supervisor must be assigned globally (departmentId must be null).',
            ], 422);
        }

        $existing = DB::table('role_user')
            ->where('user_id', $user->id)
            ->where('role_id', $role->id)
            ->when($departmentId === null, fn ($q) => $q->whereNull('department_id'))
            ->when($departmentId !== null, fn ($q) => $q->where('department_id', $departmentId))
            ->exists();

        if (!$existing) {
            DB::table('role_user')->insert([
                'role_id' => $role->id,
                'user_id' => $user->id,
                'department_id' => $departmentId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            app(\App\Services\AuditLogService::class)->record(
                $request->user(),
                'USER_ROLE_ASSIGNED',
                'user',
                (string) $user->id,
                $user->name,
                'Admin assigned a role to a user.',
                [
                    'role_id' => (string) $role->id,
                    'role_name' => $role->name,
                    'department_id' => $departmentId !== null ? (string) $departmentId : null,
                ],
                $request
            );
        }

        return response()->json([
            'data' => true,
            'roleId' => (string) $role->id,
            'departmentId' => $departmentId !== null ? (string) $departmentId : null,
        ]);
    }

    /**
     * DELETE /api/admin/users/{userId}/roles/{roleId}
     */
    public function destroy(Request $request, string $userId, string $roleId): JsonResponse
    {
        $user = User::query()->findOrFail($userId);

        $deleted = DB::table('role_user')
            ->where('user_id', $user->id)
            ->where('role_id', (int) $roleId)
            ->delete();

        if ($deleted > 0) {
            $role = Role::query()->find($roleId);

            app(\App\Services\AuditLogService::class)->record(
                $request->user(),
                'USER_ROLE_REVOKED',
                'user',
                (string) $user->id,
                $user->name,
                'Admin revoked a role from a user.',
                [
                    'role_id' => (string) $roleId,
                    'role_name' => $role?->name,
                ],
                $request
            );
        }

        return response()->json([
            'data' => $deleted > 0,
        ]);
    }
}
