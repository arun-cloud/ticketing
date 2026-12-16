<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transcript fee: who confirmed the payment and when (shown to staff, kept for audit).
 * Attachments: who uploaded each file (students can now add a payment receipt after submitting).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_transcript_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('academic_transcript_requests', 'fee_marked_by')) {
                $table->foreignId('fee_marked_by')->nullable()->after('fee_paid')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('academic_transcript_requests', 'fee_marked_at')) {
                $table->timestamp('fee_marked_at')->nullable()->after('fee_marked_by');
            }
        });

        Schema::table('ticket_attachments', function (Blueprint $table) {
            if (!Schema::hasColumn('ticket_attachments', 'uploaded_by')) {
                $table->foreignId('uploaded_by')->nullable()->after('ticket_id')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('ticket_attachments', function (Blueprint $table) {
            if (Schema::hasColumn('ticket_attachments', 'uploaded_by')) {
                $table->dropConstrainedForeignId('uploaded_by');
            }
        });

        Schema::table('academic_transcript_requests', function (Blueprint $table) {
            if (Schema::hasColumn('academic_transcript_requests', 'fee_marked_by')) {
                $table->dropConstrainedForeignId('fee_marked_by');
            }
            if (Schema::hasColumn('academic_transcript_requests', 'fee_marked_at')) {
                $table->dropColumn('fee_marked_at');
            }
        });
    }
};
