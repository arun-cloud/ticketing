<?php

namespace App\Modules\Ticketing\Services;

use App\Models\TicketPeriodDetail;
use App\Models\User;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates one ticket: the shared path for student requests, staff-opened forms and bulk uploads,
 * so they all get the same approval chain, payment record, audit entry and release rules.
 */
class TicketCreationService
{
    /**
     * @param array{description:string, category:string, title?:?string, priority?:?string, status?:?string,
     *              due_date?:?string, period_start_date?:?string, period_end_date?:?string} $fields
     */
    public function create(User $actor, ?TicketCategory $category, User $student, array $fields, ?string $batchId = null): Ticket
    {
        // Feature-coupled license check: creating tickets requires an active
        // license, so stripping the HTTP middleware alone does not restore the
        // app. No-op unless enforcement is on. Disable, never destroy.
        app(\App\Modules\Licensing\LicenseService::class)->assertActive();

        $title = trim((string) ($fields['title'] ?? ''));
        $isStaffForm = app(TicketInitiationService::class)->isStaffForm($category);
        // Staff forms stay internal until released to the student (acknowledgement step / approval).
        $visibleNow = $actor->isStudent() || !$isStaffForm;

        $ticket = DB::transaction(function () use ($actor, $category, $student, $fields, $title, $visibleNow, $batchId) {
            $ticket = Ticket::query()->create([
                'ticket_number' => 'TCK-' . strtoupper(Str::random(10)),
                // No title typed: store the service name; it is displayed in the viewer's language.
                'title' => $title !== '' ? $title : $this->defaultTitle($category, (string) $fields['category']),
                'title_is_auto' => $title === '',
                'description' => (string) $fields['description'],
                'category' => (string) $fields['category'],
                'status' => (string) ($fields['status'] ?? 'open'),
                // Students don't set a priority — their tickets start as "medium" (staff triage).
                'priority' => $actor->isStudent() ? 'medium' : (string) $fields['priority'],
                'department_id' => null,
                'created_by' => (int) $actor->id,
                'student_user_id' => (int) $student->id,
                'origin' => $actor->isStudent() ? Ticket::ORIGIN_STUDENT : Ticket::ORIGIN_STAFF,
                'student_visible_at' => $visibleNow ? now() : null,
                'batch_id' => $batchId,
                'assigned_to' => null,
                'due_date' => $fields['due_date'] ?? null,
            ]);

            // Materialize the category's approval chain into real approval steps.
            app(TicketApprovalService::class)->materializeSteps($ticket);

            // Chains with a "requires payment" step get an (unpaid) payment record.
            app(TicketPaymentService::class)->initialize($ticket);

            if ($category && (bool) $category->has_period_fields) {
                TicketPeriodDetail::query()->create([
                    'ticket_id' => (int) $ticket->id,
                    'period_start_date' => $fields['period_start_date'] ?? null,
                    'period_end_date' => $fields['period_end_date'] ?? null,
                ]);
            }

            return $ticket;
        });

        // A chain that starts with the student's acknowledgement is released to them right away.
        $firstStep = $ticket->approvalSteps()->orderBy('step_order')->first();
        if ($firstStep && $firstStep->isStudentAcknowledgement()) {
            app(StudentReleaseService::class)->release($ticket, $actor, 'acknowledgement_required');
        }

        app(AuditLogService::class)->record(
            $actor,
            'TICKET_CREATED',
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            'Ticket created.',
            array_filter([
                'category' => (string) $ticket->category,
                'priority' => (string) $ticket->priority,
                'status' => (string) $ticket->status,
                'origin' => (string) $ticket->origin,
                'student_user_id' => (string) $ticket->student_user_id,
                'batch_id' => $batchId,
            ], fn ($v) => $v !== null)
        );

        return $ticket;
    }

    /** "Enrollment Certificate" — shown in the viewer's language by TicketResource. */
    private function defaultTitle(?TicketCategory $category, string $fallbackKey): string
    {
        return Str::headline($category?->name ?: ($fallbackKey !== '' ? $fallbackKey : 'Request'));
    }
}
