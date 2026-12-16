<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketCategoryApprovalTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApprovalChainsController extends Controller
{
    private const GENDER_MODES = ['any', 'same_as_ticket', 'female_to_female_else_any', 'male_to_male_else_any'];

    /** "approval" = a department approves; "student_acknowledgement" = the student confirms reading it. */
    private const STEP_ACK = 'student_acknowledgement';
    private const STEP_TYPES = ['approval', self::STEP_ACK];

    /**
     * GET /api/admin/approval-chains
     * List all service categories with their ordered departmental approval chains.
     */
    public function index(Request $request)
    {
        $isArabic = app()->getLocale() === 'ar';

        $categories = TicketCategory::query()
            ->with(['approvalTemplates' => fn ($q) => $q->orderBy('step_order')->with(['department', 'approver'])])
            ->orderBy('name')
            ->get()
            ->map(fn (TicketCategory $c) => $this->categoryPayload($c, $isArabic))
            ->values();

        return response()->json(['data' => $categories]);
    }

    /**
     * GET /api/admin/approval-chains/{categoryId}
     * Single category with its full chain (for the editor).
     */
    public function show(Request $request, string $categoryId)
    {
        $isArabic = app()->getLocale() === 'ar';

        $category = TicketCategory::query()
            ->with(['approvalTemplates' => fn ($q) => $q->orderBy('step_order')->with(['department', 'approver'])])
            ->findOrFail((int) $categoryId);

        return response()->json([
            'data' => $this->categoryPayload($category, $isArabic),
        ]);
    }

    /**
     * POST /api/admin/approval-chains
     * Create a new service category with an optional initial approval chain.
     * Body: { name, steps?: [{ department_id, label?, is_final? }] }
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('ticket_categories', 'name')],
            'name_ar' => Schema::hasColumn('ticket_categories', 'name_ar')
                ? ['sometimes', 'nullable', 'string', 'max:255']
                : ['sometimes'],
            'has_period_fields' => Schema::hasColumn('ticket_categories', 'has_period_fields')
                ? ['sometimes', 'boolean']
                : ['sometimes'],
            'student_instruction' => Schema::hasColumn('ticket_categories', 'student_instruction')
                ? ['sometimes', 'nullable', 'string', 'max:4000']
                : ['sometimes'],
            'student_instruction_ar' => Schema::hasColumn('ticket_categories', 'student_instruction_ar')
                ? ['sometimes', 'nullable', 'string', 'max:4000']
                : ['sometimes'],
            'initiator' => ['sometimes', 'string', Rule::in(['student', 'staff'])],
            'initiator_department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'steps' => ['nullable', 'array'],
            'steps.*.step_type' => ['nullable', 'string', Rule::in(self::STEP_TYPES)],
            // Acknowledgement steps (the student confirms) have no department.
            'steps.*.department_id' => ['nullable', 'required_unless:steps.*.step_type,student_acknowledgement', 'integer', 'exists:departments,id'],
            'steps.*.approver_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'steps.*.gender' => ['nullable', 'string', Rule::in(['male', 'female'])],
            'steps.*.gender_mode' => ['nullable', 'string', Rule::in(self::GENDER_MODES)],
            'steps.*.label' => ['nullable', 'string', 'max:255'],
            'steps.*.label_ar' => Schema::hasColumn('ticket_category_approval_templates', 'label_ar')
                ? ['nullable', 'string', 'max:255']
                : ['sometimes'],
            'steps.*.is_final' => ['nullable', 'boolean'],
            'steps.*.requires_payment' => ['nullable', 'boolean'],
        ]);

        // validated() builds wildcard arrays in rule order, which can shuffle the steps when only
        // some of them carry an optional key — restore the order the admin submitted.
        if (isset($data['steps']) && is_array($data['steps'])) {
            ksort($data['steps']);
        }

        $this->validateStepApprovers($data['steps'] ?? []);
        $this->validateSinglePaymentStep($data['steps'] ?? []);
        $this->validateStepTypes($data['steps'] ?? []);

        $category = DB::transaction(function () use ($data) {
            $payload = ['name' => $data['name']];
            if (Schema::hasColumn('ticket_categories', 'has_period_fields')) {
                $payload['has_period_fields'] = (bool) ($data['has_period_fields'] ?? false);
            }
            if (Schema::hasColumn('ticket_categories', 'student_instruction')) {
                $payload['student_instruction'] = isset($data['student_instruction'])
                    ? trim((string) $data['student_instruction'])
                    : null;
            }
            if (Schema::hasColumn('ticket_categories', 'name_ar')) {
                $payload['name_ar'] = isset($data['name_ar'])
                    ? trim((string) $data['name_ar'])
                    : null;
            }
            if (Schema::hasColumn('ticket_categories', 'student_instruction_ar')) {
                $payload['student_instruction_ar'] = isset($data['student_instruction_ar'])
                    ? trim((string) $data['student_instruction_ar'])
                    : null;
            }

            if (Schema::hasColumn('ticket_categories', 'initiator')) {
                $payload['initiator'] = $data['initiator'] ?? TicketCategory::INITIATOR_STUDENT;
                $payload['initiator_department_id'] = ($payload['initiator'] === TicketCategory::INITIATOR_STAFF)
                    ? ($data['initiator_department_id'] ?? null)
                    : null;
            }

            $category = TicketCategory::query()->create($payload);

            $this->replaceSteps($category, $data['steps'] ?? []);

            return $category;
        });

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'APPROVAL_CHAIN_CREATED',
            'ticket_category',
            (string) $category->id,
            $category->name,
            'Created approval chain category.',
            [
                'step_count' => count($data['steps'] ?? []),
            ],
            $request
        );

        return response()->json([
            'data' => $this->categoryPayload($category, app()->getLocale() === 'ar'),
        ], 201);
    }

    /**
     * PUT /api/admin/approval-chains/{categoryId}
     * Rename a category and optionally replace its whole approval chain.
     * Body: { name?, steps?, approval_chain_active? }
     */
    public function update(Request $request, string $categoryId)
    {
        $category = TicketCategory::query()->findOrFail((int) $categoryId);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('ticket_categories', 'name')->ignore($category->id)],
            'approval_chain_active' => ['sometimes', 'boolean'],
            'name_ar' => Schema::hasColumn('ticket_categories', 'name_ar')
                ? ['sometimes', 'nullable', 'string', 'max:255']
                : ['sometimes'],
            'has_period_fields' => Schema::hasColumn('ticket_categories', 'has_period_fields')
                ? ['sometimes', 'boolean']
                : ['sometimes'],
            'student_instruction' => Schema::hasColumn('ticket_categories', 'student_instruction')
                ? ['sometimes', 'nullable', 'string', 'max:4000']
                : ['sometimes'],
            'student_instruction_ar' => Schema::hasColumn('ticket_categories', 'student_instruction_ar')
                ? ['sometimes', 'nullable', 'string', 'max:4000']
                : ['sometimes'],
            'initiator' => ['sometimes', 'string', Rule::in(['student', 'staff'])],
            'initiator_department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'steps' => ['sometimes', 'array'],
            'steps.*.step_type' => ['nullable', 'string', Rule::in(self::STEP_TYPES)],
            // Acknowledgement steps (the student confirms) have no department.
            'steps.*.department_id' => ['nullable', 'required_unless:steps.*.step_type,student_acknowledgement', 'integer', 'exists:departments,id'],
            'steps.*.approver_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'steps.*.gender' => ['nullable', 'string', Rule::in(['male', 'female'])],
            'steps.*.gender_mode' => ['nullable', 'string', Rule::in(self::GENDER_MODES)],
            'steps.*.label' => ['nullable', 'string', 'max:255'],
            'steps.*.label_ar' => Schema::hasColumn('ticket_category_approval_templates', 'label_ar')
                ? ['nullable', 'string', 'max:255']
                : ['sometimes'],
            'steps.*.is_final' => ['nullable', 'boolean'],
            'steps.*.requires_payment' => ['nullable', 'boolean'],
        ]);

        // validated() builds wildcard arrays in rule order, which can shuffle the steps when only
        // some of them carry an optional key — restore the order the admin submitted.
        if (isset($data['steps']) && is_array($data['steps'])) {
            ksort($data['steps']);
        }

        $this->validateStepApprovers($data['steps'] ?? []);
        $this->validateSinglePaymentStep($data['steps'] ?? []);
        $this->validateStepTypes($data['steps'] ?? []);

        DB::transaction(function () use ($category, $data) {
            if (array_key_exists('approval_chain_active', $data)) {
                $category->update(['approval_chain_active' => (bool) $data['approval_chain_active']]);
            }

            if (isset($data['name'])) {
                $category->update(['name' => $data['name']]);
            }

            if (Schema::hasColumn('ticket_categories', 'has_period_fields') && array_key_exists('has_period_fields', $data)) {
                $category->has_period_fields = (bool) $data['has_period_fields'];
                $category->save();
            }

            if (Schema::hasColumn('ticket_categories', 'student_instruction') && array_key_exists('student_instruction', $data)) {
                $category->student_instruction = isset($data['student_instruction'])
                    ? trim((string) $data['student_instruction'])
                    : null;
                $category->save();
            }

            if (Schema::hasColumn('ticket_categories', 'name_ar') && array_key_exists('name_ar', $data)) {
                $category->name_ar = isset($data['name_ar'])
                    ? trim((string) $data['name_ar'])
                    : null;
                $category->save();
            }

            if (Schema::hasColumn('ticket_categories', 'student_instruction_ar') && array_key_exists('student_instruction_ar', $data)) {
                $category->student_instruction_ar = isset($data['student_instruction_ar'])
                    ? trim((string) $data['student_instruction_ar'])
                    : null;
                $category->save();
            }

            if (Schema::hasColumn('ticket_categories', 'initiator') && array_key_exists('initiator', $data)) {
                $category->initiator = $data['initiator'];
                // An explicit null clears the department (= any department with the permission).
                $category->initiator_department_id = $data['initiator'] === TicketCategory::INITIATOR_STAFF
                    ? (array_key_exists('initiator_department_id', $data) ? $data['initiator_department_id'] : $category->initiator_department_id)
                    : null;
                $category->save();
            } elseif (Schema::hasColumn('ticket_categories', 'initiator_department_id') && array_key_exists('initiator_department_id', $data)) {
                $category->initiator_department_id = $data['initiator_department_id'];
                $category->save();
            }

            if (array_key_exists('steps', $data)) {
                $this->replaceSteps($category, $data['steps']);
            }
        });

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'APPROVAL_CHAIN_UPDATED',
            'ticket_category',
            (string) $category->id,
            $category->name,
            'Updated approval chain category.',
            [
                'updated_name' => isset($data['name']),
                'updated_steps' => array_key_exists('steps', $data),
                'approval_chain_active' => $data['approval_chain_active'] ?? null,
                'step_count' => array_key_exists('steps', $data) ? count($data['steps']) : null,
            ],
            $request
        );

        return response()->json(['data' => $this->categoryPayload($category, app()->getLocale() === 'ar')]);
    }

    /**
     * DELETE /api/admin/approval-chains/{categoryId}
     * Delete a category and its templates. Blocked if tickets use this category.
     */
    public function destroy(Request $request, string $categoryId)
    {
        $category = TicketCategory::query()->findOrFail((int) $categoryId);

        $ticketCount = Ticket::query()
            ->where(function ($q) use ($category) {
                $q->where('category', $category->name);
                if ($category->code) {
                    $q->orWhere('category', $category->code);
                }
            })
            ->count();
        if ($ticketCount > 0) {
            return response()->json([
                'error' => "Cannot delete category '{$category->name}': {$ticketCount} ticket(s) reference it.",
            ], 409);
        }

        $category->delete(); // cascades approval templates

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'APPROVAL_CHAIN_DELETED',
            'ticket_category',
            (string) $category->id,
            $category->name,
            'Deleted approval chain category.',
            [],
            $request
        );

        return response()->json(['message' => 'Category deleted.']);
    }

    /**
     * POST /api/admin/approval-chains/{categoryId}/steps
     * Append a step to the category's chain (auto step_order).
     * Body: { department_id, label?, is_final? }
     */
    public function storeStep(Request $request, string $categoryId)
    {
        $category = TicketCategory::query()->findOrFail((int) $categoryId);

        $data = $request->validate([
            'step_type' => ['nullable', 'string', Rule::in(self::STEP_TYPES)],
            'department_id' => ['nullable', 'required_unless:step_type,student_acknowledgement', 'integer', 'exists:departments,id'],
            'approver_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'gender' => ['nullable', 'string', Rule::in(['male', 'female'])],
            'gender_mode' => ['nullable', 'string', Rule::in(self::GENDER_MODES)],
            'label' => ['nullable', 'string', 'max:255'],
            'label_ar' => Schema::hasColumn('ticket_category_approval_templates', 'label_ar')
                ? ['nullable', 'string', 'max:255']
                : ['sometimes'],
            'is_final' => ['nullable', 'boolean'],
            'requires_payment' => ['nullable', 'boolean'],
        ]);

        $this->validateStepTypes([$data]);
        if (!empty($data['department_id'])) {
            $this->validateStepApprover($data['approver_user_id'] ?? null, (int) $data['department_id']);
        }
        if (!empty($data['requires_payment'])) {
            $this->assertNoOtherPaymentStep($category->id, null);
        }

        $nextOrder = (int) TicketCategoryApprovalTemplate::query()
            ->where('category_id', $category->id)
            ->max('step_order') + 1;

        $step = TicketCategoryApprovalTemplate::query()->create([
            'category_id' => $category->id,
            'step_order' => $nextOrder,
            'department_id' => !empty($data['department_id']) ? (int) $data['department_id'] : null,
            'step_type' => $data['step_type'] ?? 'approval',
            'approver_user_id' => $data['approver_user_id'] ?? null,
            'gender_mode' => $this->resolveGenderMode($data),
            'gender' => $data['gender'] ?? null,
            'label' => $data['label'] ?? null,
            'label_ar' => Schema::hasColumn('ticket_category_approval_templates', 'label_ar')
                ? ($data['label_ar'] ?? null)
                : null,
            'is_final' => (bool) ($data['is_final'] ?? false),
            'requires_payment' => (bool) ($data['requires_payment'] ?? false),
        ]);

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'APPROVAL_CHAIN_STEP_CREATED',
            'ticket_category',
            (string) $category->id,
            $category->name,
            'Added approval chain step.',
            [
                'step_id' => (string) $step->id,
                'step_order' => (int) $step->step_order,
                'department_id' => (string) $step->department_id,
            ],
            $request
        );

        return response()->json([
            'data' => $this->stepPayload($step->load(['department', 'approver'])),
        ], 201);
    }

    /**
     * PUT /api/admin/approval-chains/{categoryId}/steps/{stepId}
     * Update a step's department, label, or is_final.
     */
    public function updateStep(Request $request, string $categoryId, string $stepId)
    {
        $category = TicketCategory::query()->findOrFail((int) $categoryId);

        $step = TicketCategoryApprovalTemplate::query()
            ->where('category_id', $category->id)
            ->findOrFail((int) $stepId);

        $data = $request->validate([
            'department_id' => ['sometimes', 'required', 'integer', 'exists:departments,id'],
            'approver_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'gender' => ['sometimes', 'nullable', 'string', Rule::in(['male', 'female'])],
            'gender_mode' => ['sometimes', 'nullable', 'string', Rule::in(self::GENDER_MODES)],
            'label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'label_ar' => Schema::hasColumn('ticket_category_approval_templates', 'label_ar')
                ? ['sometimes', 'nullable', 'string', 'max:255']
                : ['sometimes'],
            'is_final' => ['sometimes', 'boolean'],
            'requires_payment' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['department_id'])) {
            $step->department_id = (int) $data['department_id'];
        }
        if (array_key_exists('approver_user_id', $data)) {
            $step->approver_user_id = $data['approver_user_id'];
        }
        if (array_key_exists('gender', $data)) {
            $step->gender = $data['gender'];
        }
        if (array_key_exists('gender_mode', $data) || array_key_exists('gender', $data)) {
            $step->gender_mode = $this->resolveGenderMode($data);
        }
        $this->validateStepApprover($step->approver_user_id, (int) $step->department_id);
        if (array_key_exists('label', $data)) {
            $step->label = $data['label'];
        }
        if (Schema::hasColumn('ticket_category_approval_templates', 'label_ar') && array_key_exists('label_ar', $data)) {
            $step->label_ar = $data['label_ar'];
        }
        if (array_key_exists('is_final', $data)) {
            $step->is_final = (bool) $data['is_final'];
        }
        if (array_key_exists('requires_payment', $data)) {
            if ($data['requires_payment']) {
                $this->assertNoOtherPaymentStep($category->id, (int) $step->id);
            }
            $step->requires_payment = (bool) $data['requires_payment'];
        }
        $step->save();

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'APPROVAL_CHAIN_STEP_UPDATED',
            'ticket_category',
            (string) $category->id,
            $category->name,
            'Updated approval chain step.',
            [
                'step_id' => (string) $step->id,
                'step_order' => (int) $step->step_order,
                'department_id' => $step->department_id ? (string) $step->department_id : null,
            ],
            $request
        );

        return response()->json(['data' => $this->stepPayload($step->load(['department', 'approver']))]);
    }

    /**
     * DELETE /api/admin/approval-chains/{categoryId}/steps/{stepId}
     * Remove a step and re-number the remaining steps. Blocked if any existing
     * ticket approval step has already been actioned for this template step.
     */
    public function destroyStep(Request $request, string $categoryId, string $stepId)
    {
        $category = TicketCategory::query()->findOrFail((int) $categoryId);

        $step = TicketCategoryApprovalTemplate::query()
            ->where('category_id', $category->id)
            ->findOrFail((int) $stepId);

        $used = \App\Modules\Ticketing\Models\TicketApprovalStep::query()
            ->where('department_id', $step->department_id)
            ->where('step_order', $step->step_order)
            ->whereHas('ticket', function ($q) use ($category) {
                $q->where('category', $category->name);
                if ($category->code) {
                    $q->orWhere('category', $category->code);
                }
            })
            ->where('status', '!=', 'pending')
            ->exists();

        if ($used) {
            return response()->json([
                'error' => 'Cannot remove this step: tickets already actioned against it. Create a new category instead.',
            ], 409);
        }

        DB::transaction(function () use ($step, $category) {
            $step->delete();

            // Re-sequence remaining steps.
            $remaining = TicketCategoryApprovalTemplate::query()
                ->where('category_id', $category->id)
                ->orderBy('step_order')
                ->get();

            $order = 1;
            foreach ($remaining as $item) {
                if ((int) $item->step_order !== $order) {
                    $item->step_order = $order;
                    $item->save();
                }
                $order++;
            }
        });

        app(\App\Services\AuditLogService::class)->record(
            $request->user(),
            'APPROVAL_CHAIN_STEP_DELETED',
            'ticket_category',
            (string) $category->id,
            $category->name,
            'Removed approval chain step.',
            [
                'step_id' => (string) $step->id,
                'step_order' => (int) $step->step_order,
            ],
            $request
        );

        return response()->json(['message' => 'Step removed.']);
    }

    /**
     * Replace a category's entire approval chain (delete + re-insert, preserving order).
     */
    private function replaceSteps(TicketCategory $category, array $steps): void
    {
        TicketCategoryApprovalTemplate::query()
            ->where('category_id', $category->id)
            ->delete();

        $order = 1;
        foreach ($steps as $item) {
            $isAck = ($item['step_type'] ?? 'approval') === self::STEP_ACK;
            if (!$isAck) {
                $this->validateStepApprover($item['approver_user_id'] ?? null, (int) $item['department_id']);
            }
            TicketCategoryApprovalTemplate::query()->create([
                'category_id' => $category->id,
                'step_order' => $order,
                'step_type' => $isAck ? self::STEP_ACK : 'approval',
                'department_id' => $isAck ? null : (int) $item['department_id'],
                'approver_user_id' => $item['approver_user_id'] ?? null,
                'gender_mode' => $this->resolveGenderMode($item),
                'gender' => $item['gender'] ?? null,
                'label' => $item['label'] ?? null,
                'label_ar' => Schema::hasColumn('ticket_category_approval_templates', 'label_ar')
                    ? ($item['label_ar'] ?? null)
                    : null,
                'is_final' => (bool) ($item['is_final'] ?? false),
                'requires_payment' => !$isAck && (bool) ($item['requires_payment'] ?? false),
            ]);
            $order++;
        }
    }

    private function categoryPayload(TicketCategory $category, bool $isArabic = false): array
    {
        $category->load(['approvalTemplates' => fn ($q) => $q->orderBy('step_order')->with(['department', 'approver'])]);

        $nameAr = Schema::hasColumn('ticket_categories', 'name_ar')
            ? (string) ($category->name_ar ?? '')
            : '';
        $instructionEn = Schema::hasColumn('ticket_categories', 'student_instruction')
            ? (string) ($category->student_instruction ?? '')
            : '';
        $instructionAr = Schema::hasColumn('ticket_categories', 'student_instruction_ar')
            ? (string) ($category->student_instruction_ar ?? '')
            : '';
        $nameEn = (string) $category->name;

        return [
            'id' => (string) $category->id,
            'name' => $isArabic && $nameAr !== '' ? $nameAr : $nameEn,
            'nameEn' => $nameEn,
            'nameAr' => $nameAr,
            'approvalChainActive' => $category->approval_chain_active,
            'hasPeriodFields' => Schema::hasColumn('ticket_categories', 'has_period_fields')
                ? (bool) $category->has_period_fields
                : false,
            'studentInstruction' => $isArabic && $instructionAr !== '' ? $instructionAr : $instructionEn,
            'studentInstructionEn' => $instructionEn,
            'studentInstructionAr' => $instructionAr,
            'initiator' => $category->initiator ?: TicketCategory::INITIATOR_STUDENT,
            'initiatorDepartmentId' => $category->initiator_department_id ? (string) $category->initiator_department_id : null,
            'steps' => $category->approvalTemplates->map(fn ($t) => $this->stepPayload($t, $isArabic))->values(),
        ];
    }

    private function stepPayload(TicketCategoryApprovalTemplate $step, bool $isArabic = false): array
    {
        $departmentNameEn = (string) ($step->department?->name ?? '');
        $departmentNameAr = Schema::hasColumn('departments', 'name_ar')
            ? (string) ($step->department?->name_ar ?? '')
            : '';
        $labelEn = (string) ($step->label ?? '');
        $labelAr = Schema::hasColumn('ticket_category_approval_templates', 'label_ar')
            ? (string) ($step->label_ar ?? '')
            : '';

        return [
            'id' => (string) $step->id,
            'stepOrder' => (int) $step->step_order,
            'departmentId' => $step->department_id ? (string) $step->department_id : null,
            'departmentName' => $isArabic && $departmentNameAr !== '' ? $departmentNameAr : $departmentNameEn,
            'departmentNameEn' => $departmentNameEn,
            'departmentNameAr' => $departmentNameAr,
            'approverUserId' => $step->approver_user_id ? (string) $step->approver_user_id : null,
            'approverName' => $step->approver?->name,
            'genderMode' => $step->gender_mode ?? $this->resolveGenderMode(['gender' => $step->gender]),
            'gender' => $step->gender,
            'label' => $isArabic && $labelAr !== '' ? $labelAr : $labelEn,
            'labelEn' => $labelEn,
            'labelAr' => $labelAr,
            'isFinal' => (bool) $step->is_final,
            'requiresPayment' => (bool) $step->requires_payment,
            'stepType' => $step->step_type ?: 'approval',
        ];
    }

    private function resolveGenderMode(array $input): string
    {
        $mode = strtolower(trim((string) ($input['gender_mode'] ?? '')));
        if ($mode !== '' && in_array($mode, self::GENDER_MODES, true)) {
            return $mode;
        }

        $legacyGender = strtolower(trim((string) ($input['gender'] ?? '')));
        if ($legacyGender === 'female' || $legacyGender === 'male') {
            // Legacy per-step fixed gender now maps to same-as-ticket behavior.
            return 'same_as_ticket';
        }

        return 'any';
    }

    /** Acknowledgement steps are completed by the student: no payment, approver or gender rule. */
    private function validateStepTypes(array $steps): void
    {
        foreach (array_values($steps) as $i => $step) {
            if (($step['step_type'] ?? 'approval') !== self::STEP_ACK) {
                continue;
            }
            if (!empty($step['requires_payment']) || !empty($step['approver_user_id'])) {
                throw ValidationException::withMessages([
                    "steps.{$i}.step_type" => 'A student acknowledgement step cannot require payment or have an approver.',
                ]);
            }
        }
    }

    /** A chain can have at most one "requires payment confirmation" step. */
    private function validateSinglePaymentStep(array $steps): void
    {
        $count = collect($steps)->filter(fn ($step) => !empty($step['requires_payment']))->count();
        if ($count > 1) {
            throw ValidationException::withMessages([
                'steps' => 'Only one step can require payment confirmation.',
            ]);
        }
    }

    private function assertNoOtherPaymentStep(int $categoryId, ?int $exceptStepId): void
    {
        $exists = TicketCategoryApprovalTemplate::query()
            ->where('category_id', $categoryId)
            ->where('requires_payment', true)
            ->when($exceptStepId, fn ($q) => $q->where('id', '!=', $exceptStepId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'requires_payment' => 'Only one step can require payment confirmation.',
            ]);
        }
    }

    private function validateStepApprovers(array $steps): void
    {
        foreach ($steps as $step) {
            if (($step['step_type'] ?? 'approval') === self::STEP_ACK) {
                continue;
            }
            $this->validateStepApprover($step['approver_user_id'] ?? null, (int) $step['department_id']);
        }
    }

    private function validateStepApprover(?int $approverUserId, int $departmentId): void
    {
        if ($approverUserId === null) {
            return;
        }

        $approver = User::query()->findOrFail($approverUserId);
        if (!in_array($approver->role, ['staff', 'department_manager'], true)
            || (int) $approver->department_id !== $departmentId) {
            abort(422, 'The selected approver must be staff assigned to the step department.');
        }
    }
}
