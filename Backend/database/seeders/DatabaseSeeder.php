<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\TicketCategory;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Demo user (optional)
        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        // Seed Departments (if empty)
        $departmentNames = [
            'Academic Affairs',
            'Finance',
            'Registration',
            'IT Support',
            'Training',
            'Administration',
            'Library',
            'Student Services',
        ];

        foreach ($departmentNames as $name) {
            Department::query()->firstOrCreate(['name' => $name]);
        }

        // Seed Ticket Categories (if empty)
        $categoryNames = [
            'academic',
            'financial',
            'registration',
            'training',
            'it_support',
            'administrative',
            'appeal',
            'document_request',
        ];

        foreach ($categoryNames as $name) {
            TicketCategory::query()->firstOrCreate(['name' => $name]);
        }

        // ---- RBAC seed (roles + permissions) ----
        // Per legacy EnsureRole mapping:
        // - admin: admin.users.manage, admin.tickets.view_all
        // - staff: tickets.view_any, tickets.assign, tickets.approve
        // - default/student: tickets.view_any
        $permissionNames = [
            'admin.users.manage',
            'admin.tickets.view_all',
            'tickets.view_any',
            'tickets.view_all',
            'tickets.assign',
            'tickets.approve',
            'tickets.escalate',
            'reports.view_all',
        ];

        $permissions = [];
        foreach ($permissionNames as $name) {
            $permissions[$name] = \App\Models\Permission::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]);
        }

        $rolesByName = [
            'admin' => \App\Models\Role::query()->firstOrCreate(['name' => 'admin', 'guard_name' => 'web']),
            'staff' => \App\Models\Role::query()->firstOrCreate(['name' => 'staff', 'guard_name' => 'web']),
            'student' => \App\Models\Role::query()->firstOrCreate(['name' => 'student', 'guard_name' => 'web']),
            'department_manager' => \App\Models\Role::query()->firstOrCreate(['name' => 'department_manager', 'guard_name' => 'web']),
            'head_supervisor' => \App\Models\Role::query()->firstOrCreate(['name' => 'head_supervisor', 'guard_name' => 'web']),
        ];

        // Assign permissions to roles
        $rolesByName['admin']->permissions()->sync([
            $permissions['admin.users.manage']->id,
            $permissions['admin.tickets.view_all']->id,
            $permissions['tickets.view_all']->id,
            $permissions['tickets.escalate']->id,
            $permissions['reports.view_all']->id,
        ]);

        $rolesByName['staff']->permissions()->sync([
            $permissions['tickets.view_any']->id,
            $permissions['tickets.assign']->id,
            $permissions['tickets.approve']->id,
        ]);

        $rolesByName['student']->permissions()->sync([
            $permissions['tickets.view_any']->id,
        ]);

        $rolesByName['department_manager']->permissions()->sync([
            $permissions['tickets.view_any']->id,
            $permissions['tickets.assign']->id,
            $permissions['tickets.approve']->id,
            $permissions['tickets.escalate']->id,
        ]);

        $rolesByName['head_supervisor']->permissions()->sync([
            $permissions['tickets.view_all']->id,
            $permissions['reports.view_all']->id,
            $permissions['tickets.escalate']->id,
        ]);

        // Map existing legacy users.role into role_user pivot so RBAC immediately works
        $users = \App\Models\User::query()->select(['id', 'role'])->get();
        foreach ($users as $u) {
            $legacyRole = (string) ($u->role ?? 'student');
            $targetRole = $rolesByName[$legacyRole] ?? $rolesByName['student'];
            $u->roles()->sync([$targetRole->id]);
        }

        // ---- multi-step departmental approval chains ----
        // Seeds the real administrative services and their data-driven approval
        // templates (enrollment_certificate first; clearance/deferral/transcript
        // are commented out until the simple case is confirmed working end-to-end).
        $this->call(ApprovalChainSeeder::class);

        // Arabic display names for the categories/departments seeded above.
        $this->call(ArabicNamesSeeder::class);

        // ---- existing seeds ----
        // Seed courses (used by registration modal)
        $this->call(CourseSeeder::class);

        // Seed enrollments + demo registration request/ticket
        // Disabled: since migration 2026_07_28_131000 the enrollments and
        // registration_requests course_id foreign keys point at course_catalog,
        // but these two seeders still insert ids from the old `courses` table,
        // so `db:seed` fails with "FOREIGN KEY constraint failed".
        // Re-enable once they are rewritten to use CourseCatalog.
        // $this->call(EnrollmentSeeder::class);
        // $this->call(RegistrationRequestSeeder::class);
    }
}
