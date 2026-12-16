<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_approval_steps', function (Blueprint $table) {
            $table->foreignId('department_id')
                ->nullable()
                ->after('ticket_id')
                ->constrained('departments')
                ->restrictOnDelete();

            $table->foreignId('actioned_by')
                ->nullable()
                ->after('approver_user_id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_approval_steps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
            $table->dropConstrainedForeignId('actioned_by');
        });
    }
};
