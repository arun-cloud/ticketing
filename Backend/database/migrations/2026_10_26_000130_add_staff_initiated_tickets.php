<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff-initiated tickets (e.g. academic warnings, dismissal decisions, enrollment withdrawal):
 *  - tickets.student_user_id: the student the ticket is ABOUT (separate from created_by, who opened it).
 *    Existing tickets: the student who created them.
 *  - tickets.origin: 'student' | 'staff'.
 *  - tickets.student_visible_at: when the student may see the ticket. Staff-initiated tickets stay
 *    internal until they reach the student's acknowledgement step or are fully approved.
 *  - tickets.student_acknowledged_at: when the student confirmed reading it.
 *  - ticket_categories.initiator ('student' | 'staff') + initiator_department_id: who may open the form.
 *  - step_type on chain templates and ticket steps: 'approval' (department step) or
 *    'student_acknowledgement' (the student confirms electronically; no department).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            if (!Schema::hasColumn('tickets', 'student_user_id')) {
                $table->foreignId('student_user_id')->nullable()->after('created_by')->constrained('users')->cascadeOnDelete();
            }
            if (!Schema::hasColumn('tickets', 'origin')) {
                $table->string('origin', 20)->default('student')->after('student_user_id');
            }
            if (!Schema::hasColumn('tickets', 'student_visible_at')) {
                $table->timestamp('student_visible_at')->nullable()->after('origin');
            }
            if (!Schema::hasColumn('tickets', 'student_acknowledged_at')) {
                $table->timestamp('student_acknowledged_at')->nullable()->after('student_visible_at');
            }
        });

        // Existing tickets were all opened by the student they concern.
        DB::table('tickets')->whereNull('student_user_id')->update([
            'student_user_id' => DB::raw('created_by'),
            'student_visible_at' => DB::raw('created_at'),
        ]);

        Schema::table('ticket_categories', function (Blueprint $table) {
            if (!Schema::hasColumn('ticket_categories', 'initiator')) {
                $table->string('initiator', 20)->default('student');
            }
            if (!Schema::hasColumn('ticket_categories', 'initiator_department_id')) {
                $table->foreignId('initiator_department_id')->nullable()->constrained('departments')->nullOnDelete();
            }
        });

        foreach (['ticket_category_approval_templates', 'ticket_approval_steps'] as $table) {
            if (!Schema::hasColumn($table, 'step_type')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('step_type', 40)->default('approval');
                });
            }
        }

        // Acknowledgement steps have no department.
        Schema::table('ticket_category_approval_templates', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable()->change();
        });

        $this->grantCreatePermission();
    }

    /**
     * New permission "tickets.create" (open staff-initiated forms). Granted to admin, staff and
     * department_manager; each form additionally limits which department may open it.
     */
    private function grantCreatePermission(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('roles')) {
            return;
        }

        $now = now();
        $permissionId = DB::table('permissions')->where('name', 'tickets.create')->where('guard_name', 'web')->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => 'tickets.create', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
            ]);

        foreach (DB::table('roles')->whereIn('name', ['admin', 'staff', 'department_manager'])->where('guard_name', 'web')->pluck('id') as $roleId) {
            $exists = DB::table('permission_role')->where('permission_id', $permissionId)->where('role_id', $roleId)->exists();
            if (!$exists) {
                DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'tickets.create')->value('id');
        if ($permissionId) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        foreach (['ticket_category_approval_templates', 'ticket_approval_steps'] as $table) {
            if (Schema::hasColumn($table, 'step_type')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('step_type'));
            }
        }

        Schema::table('ticket_categories', function (Blueprint $table) {
            if (Schema::hasColumn('ticket_categories', 'initiator_department_id')) {
                $table->dropConstrainedForeignId('initiator_department_id');
            }
            if (Schema::hasColumn('ticket_categories', 'initiator')) {
                $table->dropColumn('initiator');
            }
        });

        Schema::table('tickets', function (Blueprint $table) {
            foreach (['student_acknowledged_at', 'student_visible_at', 'origin'] as $column) {
                if (Schema::hasColumn('tickets', $column)) {
                    $table->dropColumn($column);
                }
            }
            if (Schema::hasColumn('tickets', 'student_user_id')) {
                $table->dropConstrainedForeignId('student_user_id');
            }
        });
    }
};
