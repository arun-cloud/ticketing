<?php

namespace App\Modules\Ticketing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventRegistration extends Model
{
    protected $fillable = [
        'event_id',
        'user_id',
        'joined_at',
        'attendance_confirmed_at',
        'attendance_confirmed_by',
        'credits_granted_at',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'attendance_confirmed_at' => 'datetime',
        'credits_granted_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function attendanceConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attendance_confirmed_by');
    }
}
