<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_category_approval_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('ticket_categories')->cascadeOnDelete();
            $table->unsignedTinyInteger('step_order');
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->string('label')->nullable();
            $table->boolean('is_final')->default(false);
            $table->timestamps();
            $table->unique(['category_id', 'step_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_category_approval_templates');
    }
};
