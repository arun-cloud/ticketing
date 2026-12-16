<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class RbacSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        // ---- RBAC seed (roles + permissions) ----
        $permissionNames = [
            // Admin users
            'admin.users.manage',
            'admin.users.view',

            // Admin RBAC management
            'admin.roles.manage',
            'admin.permissions.manage',
            'admin.roles.assign',
            'admin.roles.permissions.view',

            // Admin ticketing
            'admin.tickets.view_all',
            'admin.approvals.view_all',

            // Admin sidebar pages
            'admin.dashboard.view',
            'admin.departments.view',
            'admin.audit-log.view',
            'admin.reports.view',
            'admin.settings.view',

            // Staff/student ticketing
            'tickets.view_any',
            'tickets.view_all',
            'tickets.assign',
            'tickets.approve',
            'tickets.close',
            'tickets.create',
            'tickets.escalate',
            'reports.view_all',
        ];

        $permissions = [];
        foreach ($permissionNames as $name) {
            $permissions[$name] = Permission::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]);
        }

        $rolesByName = [
            'admin' => Role::query()->firstOrCreate(['name' => 'admin', 'guard_name' => 'web']),
            'staff' => Role::query()->firstOrCreate(['name' => 'staff', 'guard_name' => 'web']),
            'student' => Role::query()->firstOrCreate(['name' => 'student', 'guard_name' => 'web']),
            'department_manager' => Role::query()->firstOrCreate(['name' => 'department_manager', 'guard_name' => 'web']),
            'head_supervisor' => Role::query()->firstOrCreate(['name' => 'head_supervisor', 'guard_name' => 'web']),
        ];

        // Assign permissions to roles
        $rolesByName['admin']->permissions()->sync([
            // Users
            $permissions['admin.users.manage']->id,
            $permissions['admin.users.view']->id,

            // RBAC
            $permissions['admin.roles.manage']->id,
            $permissions['admin.permissions.manage']->id,
            $permissions['admin.roles.assign']->id,
            $permissions['admin.roles.permissions.view']->id,

            // Ticketing / Admin sidebar
            $permissions['admin.dashboard.view']->id,
            $permissions['admin.tickets.view_all']->id,
            $permissions['admin.approvals.view_all']->id,

            $permissions['admin.departments.view']->id,
            $permissions['admin.audit-log.view']->id,
            $permissions['admin.reports.view']->id,
            $permissions['admin.settings.view']->id,
            $permissions['tickets.view_all']->id,
            $permissions['tickets.escalate']->id,
            $permissions['tickets.close']->id,
            $permissions['tickets.create']->id,
            $permissions['reports.view_all']->id,
        ]);

        $rolesByName['staff']->permissions()->sync([
            $permissions['tickets.view_any']->id,
            $permissions['tickets.assign']->id,
            $permissions['tickets.approve']->id,
            $permissions['tickets.create']->id,
        ]);

        $rolesByName['student']->permissions()->sync([
            $permissions['tickets.view_any']->id,
        ]);

        $rolesByName['department_manager']->permissions()->sync([
            $permissions['tickets.view_any']->id,
            $permissions['tickets.assign']->id,
            $permissions['tickets.approve']->id,
            $permissions['tickets.escalate']->id,
            $permissions['tickets.close']->id,
            $permissions['tickets.create']->id,
        ]);

        $rolesByName['head_supervisor']->permissions()->sync([
            $permissions['tickets.view_all']->id,
            $permissions['reports.view_all']->id,
            $permissions['tickets.escalate']->id,
        ]);

        // Map legacy users.role into role_user pivot so RBAC works immediately.
        $users = User::query()->select(['id', 'role'])->get();
        foreach ($users as $u) {
            $legacyRole = (string) ($u->role ?? 'student');
            $targetRole = $rolesByName[$legacyRole] ?? $rolesByName['student'];
            $u->roles()->sync([$targetRole->id]);
        }
    }
}
