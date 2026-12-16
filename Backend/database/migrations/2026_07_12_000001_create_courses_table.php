<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->id();

            $table->string('code')->unique();
            $table->string('title');

            $table->foreignId('instructor_id')->nullable()->constrained('users')->nullOnDelete();

            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();

            $table->unsignedTinyInteger('credits')->default(0);

            // days like: ["Sun","Tue"] stored as json for simplicity
            $table->json('schedule_days')->nullable();

            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();

            $table->unsignedInteger('capacity')->default(0);

            $table->boolean('is_active')->default(true);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courses');
    }
};
