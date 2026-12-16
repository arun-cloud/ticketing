<?php

namespace App\Modules\Ticketing\Services;

use App\Models\User;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;

/**
 * THE single ticket-visibility rule for staff. Used by the ticket list, the ticket pages
 * (admin and general endpoints), comments, attachments and reports, so they can't drift apart.
 *
 * - Org-wide authorities (built-in admin, or "view all tickets") see every ticket.
 * - Other staff need a ticket-viewing permission and see:
 *     1) tickets whose CURRENT step belongs to their department (or their role's scoped
 *        departments), that they're eligible for (specific approver, assignment, gender rule);
 *     2) tickets where they actioned a step of their department (history);
 *     3) tickets assigned to them;
 *     4) tickets they opened themselves (staff-initiated forms).
 * - Students never use this (they see only their own tickets).
 */
class TicketVisibilityService
{
    private const CURRENT_STEP_SQL = 'ticket_approval_steps.step_order = (
        select min(t2.step_order)
        from ticket_approval_steps t2
        where t2.ticket_id = ticket_approval_steps.ticket_id
          and t2.status = ?
    )';

    public function hasAnyViewPermission(User $user): bool
    {
        return $user->hasFullTicketAccess()
            || $user->hasPermission('tickets.view_scoped')
            || $user->hasPermission('tickets.view_selected_departments')
            || $user->hasPermission('tickets.view_any');
    }

    /**
     * Restrict $query (on tickets) to what $user may see. With $actionableOnly, only tickets
     * currently waiting on the user (the approval queue). Returns false when the user can see
     * no tickets at all — callers should then return an empty result.
     */
    public function constrain(Builder $query, User $user, bool $actionableOnly = false): bool
    {
        if ($user->isStudent() || !$this->hasAnyViewPermission($user)) {
            return false;
        }

        if ($user->hasFullTicketAccess()) {
            if ($actionableOnly) {
                $query->whereHas('approvalSteps', fn ($s) => $s->where('status', 'pending')->whereRaw(self::CURRENT_STEP_SQL, ['pending']));
            }

            return true;
        }

        $useSelected = $user->hasPermission('tickets.view_selected_departments');
        $selectedIds = $useSelected ? $this->selectedDepartmentIds($user) : [];
        $departmentName = $user->department;
        $hasDepartmentScope = $useSelected ? $selectedIds !== [] : (bool) $departmentName;

        $scopeDepartment = function ($s) use ($useSelected, $selectedIds, $departmentName) {
            if ($useSelected) {
                $s->whereIn('department_id', $selectedIds);
            } else {
                $s->whereHas('department', fn ($d) => $d->where('name', $departmentName));
            }
        };

        $actionable = function ($s) use ($user, $scopeDepartment) {
            $scopeDepartment($s);
            $s->where('status', 'pending')
                ->whereRaw(self::CURRENT_STEP_SQL, ['pending'])
                ->where(fn ($e) => $e->whereNull('approver_user_id')->orWhere('approver_user_id', (int) $user->id))
                ->whereHas('ticket', fn ($t) => $t->where(
                    fn ($a) => $a->whereNull('assigned_to')->orWhere('assigned_to', (int) $user->id)
                ));

            $this->applyStepGenderVisibilityScope($s, $user);
        };

        if ($actionableOnly) {
            if (!$hasDepartmentScope) {
                return false;
            }
            $query->whereHas('approvalSteps', $actionable);

            return true;
        }

        $query->where(function ($visible) use ($user, $hasDepartmentScope, $scopeDepartment, $actionable) {
            if ($hasDepartmentScope) {
                $visible->whereHas('approvalSteps', $actionable)
                    ->orWhereHas('approvalSteps', function ($s) use ($user, $scopeDepartment) {
                        $scopeDepartment($s);
                        $s->where('actioned_by', (int) $user->id);
                    })
                    ->orWhere('assigned_to', (int) $user->id)
                    ->orWhere('created_by', (int) $user->id);
            } else {
                $visible->where('assigned_to', (int) $user->id)->orWhere('created_by', (int) $user->id);
            }
        });

        return true;
    }

    public function canView(User $user, Ticket $ticket): bool
    {
        if ($user->isStudent()) {
            return (int) $ticket->student_user_id === (int) $user->id && $ticket->student_visible_at !== null;
        }

        if ($user->hasFullTicketAccess()) {
            return true;
        }

        $query = Ticket::query()->whereKey($ticket->id);

        return $this->constrain($query, $user) && $query->exists();
    }

    /** Departments a role grants via "tickets.view_selected_departments" scopes. */
    public function selectedDepartmentIds(User $user): array
    {
        return $user->roles()
            ->whereHas('permissions', fn ($q) => $q->where('name', 'tickets.view_selected_departments'))
            ->join('role_department_scopes', 'role_department_scopes.role_id', '=', 'roles.id')
            ->pluck('role_department_scopes.department_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeGender(?string $value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        if (in_array($normalized, ['female', 'f'], true)) {
            return 'female';
        }
        if (in_array($normalized, ['male', 'm'], true)) {
            return 'male';
        }

        return null;
    }

    private function applyStepGenderVisibilityScope($query, $user): void
    {
        $userGender = $this->normalizeGender($user->gender ?? null);

        $modeExpr = "CASE
            WHEN ticket_approval_steps.gender_mode IS NOT NULL AND TRIM(ticket_approval_steps.gender_mode) <> '' THEN LOWER(ticket_approval_steps.gender_mode)
            WHEN LOWER(COALESCE(ticket_approval_steps.gender, '')) IN ('female', 'male') THEN 'same_as_ticket'
            ELSE 'any'
        END";

        $normalizedStudentGenderExpr = "CASE
            WHEN LOWER(TRIM(COALESCE(sp.gender, ''))) IN ('female', 'f') THEN 'female'
            WHEN LOWER(TRIM(COALESCE(sp.gender, ''))) IN ('male', 'm') THEN 'male'
            ELSE ''
        END";

        $query->where(function ($gender) use ($modeExpr, $normalizedStudentGenderExpr, $userGender) {
            $gender->whereRaw("({$modeExpr}) = 'any'");

            if ($userGender !== null) {
                $gender->orWhere(function ($sameAsTicket) use ($modeExpr, $normalizedStudentGenderExpr, $userGender) {
                    $sameAsTicket->whereRaw("({$modeExpr}) = 'same_as_ticket'")
                        ->whereRaw(
                            "EXISTS (
                                SELECT 1
                                FROM tickets t
                                INNER JOIN users u ON u.id = t.student_user_id
                                INNER JOIN student_profiles sp ON sp.user_id = u.id
                                WHERE t.id = ticket_approval_steps.ticket_id
                                  AND {$normalizedStudentGenderExpr} = ?
                            )",
                            [$userGender]
                        );
                });

                if ($userGender === 'female') {
                    $gender->orWhere(function ($femaleElseAnyForFemaleStaff) use ($modeExpr, $normalizedStudentGenderExpr) {
                        $femaleElseAnyForFemaleStaff->whereRaw("({$modeExpr}) = 'female_to_female_else_any'")
                            ->whereRaw(
                                "EXISTS (
                                    SELECT 1
                                    FROM tickets t
                                    INNER JOIN users u ON u.id = t.student_user_id
                                    INNER JOIN student_profiles sp ON sp.user_id = u.id
                                    WHERE t.id = ticket_approval_steps.ticket_id
                                      AND {$normalizedStudentGenderExpr} = 'female'
                                )"
                            );
                    });

                    $gender->orWhere(function ($maleElseAnyForFemaleStaff) use ($modeExpr, $normalizedStudentGenderExpr) {
                        $maleElseAnyForFemaleStaff->whereRaw("({$modeExpr}) = 'male_to_male_else_any'")
                            ->whereRaw(
                                "EXISTS (
                                    SELECT 1
                                    FROM tickets t
                                    INNER JOIN users u ON u.id = t.student_user_id
                                    INNER JOIN student_profiles sp ON sp.user_id = u.id
                                    WHERE t.id = ticket_approval_steps.ticket_id
                                      AND {$normalizedStudentGenderExpr} = 'female'
                                )"
                            );
                    });
                }

                if ($userGender === 'male') {
                    $gender->orWhere(function ($femaleElseAnyForMaleStaff) use ($modeExpr, $normalizedStudentGenderExpr) {
                        $femaleElseAnyForMaleStaff->whereRaw("({$modeExpr}) = 'female_to_female_else_any'")
                            ->whereRaw(
                                "EXISTS (
                                    SELECT 1
                                    FROM tickets t
                                    INNER JOIN users u ON u.id = t.student_user_id
                                    INNER JOIN student_profiles sp ON sp.user_id = u.id
                                    WHERE t.id = ticket_approval_steps.ticket_id
                                      AND {$normalizedStudentGenderExpr} = 'male'
                                )"
                            );
                    });

                    $gender->orWhere(function ($maleElseAnyForMaleStaff) use ($modeExpr, $normalizedStudentGenderExpr) {
                        $maleElseAnyForMaleStaff->whereRaw("({$modeExpr}) = 'male_to_male_else_any'")
                            ->whereRaw(
                                "EXISTS (
                                    SELECT 1
                                    FROM tickets t
                                    INNER JOIN users u ON u.id = t.student_user_id
                                    INNER JOIN student_profiles sp ON sp.user_id = u.id
                                    WHERE t.id = ticket_approval_steps.ticket_id
                                      AND {$normalizedStudentGenderExpr} = 'female'
                                )"
                            );
                    });
                }
            }
        });
    }

}
