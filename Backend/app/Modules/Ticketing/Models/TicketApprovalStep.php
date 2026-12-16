<?php

namespace App\Modules\Ticketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketApprovalStep extends Model
{
    protected $fillable = [
        'ticket_id',
        'step_order',
        'department_id',
        'approver_user_id',
        'gender',
        'gender_mode',
        'requires_payment',
        'step_type',
        'actioned_by',
        'status',
        'comment',
        'actioned_at',
    ];

    protected $casts = [
        'actioned_at' => 'datetime',
        'requires_payment' => 'boolean',
    ];

    public const TYPE_APPROVAL = 'approval';
    public const TYPE_STUDENT_ACKNOWLEDGEMENT = 'student_acknowledgement';

    public function isStudentAcknowledgement(): bool
    {
        return $this->step_type === self::TYPE_STUDENT_ACKNOWLEDGEMENT;
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'approver_user_id');
    }

    public function actionedBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'actioned_by');
    }
}
