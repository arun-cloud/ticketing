<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_categories', function (Blueprint $table) {
            if (!Schema::hasColumn('ticket_categories', 'name_ar')) {
                $table->string('name_ar')->nullable()->after('name');
            }

            if (!Schema::hasColumn('ticket_categories', 'student_instruction_ar')) {
                $table->text('student_instruction_ar')->nullable()->after('student_instruction');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ticket_categories', function (Blueprint $table) {
            if (Schema::hasColumn('ticket_categories', 'student_instruction_ar')) {
                $table->dropColumn('student_instruction_ar');
            }

            if (Schema::hasColumn('ticket_categories', 'name_ar')) {
                $table->dropColumn('name_ar');
            }
        });
    }
};
