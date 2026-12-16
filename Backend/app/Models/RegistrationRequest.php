<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegistrationRequest extends Model
{
    protected $fillable = [
        'ticket_id',
        'course_id',
        'swap_with_course_id',
        'action',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Ticketing\Models\Ticket::class, 'ticket_id');
    }

    public function courseCatalog(): BelongsTo
    {
        return $this->belongsTo(CourseCatalog::class, 'course_id');
    }

    public function swapWithCourseCatalog(): BelongsTo
    {
        return $this->belongsTo(CourseCatalog::class, 'swap_with_course_id');
    }

    // Backward-compatible aliases for existing callers.
    public function course(): BelongsTo
    {
        return $this->courseCatalog();
    }

    public function swapWithCourse(): BelongsTo
    {
        return $this->swapWithCourseCatalog();
    }
}
