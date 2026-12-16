<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Ticketing\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class StaffApproversController extends Controller
{
    /**
     * GET /api/admin/approval-staff
     * List staff users with their assigned department and approval usage.
     * Query params: q (search name/email), department_id, pageSize.
     */
    public function index(Request $request)
    {
        $isArabic = app()->getLocale() === 'ar';

        $query = User::query()
            ->whereIn('role', ['staff', 'department_manager'])
            ->with('department');

        if ($request->filled('q')) {
            $q = (string) $request->query('q');
            $query->where(function ($w) use ($q) {
                $w->where('name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%");
            });
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', (int) $request->query('department_id'));
        }

        $pageSize = (int) $request->query('pageSize', 50);
        if ($pageSize <= 0 || $pageSize > 200) {
            $pageSize = 50;
        }

        $staff = $query
            ->orderBy('name')
            ->paginate($pageSize);

        $departments = Department::query()
            ->orderBy('name')
            ->get(['id', 'name', ...(Schema::hasColumn('departments', 'name_ar') ? ['name_ar'] : [])])
            ->map(fn (Department $d) => [
                'id' => (string) $d->id,
                'name' => $isArabic && !empty($d->name_ar) ? (string) $d->name_ar : (string) $d->name,
                'nameEn' => (string) $d->name,
                'nameAr' => Schema::hasColumn('departments', 'name_ar') ? (string) ($d->name_ar ?? '') : '',
            ])
            ->values();

        return response()->json([
            'data' => collect($staff->items())->map(fn (User $u) => $this->staffPayload($u, $isArabic))->values(),
            'meta' => [
                'total' => $staff->total(),
                'currentPage' => $staff->currentPage(),
                'pageSize' => $pageSize,
            ],
            'departments' => $departments,
        ]);
    }

    /**
     * PUT /api/admin/users/{id}/department
     * Assign or reassign a staff user's department.
     * Body: { department_id: int|null }
     */
    public function updateDepartment(Request $request, string $id)
    {
        $user = User::query()->findOrFail((int) $id);

        // Any non-student account (built-in or custom staff roles) can belong to a department.
        if ($user->isStudent()) {
            return response()->json(['error' => 'Only staff or admin users can be assigned a department.'], 422);
        }

        $data = $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);

        $departmentId = $data['department_id'] ?? null;

        $user->department_id = $departmentId;
        $user->department = $departmentId
            ? (Department::query()->where('id', $departmentId)->value('name'))
            : null;
        $user->save();

        $user->load('department');

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'STAFF_DEPARTMENT_UPDATED',
            'user',
            (string) $user->id,
            $user->name,
            'Updated staff department assignment.',
            [
                'department_id' => $departmentId !== null ? (string) $departmentId : null,
            ],
            $request
        );

        return response()->json(['data' => $this->staffPayload($user, app()->getLocale() === 'ar')]);
    }

    private function staffPayload(User $user, bool $isArabic = false): array
    {
        $department = $user->getRelationValue('department');
        $departmentNameEn = $department?->name;
        $departmentNameAr = Schema::hasColumn('departments', 'name_ar') ? ($department?->name_ar ?? null) : null;

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'gender' => $user->gender,
            'departmentId' => $user->department_id ? (string) $user->department_id : null,
            'departmentName' => $isArabic && !empty($departmentNameAr) ? (string) $departmentNameAr : $departmentNameEn,
            'departmentNameEn' => $departmentNameEn,
            'departmentNameAr' => $departmentNameAr,
        ];
    }
}
