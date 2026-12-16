<?php

namespace App\Http\Controllers;

use App\Services\AuditLogService;
use App\Services\SystemSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SystemSettingsController extends Controller
{
    /**
     * GET /api/admin/settings — every section, merged over defaults.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => SystemSettings::all(),
        ]);
    }

    /**
     * PUT /api/admin/settings/{section} — replace one section.
     * Body: the section object itself (e.g. {"urgent":4,"high":24,"medium":48,"low":72}).
     */
    public function update(Request $request, string $section): JsonResponse
    {
        if (!in_array($section, SystemSettings::sections(), true)) {
            return response()->json(['message' => 'Unknown settings section.'], 404);
        }

        $payload = $request->json()->all();
        $rules = SystemSettings::rules($section);

        $validator = Validator::make($payload, $rules);
        // Reject keys that are not part of the section's shape.
        $validator->after(function ($v) use ($payload, $rules) {
            $allowed = array_filter(array_keys($rules), fn ($key) => !str_contains($key, '.'));
            foreach (array_diff(array_keys($payload), $allowed) as $unknown) {
                $v->errors()->add((string) $unknown, 'Unknown setting.');
            }
        });
        $validated = $validator->validate();

        $before = SystemSettings::get($section);
        $value = SystemSettings::normalize($section, $validated);
        $saved = SystemSettings::put($section, $value);

        $changedKeys = array_values(array_keys(array_filter(
            $saved,
            fn ($v, $k) => !array_key_exists($k, $before) || $before[$k] !== $v,
            ARRAY_FILTER_USE_BOTH
        )));

        app(AuditLogService::class)->record(
            $request->user(),
            'SETTINGS_UPDATED',
            'system_settings',
            $section,
            $section,
            "System settings section '{$section}' updated.",
            ['section' => $section, 'changed_keys' => $changedKeys],
            $request,
        );

        return response()->json([
            'message' => 'Settings saved.',
            'data' => $section === 'emailTemplates' ? (object) $saved : $saved,
        ]);
    }
}
