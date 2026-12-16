<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deferral_requests', function (Blueprint $table) {
            $table->string('request_type')->nullable()->after('ticket_id');
            $table->date('period_start_date')->nullable()->after('duration');
            $table->date('period_end_date')->nullable()->after('period_start_date');
        });

        DB::table('deferral_requests')
            ->whereNull('request_type')
            ->update(['request_type' => 'study_deferral']);

        Schema::table('deferral_requests', function (Blueprint $table) {
            $table->index('request_type');
        });
    }

    public function down(): void
    {
        Schema::table('deferral_requests', function (Blueprint $table) {
            $table->dropIndex('deferral_requests_request_type_index');
            $table->dropColumn(['request_type', 'period_start_date', 'period_end_date']);
        });
    }
};
