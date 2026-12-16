<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('deferral_requests');
    }

    public function down(): void
    {
        Schema::create('deferral_requests', function ($table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->text('reason');
            $table->enum('duration', ['semester', 'academic_year']);
            $table->timestamps();
        });
    }
};
