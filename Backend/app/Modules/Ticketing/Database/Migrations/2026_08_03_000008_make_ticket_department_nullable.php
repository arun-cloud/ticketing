<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Keep this migration driver-safe for environments without doctrine/dbal.
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE tickets DROP FOREIGN KEY tickets_department_id_foreign');
            DB::statement('ALTER TABLE tickets MODIFY department_id BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_department_id_foreign FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE');
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE tickets DROP FOREIGN KEY tickets_department_id_foreign');
            DB::statement('ALTER TABLE tickets MODIFY department_id BIGINT UNSIGNED NOT NULL');
            DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_department_id_foreign FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE');
        }
    }
};
