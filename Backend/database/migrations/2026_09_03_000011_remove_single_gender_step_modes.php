<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('ticket_category_approval_templates')
            ->whereIn('gender_mode', ['female_to_female', 'male_to_male'])
            ->update(['gender_mode' => 'same_as_ticket']);

        DB::table('ticket_approval_steps')
            ->whereIn('gender_mode', ['female_to_female', 'male_to_male'])
            ->update(['gender_mode' => 'same_as_ticket']);
    }

    public function down(): void
    {
        // Intentionally no-op: previous specific mode cannot be inferred safely.
    }
};
