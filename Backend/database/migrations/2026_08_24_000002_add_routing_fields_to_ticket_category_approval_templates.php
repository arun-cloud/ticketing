<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_category_approval_templates', function (Blueprint $table) {
            $table->foreignId('approver_user_id')
                ->nullable()
                ->after('department_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('gender', 10)->nullable()->after('approver_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_category_approval_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approver_user_id');
            $table->dropColumn('gender');
        });
    }
};
