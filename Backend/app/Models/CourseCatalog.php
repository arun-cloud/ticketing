<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseCatalog extends Model
{
    protected $table = 'course_catalog';

    protected $fillable = [
        'code',
        'title',
        'title_ar',
        'credit_hours',
        'program_name',
        'program_name_ar',
        'wp_program_slug',
        'wp_post_id',
        'year',
        'semester',
    ];
}
