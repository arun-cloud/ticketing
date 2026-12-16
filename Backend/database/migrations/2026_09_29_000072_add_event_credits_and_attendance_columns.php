<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            if (!Schema::hasColumn('events', 'credit_hours')) {
                $table->decimal('credit_hours', 5, 2)->unsigned()->nullable()->after('capacity');
            }
        });

        Schema::table('event_registrations', function (Blueprint $table) {
            if (!Schema::hasColumn('event_registrations', 'attendance_confirmed_at')) {
                $table->timestamp('attendance_confirmed_at')->nullable()->after('joined_at');
            }
            if (!Schema::hasColumn('event_registrations', 'attendance_confirmed_by')) {
                $table->foreignId('attendance_confirmed_by')->nullable()->after('attendance_confirmed_at')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('event_registrations', 'credits_granted_at')) {
                $table->timestamp('credits_granted_at')->nullable()->after('attendance_confirmed_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            if (Schema::hasColumn('event_registrations', 'credits_granted_at')) {
                $table->dropColumn('credits_granted_at');
            }
            if (Schema::hasColumn('event_registrations', 'attendance_confirmed_by')) {
                $table->dropConstrainedForeignId('attendance_confirmed_by');
            }
            if (Schema::hasColumn('event_registrations', 'attendance_confirmed_at')) {
                $table->dropColumn('attendance_confirmed_at');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasColumn('events', 'credit_hours')) {
                $table->dropColumn('credit_hours');
            }
        });
    }
};
