<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Course extends Model
{
    protected $fillable = [
        'code',
        'title',
        'instructor_id',
        'department_id',
        'credits',
        'schedule_days',
        'start_time',
        'end_time',
        'capacity',
        'is_active',
    ];

    protected $casts = [
        'schedule_days' => 'array',
        'is_active' => 'boolean',
    ];

    public function instructor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Ticketing\Models\Department::class, 'department_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class, 'course_id');
    }

    public function registrationRequests(): HasMany
    {
        return $this->hasMany(RegistrationRequest::class, 'course_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
