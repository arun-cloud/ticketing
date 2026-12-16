<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            if (!Schema::hasColumn('departments', 'name_ar')) {
                $table->string('name_ar')->nullable()->after('name');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            if (!Schema::hasColumn('events', 'title_ar')) {
                $table->string('title_ar')->nullable()->after('title');
            }
            if (!Schema::hasColumn('events', 'summary_ar')) {
                $table->text('summary_ar')->nullable()->after('summary');
            }
            if (!Schema::hasColumn('events', 'details_ar')) {
                $table->longText('details_ar')->nullable()->after('details');
            }
        });

        Schema::table('course_catalog', function (Blueprint $table) {
            if (!Schema::hasColumn('course_catalog', 'title_ar')) {
                $table->string('title_ar')->nullable()->after('title');
            }
            if (!Schema::hasColumn('course_catalog', 'program_name_ar')) {
                $table->string('program_name_ar')->nullable()->after('program_name');
            }
        });

        Schema::table('ticket_category_approval_templates', function (Blueprint $table) {
            if (!Schema::hasColumn('ticket_category_approval_templates', 'label_ar')) {
                $table->string('label_ar')->nullable()->after('label');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ticket_category_approval_templates', function (Blueprint $table) {
            if (Schema::hasColumn('ticket_category_approval_templates', 'label_ar')) {
                $table->dropColumn('label_ar');
            }
        });

        Schema::table('course_catalog', function (Blueprint $table) {
            if (Schema::hasColumn('course_catalog', 'program_name_ar')) {
                $table->dropColumn('program_name_ar');
            }
            if (Schema::hasColumn('course_catalog', 'title_ar')) {
                $table->dropColumn('title_ar');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasColumn('events', 'details_ar')) {
                $table->dropColumn('details_ar');
            }
            if (Schema::hasColumn('events', 'summary_ar')) {
                $table->dropColumn('summary_ar');
            }
            if (Schema::hasColumn('events', 'title_ar')) {
                $table->dropColumn('title_ar');
            }
        });

        Schema::table('departments', function (Blueprint $table) {
            if (Schema::hasColumn('departments', 'name_ar')) {
                $table->dropColumn('name_ar');
            }
        });
    }
};
