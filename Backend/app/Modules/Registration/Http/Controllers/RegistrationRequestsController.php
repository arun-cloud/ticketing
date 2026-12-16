<?php

namespace App\Modules\Registration\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CourseCatalog;
use App\Models\RegistrationRequest;
use App\Modules\Ticketing\Models\Department;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketAttachment;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketEvent;
use App\Modules\Ticketing\Services\TicketApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class RegistrationRequestsController extends Controller
{
    /**
     * POST /api/registration/requests
     */
    public function store(Request $request)
    {
        $user = $request->user();

        // Keep API contract stable for frontend: accept course_id keys.
        $payload = $request->all();
        if (!array_key_exists('course_id', $payload) && array_key_exists('course_catalog_id', $payload)) {
            $payload['course_id'] = $payload['course_catalog_id'];
        }
        if (!array_key_exists('swap_with_course_id', $payload) && array_key_exists('swap_with_course_catalog_id', $payload)) {
            $payload['swap_with_course_id'] = $payload['swap_with_course_catalog_id'];
        }

        $validator = Validator::make($payload, [
            'action' => ['required', 'string', 'in:add,drop,swap'],
            'course_id' => ['required', 'integer', 'exists:course_catalog,id'],
            'swap_with_course_id' => ['nullable', 'integer', 'exists:course_catalog,id'],
            // Students don't choose a priority; registration requests start as "medium".
            'priority' => ['sometimes', 'nullable', 'string'],
            'description' => ['required', 'string', 'min:3'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
        ]);
        $data = $validator->validate();

        // If swap action: swap_with_course_id is required
        if ($data['action'] === 'swap') {
            if (empty($data['swap_with_course_id'])) {
                return response()->json([
                    'message' => 'swap_with_course_id is required for swap action.',
                ], 422);
            }
        }

        // Non-swap actions: ensure swap_with_course_id is null
        if ($data['action'] !== 'swap') {
            $data['swap_with_course_id'] = null;
        }

        $category = TicketCategory::query()->where('name', 'registration')->first();
        if (!$category) {
            return response()->json(['message' => 'Registration ticket category not configured.'], 500);
        }

        $ticketNumber = 'TCK-' . strtoupper(Str::random(10));

        $priority = 'medium';

        $departmentId = $this->resolveDepartmentId((int) $data['course_id']);
        if ($departmentId === null) {
            return response()->json([
                'message' => 'Registration department not configured.',
            ], 500);
        }

        $requestFiles = $request->file('attachments', []);

        $created = DB::transaction(function () use ($user, $data, $category, $ticketNumber, $priority, $departmentId, $requestFiles) {
            // Create registration tickets as "open" to match normal ticket flow.
            $ticket = Ticket::query()->create([
                'ticket_number' => $ticketNumber,
                'title' => $this->generateTitle($data['action'], (int) $data['course_id']),
                'description' => (string) $data['description'],
                'category' => (string) $category->name,
                'status' => 'open',
                'priority' => $priority,
                'department_id' => $departmentId,
                'created_by' => (int) $user->id,
                'assigned_to' => null,
                'due_date' => null,
            ]);

            // Materialize the category's approval chain into real approval steps.
            app(TicketApprovalService::class)->materializeSteps($ticket);

            $regRequest = RegistrationRequest::query()->create([
                'ticket_id' => (int) $ticket->id,
                'course_id' => (int) $data['course_id'],
                'swap_with_course_id' => $data['swap_with_course_id'] ? (int) $data['swap_with_course_id'] : null,
                'action' => (string) $data['action'],
            ]);

            // Create a ticket event for audit trail
            // We mirror existing ticket_events table expectations
            TicketEvent::query()->create([
                'ticket_id' => (int) $ticket->id,
                'actor_user_id' => (int) $user->id,
                'event_type' => 'registration_requested',
                'metadata' => json_encode([
                    'action' => $data['action'],
                    'course_id' => (int) $data['course_id'],
                    'swap_with_course_id' => $regRequest->swap_with_course_id,
                ], JSON_UNESCAPED_UNICODE),
            ]);

            // Store attachments using the same ticketing storage scheme.
            $disk = 's3';
            foreach ($requestFiles as $uploadedFile) {
                /** @var \Illuminate\Http\UploadedFile $uploadedFile */
                $storagePath = $uploadedFile->store('tickets/' . $ticket->id, ['disk' => $disk]);
                if ($storagePath === false) {
                    continue;
                }

                TicketAttachment::query()->create([
                    'ticket_id' => (int) $ticket->id,
                    'original_name' => (string) $uploadedFile->getClientOriginalName(),
                    'mime_type' => (string) ($uploadedFile->getMimeType() ?? ''),
                    'size' => (int) ($uploadedFile->getSize() ?? 0),
                    'storage_disk' => $disk,
                    'storage_path' => $storagePath,
                ]);
            }

            return $ticket->load([
                'attachments',
                'registrationRequest.courseCatalog',
                'registrationRequest.swapWithCourseCatalog',
            ]);
        });

        $ticket = $created;

        app(\App\Services\AuditLogService::class)->record(
            $user,
            'TICKET_CREATED',
            'ticket',
            (string) $ticket->id,
            (string) $ticket->ticket_number,
            'Registration ticket created.',
            [
                'category' => (string) $ticket->category,
                'priority' => (string) $ticket->priority,
                'status' => (string) $ticket->status,
                'action' => (string) ($ticket->registrationRequest?->action ?? $data['action']),
            ],
            $request
        );

        $course = $ticket->registrationRequest?->course;

        return response()->json([
            'ticket_number' => (string) $ticket->ticket_number,
            'status' => (string) $ticket->status,
            'action' => (string) ($ticket->registrationRequest?->action ?? $data['action']),
            'course_id' => (int) ($ticket->registrationRequest?->course_id ?? $data['course_id']),
            'swap_with_course_id' => $ticket->registrationRequest?->swap_with_course_id,
            'course' => $course ? [
                'code' => (string) $course->code,
                'title' => (string) $course->title,
            ] : null,
            'created_at' => $ticket->created_at?->toISOString(),
        ], 201);
    }

    private function generateTitle(string $action, int $courseCatalogId): string
    {
        // Server-generated (frontend must not request title)
        $course = CourseCatalog::query()->find($courseCatalogId);
        $courseTitle = $course?->title ? (string) $course->title : 'Course';

        return match ($action) {
            'add' => "Add request: {$courseTitle}",
            'drop' => "Drop request: {$courseTitle}",
            'swap' => "Swap request: {$courseTitle}",
            default => "Registration request: {$courseTitle}",
        };
    }

    private function resolveDepartmentId(int $courseCatalogId): ?int
    {
        $registrationDepartment = Department::query()
            ->whereRaw('LOWER(name) = ?', ['registration'])
            ->first(['id']);

        if ($registrationDepartment) {
            return (int) $registrationDepartment->id;
        }

        $fallbackDepartment = Department::query()->orderBy('id')->first(['id']);

        return $fallbackDepartment ? (int) $fallbackDepartment->id : null;
    }
}
