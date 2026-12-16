<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\TicketCategoryApprovalTemplate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class DepartmentsController extends Controller
{
    /**
     * GET /api/departments
     * Returns: { departments: [{ id, name }] }
     */
    public function index(Request $request)
    {
        $isArabic = app()->getLocale() === 'ar';

        $departments = Department::query()
            ->orderBy('name')
            ->get(['id', 'name', ...(Schema::hasColumn('departments', 'name_ar') ? ['name_ar'] : [])]);

        return response()->json([
            'departments' => $departments->map(fn (Department $d) => [
                'id' => (string) $d->id,
                'name' => $isArabic && !empty($d->name_ar) ? (string) $d->name_ar : (string) $d->name,
                'nameEn' => (string) $d->name,
                'nameAr' => Schema::hasColumn('departments', 'name_ar') ? (string) ($d->name_ar ?? '') : '',
            ])->values(),
        ]);
    }

    /**
     * GET /api/admin/departments
     * Admin list with staff counts and template usage.
     */
    public function adminIndex(Request $request)
    {
        $isArabic = app()->getLocale() === 'ar';

        $departments = Department::query()
            ->withCount([
                'users',
                'approvalTemplates',
                'tickets',
            ])
            ->orderBy('name')
            ->get()
            ->map(fn (Department $d) => $this->departmentPayload($d, $isArabic))
            ->values();

        return response()->json(['data' => $departments]);
    }

    /**
     * POST /api/admin/departments
     * Body: { name }
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')],
            'name_ar' => Schema::hasColumn('departments', 'name_ar')
                ? ['sometimes', 'nullable', 'string', 'max:255']
                : ['sometimes'],
        ]);

        $payload = ['name' => trim((string) $data['name'])];
        if (Schema::hasColumn('departments', 'name_ar')) {
            $payload['name_ar'] = isset($data['name_ar']) ? trim((string) $data['name_ar']) : null;
        }

        $department = Department::query()->create($payload);

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'DEPARTMENT_CREATED',
            'department',
            (string) $department->id,
            $department->name,
            'Admin created a department.',
            [],
            $request
        );

        return response()->json([
            'data' => $this->departmentPayload($department, app()->getLocale() === 'ar'),
        ], 201);
    }

    /**
     * PUT /api/admin/departments/{id}
     * Body: { name }
     */
    public function update(Request $request, string $id)
    {
        $department = Department::query()->findOrFail((int) $id);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')->ignore($department->id)],
            'name_ar' => Schema::hasColumn('departments', 'name_ar')
                ? ['sometimes', 'nullable', 'string', 'max:255']
                : ['sometimes'],
        ]);

        $payload = ['name' => trim((string) $data['name'])];
        if (Schema::hasColumn('departments', 'name_ar') && array_key_exists('name_ar', $data)) {
            $payload['name_ar'] = isset($data['name_ar']) ? trim((string) $data['name_ar']) : null;
        }
        $department->update($payload);

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'DEPARTMENT_UPDATED',
            'department',
            (string) $department->id,
            $department->name,
            'Admin updated a department.',
            [],
            $request
        );

        return response()->json(['data' => $this->departmentPayload($department, app()->getLocale() === 'ar')]);
    }

    /**
     * DELETE /api/admin/departments/{id}
     * Blocked if the department is referenced by users, approval templates, or tickets.
     */
    public function destroy(Request $request, string $id)
    {
        $department = Department::query()->findOrFail((int) $id);

        if ($department->users()->count() > 0) {
            return response()->json([
                'error' => 'Cannot delete department: staff users are assigned to it. Reassign them first.',
            ], 409);
        }

        if ($department->approvalTemplates()->count() > 0) {
            return response()->json([
                'error' => 'Cannot delete department: approval chains reference it. Remove those steps first.',
            ], 409);
        }

        if ($department->tickets()->count() > 0) {
            return response()->json([
                'error' => 'Cannot delete department: tickets exist for it.',
            ], 409);
        }

        $department->delete();

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'DEPARTMENT_DELETED',
            'department',
            (string) $department->id,
            $department->name,
            'Admin deleted a department.',
            [],
            $request
        );

        return response()->json(['message' => 'Department deleted.']);
    }

    private function departmentPayload(Department $department, bool $isArabic = false): array
    {
        $nameEn = (string) $department->name;
        $nameAr = Schema::hasColumn('departments', 'name_ar') ? (string) ($department->name_ar ?? '') : '';

        return [
            'id' => (string) $department->id,
            'name' => $isArabic && $nameAr !== '' ? $nameAr : $nameEn,
            'nameEn' => $nameEn,
            'nameAr' => $nameAr,
            'staffCount' => (int) ($department->users_count ?? 0),
            'templateSteps' => (int) ($department->approval_templates_count ?? 0),
            'ticketCount' => (int) ($department->tickets_count ?? 0),
        ];
    }
}
