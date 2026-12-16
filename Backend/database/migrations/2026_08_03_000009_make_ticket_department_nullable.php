<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE tickets DROP FOREIGN KEY tickets_department_id_foreign');
            DB::statement('ALTER TABLE tickets MODIFY department_id BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_department_id_foreign FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE');
            return;
        }

        // Other drivers (e.g. SQLite used by the test suite): native column change.
        Schema::table('tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE tickets DROP FOREIGN KEY tickets_department_id_foreign');
            DB::statement('ALTER TABLE tickets MODIFY department_id BIGINT UNSIGNED NOT NULL');
            DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_department_id_foreign FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE');
            return;
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable(false)->change();
        });
    }
};
