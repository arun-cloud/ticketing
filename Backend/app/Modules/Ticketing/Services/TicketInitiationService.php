<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\TicketCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Who may open which form (ticket category), and for which student.
 *
 * - Categories have an initiator: "student" (the student opens it — the default) or "staff"
 *   (opened by staff about a student, e.g. academic warnings). A staff form may also be limited to
 *   one initiating department (e.g. Academic Affairs).
 * - Students may open only student forms, for themselves.
 * - Staff need the "tickets.create" permission and must name the student. They may open staff forms
 *   (if their department is allowed) and student forms on a student's behalf (e.g. a walk-in request).
 */
class TicketInitiationService
{
    public function findCategory(string $key): ?TicketCategory
    {
        return TicketCategory::query()
            ->when(
                Schema::hasColumn('ticket_categories', 'approval_chain_active'),
                fn ($q) => $q->where('approval_chain_active', true)
            )
            ->where(function ($q) use ($key) {
                if (Schema::hasColumn('ticket_categories', 'code')) {
                    $q->where('code', $key)->orWhere('name', $key);
                } else {
                    $q->where('name', $key);
                }
            })
            ->first();
    }

    public function isStaffForm(?TicketCategory $category): bool
    {
        return $category !== null && $category->initiator === TicketCategory::INITIATOR_STAFF;
    }

    /** Null when $actor may open $category, otherwise the reason. */
    public function denialReason(User $actor, ?TicketCategory $category): ?string
    {
        if ($actor->isStudent()) {
            return $this->isStaffForm($category) ? 'This form can only be opened by the administration.' : null;
        }

        if (!$actor->canPerform('tickets.create')) {
            return 'You are not allowed to open tickets.';
        }

        if ($this->isStaffForm($category) && $category->initiator_department_id
            && !$actor->hasFullTicketAccess() && $actor->role !== 'admin'
            && (int) $actor->department_id !== (int) $category->initiator_department_id) {
            $department = Department::query()->find($category->initiator_department_id);

            return 'This form can only be opened by ' . ($department?->name ?? 'its department') . '.';
        }

        return null;
    }

    /**
     * Forms the user may open from the admin app (staff forms first).
     *
     * @return Collection<int,TicketCategory>
     */
    public function formsFor(User $actor): Collection
    {
        if ($actor->isStudent() || !$actor->canPerform('tickets.create')) {
            return collect();
        }

        return TicketCategory::query()
            ->when(
                Schema::hasColumn('ticket_categories', 'approval_chain_active'),
                fn ($q) => $q->where('approval_chain_active', true)
            )
            ->orderByRaw("CASE WHEN initiator = 'staff' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get()
            ->filter(fn (TicketCategory $category) => $this->denialReason($actor, $category) === null)
            ->values();
    }

    /** The student a staff member is opening the ticket for (active student accounts only). */
    public function resolveStudent(?int $studentUserId): ?User
    {
        if (!$studentUserId) {
            return null;
        }

        $student = User::query()->find($studentUserId);

        return $student && $student->isStudent() && !$student->isSuspended() ? $student : null;
    }
}
