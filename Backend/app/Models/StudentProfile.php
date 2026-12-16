<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentProfile extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'national_id',
        'name_ar',
        'gender',
        'birth_date',
        'mobile',
        'nationality',
        'program',
        'program_name',
        'status_desc',
    ];

    protected $appends = [
        'program_name',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
        ];
    }

    /**
     * Get the user that owns this student profile.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getProgramNameAttribute(): ?string
    {
        return $this->attributes['program'] ?? null;
    }

    public function setProgramNameAttribute(?string $value): void
    {
        $this->attributes['program'] = $value;
    }
}
