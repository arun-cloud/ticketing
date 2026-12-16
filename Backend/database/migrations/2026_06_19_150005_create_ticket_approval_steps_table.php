<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();

            $table->unsignedInteger('step_order');
            $table->foreignId('approver_user_id')->constrained('users')->cascadeOnDelete();

            $table->string('status'); // pending|approved|rejected

            $table->text('comment')->nullable();
            $table->timestamp('actioned_at')->nullable();

            $table->timestamps();

            $table->unique(['ticket_id', 'step_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_approval_steps');
    }
};
