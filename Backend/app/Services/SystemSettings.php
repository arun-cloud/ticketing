<?php

namespace App\Services;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Admin-managed system settings, stored one JSON row per section in `system_settings`.
 *
 * Usage: SystemSettings::get('sla')['urgent'], SystemSettings::get('security')['minPasswordLength'].
 * Values are always merged over defaults, so callers never see missing keys.
 * All sections are cached together (one cache read per request, memoized in-process).
 */
class SystemSettings
{
    public const CACHE_KEY = 'system_settings.all';

    public const EMAIL_TEMPLATE_KEYS = [
        'ticket_created',
        'ticket_assigned',
        'ticket_closed',
        'approval_required',
        'approval_granted',
        'approval_rejected',
    ];

    public const SLA_PRIORITIES = ['urgent', 'high', 'medium', 'low'];

    /** @var array<string, mixed>|null in-process memo of stored rows */
    private static ?array $memo = null;

    /** Default value of every section (used until a section is first saved). */
    public static function defaults(): array
    {
        return [
            'general' => [
                'institutionName' => '',
                'institutionEmail' => '',
                'institutionPhone' => '',
                'timezone' => 'Asia/Riyadh',
                'dateFormat' => 'en-GB',
            ],
            'sla' => [
                'urgent' => 4,
                'high' => 24,
                'medium' => 48,
                'low' => 72,
            ],
            'notifications' => [
                'slaBreach' => true,
                'escalation' => true,
                'newTicket' => false,
                'dailyDigest' => false,
            ],
            'security' => [
                'minPasswordLength' => 8,
            ],
            // Template key => ['subject' => ..., 'body' => ...]; empty until saved
            // (the admin UI offers localized starter text for unsaved templates).
            'emailTemplates' => (object) [],
        ];
    }

    public static function sections(): array
    {
        return array_keys(self::defaults());
    }

    /** Laravel validation rules for one section's payload (keys are whitelisted by these rules). */
    public static function rules(string $section): array
    {
        switch ($section) {
            case 'general':
                return [
                    'institutionName' => ['present', 'nullable', 'string', 'max:255'],
                    'institutionEmail' => ['present', 'nullable', 'string', 'email', 'max:255'],
                    'institutionPhone' => ['present', 'nullable', 'string', 'max:50'],
                    'timezone' => ['required', 'string', 'timezone:all', 'max:64'],
                    'dateFormat' => ['required', 'string', 'in:en-GB,en-US'],
                ];
            case 'sla':
                $rules = [];
                foreach (self::SLA_PRIORITIES as $priority) {
                    $rules[$priority] = ['required', 'integer', 'min:1', 'max:8760'];
                }

                return $rules;
            case 'notifications':
                return [
                    'slaBreach' => ['required', 'boolean'],
                    'escalation' => ['required', 'boolean'],
                    'newTicket' => ['required', 'boolean'],
                    'dailyDigest' => ['required', 'boolean'],
                ];
            case 'security':
                return [
                    'minPasswordLength' => ['required', 'integer', 'min:8', 'max:64'],
                ];
            case 'emailTemplates':
                $rules = [];
                foreach (self::EMAIL_TEMPLATE_KEYS as $key) {
                    $rules[$key] = ['sometimes', 'array:subject,body'];
                    $rules["{$key}.subject"] = ["required_with:{$key}", 'string', 'max:255'];
                    $rules["{$key}.body"] = ["required_with:{$key}", 'string', 'max:10000'];
                }

                return $rules;
        }

        return [];
    }

    /** Normalize validated input into the stored shape (casts types, drops unknown keys). */
    public static function normalize(string $section, array $validated): array
    {
        switch ($section) {
            case 'general':
                return [
                    'institutionName' => trim((string) ($validated['institutionName'] ?? '')),
                    'institutionEmail' => trim((string) ($validated['institutionEmail'] ?? '')),
                    'institutionPhone' => trim((string) ($validated['institutionPhone'] ?? '')),
                    'timezone' => (string) $validated['timezone'],
                    'dateFormat' => (string) $validated['dateFormat'],
                ];
            case 'sla':
                $out = [];
                foreach (self::SLA_PRIORITIES as $priority) {
                    $out[$priority] = (int) $validated[$priority];
                }

                return $out;
            case 'notifications':
                return array_map(fn ($v) => (bool) $v, array_intersect_key($validated, self::defaults()['notifications']));
            case 'security':
                return ['minPasswordLength' => (int) $validated['minPasswordLength']];
            case 'emailTemplates':
                $out = [];
                foreach (self::EMAIL_TEMPLATE_KEYS as $key) {
                    if (isset($validated[$key]) && is_array($validated[$key])) {
                        $out[$key] = [
                            'subject' => (string) $validated[$key]['subject'],
                            'body' => (string) $validated[$key]['body'],
                        ];
                    }
                }

                return $out;
        }

        return [];
    }

    /** One section, merged over its defaults. */
    public static function get(string $section): array
    {
        $defaults = self::defaults()[$section] ?? [];
        $defaults = is_object($defaults) ? (array) $defaults : $defaults;
        $stored = self::stored()[$section] ?? null;

        if (!is_array($stored)) {
            return $defaults;
        }

        if ($section === 'emailTemplates') {
            return $stored;
        }

        return array_merge($defaults, array_intersect_key($stored, $defaults));
    }

    /** Every section, merged over defaults (emailTemplates is an object even when empty). */
    public static function all(): array
    {
        $out = [];
        foreach (self::sections() as $section) {
            $value = self::get($section);
            $out[$section] = $section === 'emailTemplates' ? (object) $value : $value;
        }

        return $out;
    }

    /** Replace one section and invalidate the cache. Returns the merged section. */
    public static function put(string $section, array $value): array
    {
        SystemSetting::query()->updateOrCreate(
            ['section' => $section],
            ['value' => $value],
        );

        self::flush();

        return self::get($section);
    }

    /** Hours allowed for a ticket of the given priority. */
    public static function slaHoursFor(?string $priority): int
    {
        $sla = self::get('sla');
        $key = strtolower((string) $priority);

        return (int) ($sla[$key] ?? $sla['medium'] ?? 48);
    }

    public static function flush(): void
    {
        self::$memo = null;
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<string, mixed> section => stored value */
    private static function stored(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        try {
            $rows = Cache::rememberForever(self::CACHE_KEY, function () {
                return SystemSetting::query()->pluck('value', 'section')->all();
            });
        } catch (Throwable $e) {
            // Table not migrated yet / cache unavailable: fall back to defaults for this request.
            report($e);

            return self::$memo = [];
        }

        return self::$memo = is_array($rows) ? $rows : [];
    }
}
