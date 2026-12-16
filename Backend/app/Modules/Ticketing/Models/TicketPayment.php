<?php

namespace App\Modules\Ticketing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment per ticket, created when the ticket's approval chain has a step flagged
 * "requires payment confirmation". That step can't be approved until `paid` is true;
 * the step's department confirms it after checking the receipt the student uploaded.
 */
class TicketPayment extends Model
{
    protected $fillable = [
        'ticket_id',
        'paid',
        'confirmed_by',
        'confirmed_at',
    ];

    protected $casts = [
        'paid' => 'boolean',
        'confirmed_at' => 'datetime',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
