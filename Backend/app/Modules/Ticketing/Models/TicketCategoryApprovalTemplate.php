<?php

namespace App\Modules\Ticketing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketCategoryApprovalTemplate extends Model
{
    protected $fillable = [
        'category_id',
        'step_order',
        'department_id',
        'approver_user_id',
        'gender',
        'gender_mode',
        'label',
        'label_ar',
        'is_final',
        'requires_payment',
        'step_type',
    ];

    protected $casts = [
        'is_final' => 'boolean',
        'requires_payment' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(TicketCategory::class, 'category_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'approver_user_id');
    }
}
