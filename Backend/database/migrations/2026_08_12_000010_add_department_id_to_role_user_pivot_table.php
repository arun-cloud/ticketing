<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table('role_user', function (Blueprint $table) {
                $table->unsignedBigInteger('department_id')->nullable();
            });
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropUnique('role_user_role_id_user_id_unique');
                $table->unique(['role_id', 'user_id', 'department_id']);
            });

            return;
        }

        if (!Schema::hasColumn('role_user', 'department_id')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->foreignId('department_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('departments')
                    ->cascadeOnDelete();
            });
        }

        if ($this->hasForeignKey('role_user', 'role_user_role_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropForeign('role_user_role_id_foreign');
            });
        }

        if ($this->hasForeignKey('role_user', 'role_user_user_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropForeign('role_user_user_id_foreign');
            });
        }

        if ($this->hasIndex('role_user', 'role_user_role_id_user_id_unique')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropUnique('role_user_role_id_user_id_unique');
            });
        }

        if (!$this->hasIndex('role_user', 'role_user_role_id_index')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->index('role_id');
            });
        }

        if (!$this->hasIndex('role_user', 'role_user_user_id_index')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->index('user_id');
            });
        }

        if (!$this->hasIndex('role_user', 'role_user_role_id_user_id_department_id_unique')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->unique(['role_id', 'user_id', 'department_id']);
            });
        }

        // Legacy environments may contain orphan pivot records created before
        // FK enforcement. Remove or normalize them before re-adding constraints.
        DB::table('role_user')
            ->whereNotIn('user_id', DB::table('users')->select('id'))
            ->delete();

        DB::table('role_user')
            ->whereNotIn('role_id', DB::table('roles')->select('id'))
            ->delete();

        if (Schema::hasColumn('role_user', 'department_id')) {
            DB::table('role_user')
                ->whereNotNull('department_id')
                ->whereNotIn('department_id', DB::table('departments')->select('id'))
                ->update(['department_id' => null]);
        }

        if (!$this->hasForeignKey('role_user', 'role_user_role_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            });
        }

        if (!$this->hasForeignKey('role_user', 'role_user_user_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropUnique('role_user_role_id_user_id_department_id_unique');
                $table->unique(['role_id', 'user_id']);
                $table->dropColumn('department_id');
            });

            return;
        }

        if ($this->hasForeignKey('role_user', 'role_user_role_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropForeign('role_user_role_id_foreign');
            });
        }

        if ($this->hasForeignKey('role_user', 'role_user_user_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropForeign('role_user_user_id_foreign');
            });
        }

        if ($this->hasIndex('role_user', 'role_user_role_id_user_id_department_id_unique')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropUnique('role_user_role_id_user_id_department_id_unique');
            });
        }

        if ($this->hasIndex('role_user', 'role_user_role_id_index')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropIndex('role_user_role_id_index');
            });
        }

        if ($this->hasIndex('role_user', 'role_user_user_id_index')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropIndex('role_user_user_id_index');
            });
        }

        if (!$this->hasIndex('role_user', 'role_user_role_id_user_id_unique')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->unique(['role_id', 'user_id']);
            });
        }

        if ($this->hasForeignKey('role_user', 'role_user_department_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->dropConstrainedForeignId('department_id');
            });
        }

        if (!$this->hasForeignKey('role_user', 'role_user_role_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            });
        }

        if (!$this->hasForeignKey('role_user', 'role_user_user_id_foreign')) {
            Schema::table('role_user', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    private function hasForeignKey(string $table, string $constraintName): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraintName)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $indexName)
            ->exists();
    }
};
