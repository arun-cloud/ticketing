<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_categories', function (Blueprint $table) {
            $table->string('code')->nullable()->after('name');
        });

        $categories = DB::table('ticket_categories')->select(['id', 'name'])->orderBy('id')->get();
        $used = [];

        foreach ($categories as $category) {
            $base = Str::of((string) $category->name)
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '_')
                ->trim('_')
                ->value();

            if ($base === '') {
                $base = 'category';
            }

            $candidate = $base;
            $suffix = 2;
            while (in_array($candidate, $used, true) || DB::table('ticket_categories')->where('code', $candidate)->exists()) {
                $candidate = $base . '_' . $suffix;
                $suffix++;
            }

            DB::table('ticket_categories')->where('id', $category->id)->update(['code' => $candidate]);
            $used[] = $candidate;
        }

        Schema::table('ticket_categories', function (Blueprint $table) {
            $table->unique('code');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_categories', function (Blueprint $table) {
            $table->dropUnique('ticket_categories_code_unique');
            $table->dropColumn('code');
        });
    }
};
