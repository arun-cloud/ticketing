<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payments become a per-step option instead of a hard-coded "academic transcript + Finance" rule:
 *  - an approval step can be flagged "requires payment confirmation" (in the chain template and
 *    on each ticket's materialized steps); that step's department confirms the payment;
 *  - one generic payment record per ticket (ticket_payments) replaces academic_transcript_requests.
 * Existing data is carried over: the transcript chain's Finance step gets the flag and existing
 * fee confirmations are copied, so current tickets behave exactly as before.
 * (academic_transcript_requests is left in place, unused, so no data is lost.)
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ticket_category_approval_templates', 'ticket_approval_steps'] as $table) {
            if (!Schema::hasColumn($table, 'requires_payment')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->boolean('requires_payment')->default(false);
                });
            }
        }

        if (!Schema::hasTable('ticket_payments')) {
            Schema::create('ticket_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ticket_id')->unique()->constrained('tickets')->cascadeOnDelete();
                $table->boolean('paid')->default(false);
                $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();
            });
        }

        $this->carryOverTranscriptFee();

        // The global "Finance department" setting is replaced by the per-step flag.
        if (Schema::hasTable('system_settings')) {
            DB::table('system_settings')->where('section', 'workflow')->delete();
        }
    }

    private function carryOverTranscriptFee(): void
    {
        $financeId = null;
        if (Schema::hasTable('system_settings')) {
            $raw = DB::table('system_settings')->where('section', 'workflow')->value('value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $financeId = $decoded['financeDepartmentId'] ?? null;
        }
        $financeId = $financeId ?: DB::table('departments')->whereRaw('LOWER(name) = ?', ['finance'])->value('id');

        if ($financeId) {
            $categoryIds = DB::table('ticket_categories')
                ->where('name', 'academic_transcript')
                ->when(Schema::hasColumn('ticket_categories', 'code'), fn ($q) => $q->orWhere('code', 'academic_transcript'))
                ->pluck('id');

            foreach ($categoryIds as $categoryId) {
                $first = DB::table('ticket_category_approval_templates')
                    ->where('category_id', $categoryId)->where('department_id', $financeId)
                    ->orderBy('step_order')->value('id');
                if ($first) {
                    DB::table('ticket_category_approval_templates')->where('id', $first)->update(['requires_payment' => true]);
                }
            }

            $ticketIds = DB::table('tickets')->where('category', 'academic_transcript')->pluck('id');
            foreach ($ticketIds as $ticketId) {
                $first = DB::table('ticket_approval_steps')
                    ->where('ticket_id', $ticketId)->where('department_id', $financeId)
                    ->orderBy('step_order')->value('id');
                if ($first) {
                    DB::table('ticket_approval_steps')->where('id', $first)->update(['requires_payment' => true]);
                }
            }
        }

        if (Schema::hasTable('academic_transcript_requests')) {
            $hasAudit = Schema::hasColumn('academic_transcript_requests', 'fee_marked_by');
            foreach (DB::table('academic_transcript_requests')->get() as $row) {
                if (!DB::table('tickets')->where('id', $row->ticket_id)->exists()) {
                    continue;
                }
                DB::table('ticket_payments')->updateOrInsert(
                    ['ticket_id' => $row->ticket_id],
                    [
                        'paid' => (bool) $row->fee_paid,
                        'confirmed_by' => $hasAudit ? $row->fee_marked_by : null,
                        'confirmed_at' => $hasAudit ? $row->fee_marked_at : null,
                        'created_at' => $row->created_at ?? now(),
                        'updated_at' => $row->updated_at ?? now(),
                    ]
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_payments');

        foreach (['ticket_category_approval_templates', 'ticket_approval_steps'] as $table) {
            if (Schema::hasColumn($table, 'requires_payment')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('requires_payment'));
            }
        }
    }
};
