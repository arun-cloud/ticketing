<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_catalog', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('title');
            $table->string('credit_hours')->nullable();
            $table->string('program_name');
            $table->string('wp_program_slug');
            $table->unsignedBigInteger('wp_post_id')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedSmallInteger('semester')->nullable();
            $table->timestamps();

            $table->unique(['wp_program_slug', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_catalog');
    }
};
