<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('ticket_category_approval_templates', 'gender_mode')) {
            Schema::table('ticket_category_approval_templates', function (Blueprint $table) {
                $table->string('gender_mode', 32)->nullable()->after('gender');
            });
        }

        if (!Schema::hasColumn('ticket_approval_steps', 'gender_mode')) {
            Schema::table('ticket_approval_steps', function (Blueprint $table) {
                $table->string('gender_mode', 32)->nullable()->after('gender');
            });
        }

        // Backward-compatible mapping from old fixed gender values.
        DB::table('ticket_category_approval_templates')
            ->whereNull('gender_mode')
            ->update([
                'gender_mode' => DB::raw("CASE
                    WHEN LOWER(COALESCE(gender, '')) = 'female' THEN 'female_to_female'
                    WHEN LOWER(COALESCE(gender, '')) = 'male' THEN 'male_to_male'
                    ELSE 'any'
                END"),
            ]);

        DB::table('ticket_approval_steps')
            ->whereNull('gender_mode')
            ->update([
                'gender_mode' => DB::raw("CASE
                    WHEN LOWER(COALESCE(gender, '')) = 'female' THEN 'female_to_female'
                    WHEN LOWER(COALESCE(gender, '')) = 'male' THEN 'male_to_male'
                    ELSE 'any'
                END"),
            ]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('ticket_category_approval_templates', 'gender_mode')) {
            Schema::table('ticket_category_approval_templates', function (Blueprint $table) {
                $table->dropColumn('gender_mode');
            });
        }

        if (Schema::hasColumn('ticket_approval_steps', 'gender_mode')) {
            Schema::table('ticket_approval_steps', function (Blueprint $table) {
                $table->dropColumn('gender_mode');
            });
        }
    }
};
