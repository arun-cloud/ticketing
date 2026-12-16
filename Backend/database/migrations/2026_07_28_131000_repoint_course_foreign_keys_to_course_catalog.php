<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_requests', function (Blueprint $table) {
            $table->dropForeign(['course_id']);
            $table->dropForeign(['swap_with_course_id']);

            $table->foreign('course_id')
                ->references('id')
                ->on('course_catalog')
                ->restrictOnDelete();

            $table->foreign('swap_with_course_id')
                ->references('id')
                ->on('course_catalog')
                ->restrictOnDelete();
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropForeign(['course_id']);

            $table->foreign('course_id')
                ->references('id')
                ->on('course_catalog')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('registration_requests', function (Blueprint $table) {
            $table->dropForeign(['course_id']);
            $table->dropForeign(['swap_with_course_id']);

            $table->foreign('course_id')
                ->references('id')
                ->on('courses')
                ->restrictOnDelete();

            $table->foreign('swap_with_course_id')
                ->references('id')
                ->on('courses')
                ->restrictOnDelete();
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropForeign(['course_id']);

            $table->foreign('course_id')
                ->references('id')
                ->on('courses')
                ->cascadeOnDelete();
        });
    }
};
