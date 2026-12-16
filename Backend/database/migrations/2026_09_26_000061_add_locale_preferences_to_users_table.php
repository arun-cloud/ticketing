<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('preferred_locale', 5)
                ->default('en')
                ->after('student_id');
        });

        // Ensure existing records get a deterministic default.
        DB::table('users')
            ->whereNull('preferred_locale')
            ->update(['preferred_locale' => 'en']);

        Schema::table('users', function (Blueprint $table) {
            $table->index('preferred_locale');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['preferred_locale']);
            $table->dropColumn('preferred_locale');
        });
    }
};
