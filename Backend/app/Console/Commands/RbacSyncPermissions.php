<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Console\Command;

class RbacSyncPermissions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'rbac:sync-permissions {--force : Re-sync role permission mappings}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create missing RBAC permissions and sync role->permission mappings';

    public function handle(): int
    {
        $permissionNames = [
            // Admin users
            'admin.users.manage',
            'admin.users.view',
            'admin.users.profile.view',

            // Admin RBAC management
            'admin.roles.manage',
            'admin.permissions.manage',
            'admin.roles.assign',
            'admin.roles.permissions.view',

            // Admin ticketing
            'admin.tickets.view_all',
            'admin.approvals.view_all',
            'admin.approvals.view_scoped',

            // Admin management areas (one permission per sidebar page)
            'admin.dashboard.view',
            'admin.dashboard.view_scoped',
            'admin.departments.view',
            'admin.audit-log.view',
            'admin.reports.view',
            'admin.settings.view',
            'admin.events.manage',

            // Staff/student ticketing
            'tickets.view_scoped',
            'tickets.view_selected_departments',
            'tickets.view_any',
            'tickets.assign',
            'tickets.approve',
            'tickets.escalate',
            'tickets.close',
            'tickets.create',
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
        ];

        $force = (bool) $this->option('force');

        // By default this only ADDS the standard permissions, so anything granted on the Roles page
        // survives. --force resets the built-in roles to exactly these lists.
        $apply = fn (Role $role, array $ids) => $force
            ? $role->permissions()->sync($ids)
            : $role->permissions()->syncWithoutDetaching($ids);

        $apply($rolesByName['admin'], [
            // Users
            $permissions['admin.users.manage']->id,
            $permissions['admin.users.view']->id,
            $permissions['admin.users.profile.view']->id,

            // RBAC
            $permissions['admin.roles.manage']->id,
            $permissions['admin.permissions.manage']->id,
            $permissions['admin.roles.assign']->id,
            $permissions['admin.roles.permissions.view']->id,

            // Ticketing/admin pages
            $permissions['admin.dashboard.view']->id,
            $permissions['admin.tickets.view_all']->id,
            $permissions['admin.approvals.view_all']->id,

            $permissions['admin.departments.view']->id,
            $permissions['admin.audit-log.view']->id,
            $permissions['admin.reports.view']->id,
            $permissions['admin.settings.view']->id,
            $permissions['admin.events.manage']->id,
            $permissions['tickets.escalate']->id,
            $permissions['tickets.close']->id,
            $permissions['tickets.create']->id,
        ]);

        $apply($rolesByName['staff'], [
            $permissions['admin.dashboard.view_scoped']->id,
            $permissions['admin.approvals.view_scoped']->id,
            $permissions['tickets.view_scoped']->id,
            $permissions['tickets.view_any']->id,
            $permissions['tickets.assign']->id,
            $permissions['tickets.approve']->id,
            $permissions['tickets.create']->id,
        ]);

        $apply($rolesByName['student'], [
            $permissions['tickets.view_scoped']->id,
            $permissions['tickets.view_any']->id,
        ]);

        $this->info('RBAC permissions synced successfully.');
        return self::SUCCESS;
    }
}
