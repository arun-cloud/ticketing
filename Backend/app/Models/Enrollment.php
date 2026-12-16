<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Enrollment extends Model
{
    protected $fillable = [
        'student_id',
        'course_id',
        'status',
        'enrolled_at',
        'dropped_at',
    ];

    protected $casts = [
        'enrolled_at' => 'datetime',
        'dropped_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function courseCatalog(): BelongsTo
    {
        return $this->belongsTo(CourseCatalog::class, 'course_id');
    }

    // Backward-compatible alias for existing callers.
    public function course(): BelongsTo
    {
        return $this->courseCatalog();
    }
}
