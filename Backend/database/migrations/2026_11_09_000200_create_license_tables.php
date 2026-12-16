<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * License state lives in several places on purpose. `license_state` is the
 * database copy of the license key, the lock status and the clock
 * high-water-mark; file and cache copies mirror it. Removing one copy does
 * not disable the app — it is healed from the others. `license_events` is a
 * hash-chained audit trail: each row links to the previous one, so edits to
 * the evidence break the chain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('license_state', function (Blueprint $table) {
            $table->string('key')->primary();        // license.key | license.lock | license.clock
            $table->longText('value')->nullable();
            $table->timestamps();
        });

        Schema::create('license_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 64);               // installed | invalid | healed | rollback | locked | unlocked | manifest_fail
            $table->longText('detail')->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64);
            // DATETIME (not TIMESTAMP): stored and read back verbatim, with no
            // time-zone conversion, so the hash chain recomputes exactly.
            $table->dateTime('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_events');
        Schema::dropIfExists('license_state');
    }
};
