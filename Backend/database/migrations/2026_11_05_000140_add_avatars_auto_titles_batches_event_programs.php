<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 *  - users.avatar_path: the user's own profile photo.
 *  - tickets.title_is_auto: the title was not typed; it is shown as the service name in the viewer's
 *    language (an auto title stored in one language otherwise shows untranslated in the other).
 *  - tickets.batch_id: groups tickets opened together by a bulk upload (e.g. 300 academic warnings).
 *  - events.program: which program an event is for (general = everyone).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'avatar_path')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('avatar_path')->nullable());
        }

        Schema::table('tickets', function (Blueprint $t) {
            if (!Schema::hasColumn('tickets', 'title_is_auto')) {
                $t->boolean('title_is_auto')->default(false);
            }
            if (!Schema::hasColumn('tickets', 'batch_id')) {
                $t->string('batch_id', 36)->nullable()->index();
            }
        });

        if (!Schema::hasColumn('events', 'program')) {
            Schema::table('events', fn (Blueprint $t) => $t->string('program', 30)->default('general'));
        }

        // Existing tickets whose title is just their service name were auto-titled.
        foreach (DB::table('ticket_categories')->get() as $category) {
            $titles = array_filter([
                $category->name,
                $category->name_ar ?? null,
                Str::headline((string) $category->name),
            ]);
            $keys = array_filter([$category->name, $category->code ?? null]);

            DB::table('tickets')
                ->whereIn('category', $keys)
                ->whereIn('title', $titles)
                ->update(['title_is_auto' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'program')) {
            Schema::table('events', fn (Blueprint $t) => $t->dropColumn('program'));
        }

        Schema::table('tickets', function (Blueprint $t) {
            if (Schema::hasColumn('tickets', 'batch_id')) {
                $t->dropIndex(['batch_id']);
                $t->dropColumn('batch_id');
            }
            if (Schema::hasColumn('tickets', 'title_is_auto')) {
                $t->dropColumn('title_is_auto');
            }
        });

        if (Schema::hasColumn('users', 'avatar_path')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('avatar_path'));
        }
    }
};
