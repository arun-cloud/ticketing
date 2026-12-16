<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RolesController extends Controller
{
    /**
     * Roles the application logic depends on by name; they cannot be renamed or deleted.
     */
    public const BUILT_IN_ROLES = ['admin', 'staff', 'student', 'department_manager', 'head_supervisor'];

    private function isBuiltIn(string $name): bool
    {
        return in_array($name, self::BUILT_IN_ROLES, true);
    }

    public function index(Request $request): JsonResponse
    {
        $roles = Role::query()
            ->orderBy('id', 'desc')
            ->get(['id', 'name', 'guard_name']);

        return response()->json([
            'data' => $roles->map(fn (Role $r) => [
                'id' => (string) $r->id,
                'name' => $r->name,
                'guardName' => $r->guard_name,
                'builtIn' => $this->isBuiltIn((string) $r->name),
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:roles,name'],
            'guardName' => ['sometimes', 'string', 'max:255'],
        ]);

        $role = Role::create([
            'name' => (string) $data['name'],
            'guard_name' => (string) ($data['guardName'] ?? 'web'),
        ]);

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'ROLE_CREATED',
            'role',
            (string) $role->id,
            $role->name,
            'Admin created a new role.',
            ['guard_name' => $role->guard_name],
            $request
        );

        return response()->json([
            'data' => [
                'id' => (string) $role->id,
                'name' => $role->name,
                'guardName' => $role->guard_name,
            ],
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $role = Role::query()->findOrFail($id);

        return response()->json([
            'data' => [
                'id' => (string) $role->id,
                'name' => $role->name,
                'guardName' => $role->guard_name,
            ],
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $role = Role::query()->findOrFail($id);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($role->id)],
            'guardName' => ['sometimes', 'string', 'max:255'],
        ]);

        $oldName = (string) $role->name;
        $newName = array_key_exists('name', $data) ? trim((string) $data['name']) : $oldName;

        if ($this->isBuiltIn($oldName) && ($newName !== $oldName || array_key_exists('guardName', $data))) {
            return response()->json([
                'message' => 'Built-in roles cannot be renamed or modified.',
            ], 422);
        }

        if ($newName === '') {
            return response()->json([
                'message' => 'The role name cannot be empty.',
            ], 422);
        }

        if ($newName !== $oldName && $this->isBuiltIn($newName)) {
            return response()->json([
                'message' => 'That name is reserved for a built-in role.',
            ], 422);
        }

        DB::transaction(function () use ($role, $data, $oldName, $newName) {
            $role->name = $newName;
            if (array_key_exists('guardName', $data)) {
                $role->guard_name = (string) $data['guardName'];
            }
            $role->save();

            // users.role stores the primary role by name; keep it in sync on rename.
            if ($newName !== $oldName) {
                User::query()->where('role', $oldName)->update(['role' => $newName]);
            }
        });

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'ROLE_UPDATED',
            'role',
            (string) $role->id,
            $role->name,
            'Admin updated a role.',
            ['guard_name' => $role->guard_name],
            $request
        );

        return response()->json([
            'data' => [
                'id' => (string) $role->id,
                'name' => $role->name,
                'guardName' => $role->guard_name,
            ],
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $role = Role::query()->findOrFail($id);

        if ($this->isBuiltIn((string) $role->name)) {
            return response()->json([
                'message' => 'Built-in roles cannot be deleted.',
            ], 422);
        }

        $assignedCount = User::query()
            ->where(function ($q) use ($role) {
                $q->where('role', $role->name)
                    ->orWhereHas('roles', fn ($r) => $r->where('roles.id', $role->id));
            })
            ->count();

        if ($assignedCount > 0) {
            return response()->json([
                'message' => "This role is still assigned to {$assignedCount} user(s). Reassign them before deleting it.",
                'assignedUsers' => $assignedCount,
            ], 422);
        }

        DB::transaction(function () use ($role) {
            $role->permissions()->detach();
            $role->departments()->detach();
            $role->delete();
        });

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'ROLE_DELETED',
            'role',
            (string) $role->id,
            $role->name,
            'Admin deleted a role.',
            ['guard_name' => $role->guard_name],
            $request
        );

        return response()->json(['data' => true]);
    }
}
