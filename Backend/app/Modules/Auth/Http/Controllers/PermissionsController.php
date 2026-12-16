<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PermissionsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $permissions = Permission::query()
            ->orderBy('id', 'desc')
            ->get(['id', 'name', 'guard_name']);

        return response()->json([
            'data' => $permissions->map(fn (Permission $p) => [
                'id' => (string) $p->id,
                'name' => $p->name,
                'guardName' => $p->guard_name,
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:permissions,name'],
            'guardName' => ['sometimes', 'string', 'max:255'],
        ]);

        $permission = Permission::create([
            'name' => (string) $data['name'],
            'guard_name' => (string) ($data['guardName'] ?? 'web'),
        ]);

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'PERMISSION_CREATED',
            'permission',
            (string) $permission->id,
            $permission->name,
            'Admin created a new permission.',
            ['guard_name' => $permission->guard_name],
            $request
        );

        return response()->json([
            'data' => [
                'id' => (string) $permission->id,
                'name' => $permission->name,
                'guardName' => $permission->guard_name,
            ],
        ], 201);
    }
}
