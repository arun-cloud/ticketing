<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per settings section (general, sla, notifications, security, emailTemplates).
 * Read through App\Services\SystemSettings, which merges defaults and caches.
 */
class SystemSetting extends Model
{
    protected $table = 'system_settings';

    protected $fillable = [
        'section',
        'value',
    ];

    protected $casts = [
        'value' => 'array',
    ];
}
