<?php

namespace App\Modules\Ticketing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Needed for Ticket::$department relationship
use App\Modules\Ticketing\Models\Department;

class Ticket extends Model
{
    protected $fillable = [
        'ticket_number',
        'title',
        'title_is_auto',
        'batch_id',
        'description',
        'category',
        'status',
        'priority',
        'department_id',
        'created_by',
        'student_user_id',
        'origin',
        'student_visible_at',
        'student_acknowledged_at',
        'assigned_to',
        'due_date',
    ];

    protected $casts = [
        'due_date' => 'datetime',
        'title_is_auto' => 'boolean',
        'student_visible_at' => 'datetime',
        'student_acknowledged_at' => 'datetime',
    ];

    public const ORIGIN_STUDENT = 'student';
    public const ORIGIN_STAFF = 'staff';

    /** Who opened the ticket (the student, or a staff member for staff-initiated forms). */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The student the ticket is about (the same as createdBy for student-opened tickets). */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_user_id');
    }

    public function isStaffInitiated(): bool
    {
        return $this->origin === self::ORIGIN_STAFF;
    }

    /** Whether the student may see the ticket yet (staff forms stay internal until released). */
    public function isVisibleToStudent(): bool
    {
        return $this->student_visible_at !== null;
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function getDepartmentAttribute(): ?string
    {
        // Keep frontend contract: expose a department label even in multi-step workflows.
        // IMPORTANT: don't reference $this->department here, otherwise we trigger this accessor again.
        $department = $this->getRelationValue('department');

        if (!$department && $this->department_id) {
            $department = $this->department()->first();
        }

        if (!$department) {
            $currentStep = $this->approvalSteps()
                ->where('status', 'pending')
                ->orderBy('step_order')
                ->with('department')
                ->first();

            $department = $currentStep?->department;
        }

        return $department?->name;
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class, 'ticket_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TicketComment::class, 'ticket_id')->orderBy('created_at');
    }

    public function approvalSteps(): HasMany
    {
        return $this->hasMany(TicketApprovalStep::class, 'ticket_id')->orderBy('step_order');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TicketEvent::class, 'ticket_id')->orderBy('created_at');
    }

    public function registrationRequest()
    {
        return $this->hasOne(\App\Models\RegistrationRequest::class, 'ticket_id');
    }

    /** Payment record — present when the ticket's chain has a "requires payment" step. */
    public function payment()
    {
        return $this->hasOne(TicketPayment::class, 'ticket_id');
    }

    public function periodDetail()
    {
        return $this->hasOne(\App\Models\TicketPeriodDetail::class, 'ticket_id');
    }
}
