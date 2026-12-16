<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminUsersController extends Controller
{
    /**
     * Canonical role options for admin user management UI.
     *
     * @return array<int, array{value:string,label:string}>
     */
    private function roleOptions(): array
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->get(['name'])
            ->map(fn (Role $role) => [
                'value' => $role->name,
                'label' => ucwords(str_replace('_', ' ', $role->name)),
            ])
            ->all();
    }

    /**
     * GET /api/admin/users
     * Admin-only.
     */
    public function index(Request $request): JsonResponse
    {
        $baseStatsQuery = User::query();

        $stats = [
            'total' => (clone $baseStatsQuery)->count(),
            'students' => (clone $baseStatsQuery)->where('role', 'student')->count(),
            'staff' => (clone $baseStatsQuery)->where('role', '!=', 'student')->count(),
            'suspended' => (clone $baseStatsQuery)->where('status', 'suspended')->count(),
            'pending' => (clone $baseStatsQuery)->where('status', 'pending')->count(),
        ];

        $query = User::query()
            ->select(['id', 'name', 'email', 'role', 'status', 'gender', 'department', 'department_id', 'student_id', 'avatar_path', 'last_login_at'])
            ->with(['studentProfile:id,user_id,gender'])
            ->orderBy('id', 'desc');

        // Optional filters (safe defaults)
        $role = $request->query('role');
        if (is_string($role) && $role !== 'all' && $role !== '') {
            $query->where('role', $role);
        }

        $status = $request->query('status');
        if (is_string($status) && $status !== 'all' && $status !== '') {
            $query->where('status', $status);
        }

        $search = $request->query('search');
        if (is_string($search) && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('student_id', 'like', "%{$search}%");
            });
        }

        $pageSize = (int) $request->query('pageSize', 50);
        if ($pageSize <= 0) {
            $pageSize = 50;
        }
        $pageSize = min($pageSize, 200);

        $users = $query->paginate($pageSize);

        $data = $users->getCollection()->map(function (User $u) {
            return [
                'id' => (string) $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role ?? 'student',
                'gender' => ($u->role === 'student')
                    ? ($u->studentProfile?->gender ?? null)
                    : $u->gender,
                'department' => $u->department,
                'departmentId' => $u->department_id ? (string) $u->department_id : null,
                'studentId' => $u->student_id,
                'status' => $u->status ?: 'active',
                'lastLogin' => optional($u->last_login_at)->toIso8601String(),
                'avatarUrl' => $u->avatar_url,
            ];
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'total' => $users->total(),
                'currentPage' => $users->currentPage(),
                'lastPage' => $users->lastPage(),
                'pageSize' => $pageSize,
            ],
            'stats' => $stats,
            'roles' => $this->roleOptions(),
        ]);
    }

    /**
     * GET /api/admin/users/{id}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            abort(404);
        }

        $u = User::query()
            ->select(['id', 'name', 'email', 'role', 'status', 'gender', 'department', 'department_id', 'student_id', 'avatar_path', 'last_login_at', 'created_at', 'updated_at'])
                ->with('studentProfile')
                ->findOrFail((int) $id);

            $recentTickets = Ticket::query()
                ->select(['id', 'ticket_number', 'title', 'status', 'priority', 'updated_at'])
                ->where('student_user_id', (int) $u->id)
                ->latest('updated_at')
                ->limit(5)
                ->get()
                ->map(static function (Ticket $t) {
                    return [
                        'id' => (string) $t->id,
                        'ticketNumber' => (string) $t->ticket_number,
                        'title' => (string) $t->title,
                        'status' => (string) $t->status,
                        'priority' => (string) $t->priority,
                        'updatedAt' => optional($t->updated_at)->toIso8601String(),
                    ];
                })
                ->values();

            $studentProfile = $u->studentProfile;

        return response()->json([
            'data' => [
                'id' => (string) $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role ?? 'student',
                    'gender' => $studentProfile?->gender ?? $u->gender,
                'department' => $u->department,
                'departmentId' => $u->department_id ? (string) $u->department_id : null,
                'studentId' => $u->student_id,
                'status' => $u->status ?: 'active',
                'createdAt' => optional($u->created_at)->toIso8601String(),
                'updatedAt' => optional($u->updated_at)->toIso8601String(),
                'lastLogin' => optional($u->last_login_at)->toIso8601String(),
                'avatarUrl' => $u->avatar_url,
                    'studentProfile' => $studentProfile ? [
                        'gender' => $studentProfile->gender,
                        'nationalId' => $studentProfile->national_id,
                        'nameAr' => $studentProfile->name_ar,
                        'program' => $studentProfile->program,
                        'statusDesc' => $studentProfile->status_desc,
                    ] : null,
                    'recentTickets' => $recentTickets,
            ],
        ]);
    }

    /**
     * POST /api/admin/users
     * Admin-only.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', 'string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
            'gender' => ['nullable', 'string', Rule::in(['male', 'female'])],
            'department' => ['nullable', 'string', 'max:255'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'student_id' => ['nullable', 'string', 'max:100'],
        ]);

        // Resolve the department name from its ID when provided,
        // keeping both the FK (department_id) and denormalized name (department) in sync.
        $departmentId = $validated['department_id'] ?? null;
        if ($departmentId !== null) {
            $departmentName = Department::query()->where('id', (int) $departmentId)->value('name');
        } else {
            $departmentName = $validated['department'] ?? null;
        }

        if ($validated['role'] === 'department_manager' && $departmentId === null) {
            return response()->json([
                'message' => 'department_id is required when creating a department_manager.',
            ], 422);
        }

        if ($validated['role'] === 'head_supervisor' && $departmentId !== null) {
            return response()->json([
                'message' => 'head_supervisor must be created without a department_id.',
            ], 422);
        }

        $user = DB::transaction(function () use ($validated, $departmentId, $departmentName) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
                'status' => 'active',
                'gender' => $validated['gender'] ?? null,
                'department_id' => $departmentId !== null ? (int) $departmentId : null,
                'department' => $departmentName,
                'student_id' => $validated['student_id'] ?? null,
            ]);

            $role = Role::query()
                ->where('name', $validated['role'])
                ->where('guard_name', 'web')
                ->first();

            if ($role) {
                $pivotDepartmentId = in_array($validated['role'], ['department_manager'], true)
                    ? $departmentId
                    : null;

                $user->roles()->sync([
                    $role->id => ['department_id' => $pivotDepartmentId],
                ]);
            }

            return $user;
        });

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'USER_CREATED',
            'user',
            (string) $user->id,
            $user->name,
            'Admin created a new user account.',
            [
                'role' => $user->role,
                'department_id' => $user->department_id ? (string) $user->department_id : null,
            ],
            $request
        );

        return response()->json([
            'data' => [
                'id' => (string) $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role ?? 'student',
                'gender' => $user->gender,
                'department' => $user->department,
                'departmentId' => $user->department_id ? (string) $user->department_id : null,
                'studentId' => $user->student_id,
                'status' => $user->status ?: 'active',
                'lastLogin' => null,
            ],
        ], 201);
    }

    /**
     * PUT /api/admin/users/{id}
     * Admin-only.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            abort(404);
        }

        $user = User::query()->findOrFail((int) $id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['sometimes', 'nullable', 'string', 'min:8'],
            'role' => ['sometimes', 'required', 'string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
            'gender' => ['sometimes', 'nullable', 'string', Rule::in(['male', 'female'])],
            'department' => ['sometimes', 'nullable', 'string', 'max:255'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'student_id' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $nextRole = (string) ($validated['role'] ?? $user->role ?? 'student');
        $departmentId = array_key_exists('department_id', $validated)
            ? $validated['department_id']
            : $user->department_id;

        if ($nextRole === 'department_manager' && $departmentId === null) {
            return response()->json([
                'message' => 'department_id is required when role is department_manager.',
            ], 422);
        }

        if ($nextRole === 'head_supervisor' && $departmentId !== null) {
            return response()->json([
                'message' => 'head_supervisor must not have a department_id.',
            ], 422);
        }

        $updated = DB::transaction(function () use ($user, $validated, $nextRole, $departmentId) {
            if (array_key_exists('name', $validated)) {
                $user->name = $validated['name'];
            }
            if (array_key_exists('email', $validated)) {
                $user->email = $validated['email'];
            }
            if (array_key_exists('student_id', $validated)) {
                $user->student_id = $validated['student_id'];
            }
            if (!empty($validated['password'])) {
                $user->password = Hash::make((string) $validated['password']);
            }

            $user->role = $nextRole;

            if (array_key_exists('gender', $validated) && $nextRole !== 'student') {
                $user->gender = $validated['gender'];
            }

            if (array_key_exists('department_id', $validated) || array_key_exists('department', $validated) || array_key_exists('role', $validated)) {
                $resolvedDepartmentId = $nextRole === 'head_supervisor' ? null : ($departmentId !== null ? (int) $departmentId : null);
                $resolvedDepartmentName = null;

                if ($resolvedDepartmentId !== null) {
                    $resolvedDepartmentName = Department::query()->where('id', $resolvedDepartmentId)->value('name');
                } elseif (array_key_exists('department', $validated)) {
                    $resolvedDepartmentName = $validated['department'];
                }

                $user->department_id = $resolvedDepartmentId;
                $user->department = $resolvedDepartmentName;
            }

            $user->save();

            if (array_key_exists('role', $validated) || array_key_exists('department_id', $validated)) {
                $role = Role::query()
                    ->where('name', $nextRole)
                    ->where('guard_name', 'web')
                    ->first();

                if ($role) {
                    $pivotDepartmentId = in_array($nextRole, ['department_manager'], true)
                        ? $user->department_id
                        : null;

                    $user->roles()->sync([
                        $role->id => ['department_id' => $pivotDepartmentId],
                    ]);
                }
            }

            if (array_key_exists('gender', $validated) && $nextRole === 'student') {
                StudentProfile::query()->updateOrCreate(
                    ['user_id' => (int) $user->id],
                    ['gender' => $validated['gender']]
                );
            }

            return $user->load('studentProfile');
        });

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'USER_UPDATED',
            'user',
            (string) $updated->id,
            $updated->name,
            'Admin updated a user account.',
            [
                'role' => $updated->role,
                'department_id' => $updated->department_id ? (string) $updated->department_id : null,
            ],
            $request
        );

        return response()->json([
            'data' => [
                'id' => (string) $updated->id,
                'name' => $updated->name,
                'email' => $updated->email,
                'role' => $updated->role ?? 'student',
                'gender' => ($updated->role === 'student')
                    ? ($updated->studentProfile?->gender ?? null)
                    : $updated->gender,
                'department' => $updated->department,
                'departmentId' => $updated->department_id ? (string) $updated->department_id : null,
                'studentId' => $updated->student_id,
                'status' => $updated->status ?: 'active',
                'lastLogin' => optional($updated->last_login_at)->toIso8601String(),
            ],
        ]);
    }

    /**
     * PATCH /api/admin/users/{id}/status
     * Admin-only.
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            abort(404);
        }

        $target = User::query()->findOrFail((int) $id);
        $actor = $request->user();

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['active', 'suspended', 'pending'])],
        ]);

        if ($actor && (int) $actor->id === (int) $target->id && $validated['status'] !== 'active') {
            return response()->json([
                'message' => 'You cannot suspend your own account.',
            ], 422);
        }

        $target->status = $validated['status'];
        $target->save();

        // SECURITY: suspending an account ends all of its sessions immediately.
        if ($target->isSuspended()) {
            $target->tokens()->delete();
        }

        app(\App\Services\AuditLogService::class)->record(
            $actor,
            'USER_STATUS_UPDATED',
            'user',
            (string) $target->id,
            $target->name,
            'Admin changed user status.',
            [
                'status' => $target->status,
            ],
            $request
        );

        return response()->json([
            'data' => [
                'id' => (string) $target->id,
                'status' => $target->status,
            ],
        ]);
    }

    /**
     * DELETE /api/admin/users/{id}
     * Admin-only.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            abort(404);
        }

        $target = User::query()->findOrFail((int) $id);
        $actor = $request->user();

        if ($actor && (int) $actor->id === (int) $target->id) {
            return response()->json([
                'message' => 'You cannot delete your own account.',
            ], 422);
        }

        DB::transaction(function () use ($target) {
            $target->roles()->detach();
            $target->delete();
        });

        app(\App\Services\AuditLogService::class)->record(
            $actor,
            'USER_DELETED',
            'user',
            (string) $target->id,
            $target->name,
            'Admin deleted a user account.',
            [
                'email' => $target->email,
            ],
            $request
        );

        return response()->json([
            'message' => 'User deleted successfully.',
        ]);
    }
}
