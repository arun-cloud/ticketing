<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Closing tickets becomes its own permission ("tickets.close") instead of riding on
 * "tickets.assign". Granted by default to the admin and department_manager roles; admins can
 * grant it to any other role from Roles & Permissions.
 */
return new class extends Migration
{
    private const ROLES = ['admin', 'department_manager'];

    public function up(): void
    {
        $now = now();
        $permissionId = DB::table('permissions')->where('name', 'tickets.close')->where('guard_name', 'web')->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => 'tickets.close',
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        $roleIds = DB::table('roles')->whereIn('name', self::ROLES)->where('guard_name', 'web')->pluck('id');
        foreach ($roleIds as $roleId) {
            $exists = DB::table('permission_role')->where('permission_id', $permissionId)->where('role_id', $roleId)->exists();
            if (!$exists) {
                DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'tickets.close')->value('id');
        if ($permissionId) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
