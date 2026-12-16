<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deferral_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->text('reason');
            $table->enum('duration', ['semester', 'academic_year']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deferral_requests');
    }
};
