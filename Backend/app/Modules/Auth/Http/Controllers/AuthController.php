<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Http\Requests\LoginRequest;
use App\Modules\Auth\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Permission names the legacy users.role fallback (User::hasPermission) can grant. */
    private const LEGACY_PERMISSION_NAMES = [
        'admin.users.manage', 'admin.users.profile.view', 'admin.tickets.view_all', 'admin.roles.manage',
        'admin.permissions.manage', 'admin.roles.assign', 'admin.events.manage', 'tickets.escalate',
        'tickets.close', 'tickets.view_scoped', 'tickets.view_any', 'tickets.assign', 'tickets.approve',
    ];

    public function issue(LoginRequest $request, AuthService $authService)
    {
        return response()->json($authService->issueToken($request->validated()));
    }

    public function me(Request $request)
    {
        $user = $request->user();

        // Load student profile if it exists
        $studentProfile = null;
        if ($user->relationLoaded('studentProfile')) {
            $studentProfile = $user->studentProfile;
        } else {
            $studentProfile = $user->studentProfile()->first();
        }

        return response()->json([
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role ?? null,
            'preferredLocale' => $user->preferred_locale ?? 'en',
            'department' => $user->department ?? null,
            'studentId' => $user->student_id ?? null,
            'avatarUrl' => $user->avatar_url,
            'studentProfile' => $studentProfile ? [
                'nationalId' => $studentProfile->national_id,
                'nameAr' => $studentProfile->name_ar,
                'gender' => $studentProfile->gender,
                'birthDate' => $studentProfile->birth_date?->toISOString(),
                'mobile' => $studentProfile->mobile,
                'nationality' => $studentProfile->nationality,
                'program' => $studentProfile->program,
                'statusDesc' => $studentProfile->status_desc,
            ] : null,
        ]);
    }

    /**
     * GET /api/admin/me/permissions
     */
    public function permissions(Request $request)
    {
        $user = $request->user();

        // Report exactly what the API enforces: every known permission the user passes
        // User::hasPermission() for (RBAC roles, or the legacy users.role fallback for accounts
        // without any role). The admin UI gates pages on this list, so UI and API never disagree.
        $known = \App\Models\Permission::query()->pluck('name')
            ->merge(self::LEGACY_PERMISSION_NAMES)
            ->unique();

        $permissions = $known
            ->filter(fn (string $name) => $user->hasPermission($name))
            ->sort()
            ->values();

        return response()->json([
            'data' => $permissions,
        ]);
    }

    /**
     * POST /api/auth/logout
     * Revokes the token used for this request, so it can't be reused after signing out.
     */
    public function logout(Request $request)
    {
        $token = $request->user()?->currentAccessToken();

        // Session-based (SPA cookie) auth uses a transient token that has no delete().
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out.']);
    }

    /**
     * POST /api/auth/password
     */
    public function updatePassword(Request $request)
    {
        $user = $request->user();

        // Minimum length is admin-configurable (Settings > Security), never below 8.
        $minLength = max(8, (int) (\App\Services\SystemSettings::get('security')['minPasswordLength'] ?? 8));

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:' . $minLength, 'max:255', 'confirmed'],
        ]);

        if (!Hash::check((string) $data['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Current password is incorrect.'],
            ]);
        }

        $user->password = (string) $data['password'];
        $user->save();

        return response()->json([
            'message' => 'Password updated successfully.',
        ]);
    }

    /**
     * PATCH /api/me/preferences
     */
    public function updatePreferences(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'preferred_locale' => ['required', 'string', 'in:en,ar'],
        ]);

        $user->preferred_locale = (string) $validated['preferred_locale'];
        $user->save();

        return response()->json([
            'message' => 'Preferences updated successfully.',
            'data' => [
                'preferredLocale' => $user->preferred_locale,
            ],
        ]);
    }
}
