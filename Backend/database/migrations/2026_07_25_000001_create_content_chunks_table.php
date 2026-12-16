<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_chunks', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 50); // e.g. 'wp_program', 'wp_page', 'wp_announcement', 'policy_doc'
            $table->string('source_id', 100)->nullable(); // WP post ID or document identifier
            $table->string('title', 500)->nullable();
            $table->longText('chunk_text');
            $table->json('embedding')->nullable(); // serialized float array [0.0123, -0.0456, ...]
            $table->string('content_hash', 64); // sha256 of chunk_text, used to skip re-embedding
            $table->json('metadata')->nullable(); // url, program name, doc filename, page number, etc.
            $table->timestamps();

            // Index for source lookups and dedup
            $table->index(['source_type', 'source_id']);
            $table->index('content_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_chunks');
    }
};
