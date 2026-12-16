<?php

namespace App\Modules\Registration\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketCategory;
use Illuminate\Http\Request;

class RegistrationController extends Controller
{
    public function __construct()
    {
        \App\Support\RuntimeGuard::ensure();
    }

    /**
     * GET /api/registration
     *
     * Returns:
     * - enrollments: current enrollment list for the authenticated student
    * - requests: open registration request tickets (ticket category = "registration")
    * - pendingCount: count of open requests (legacy field name kept for frontend compatibility)
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $category = TicketCategory::query()
            ->where('name', 'registration')
            ->first();

        if (!$category) {
            return response()->json([
                'data' => [
                    'enrollments' => [],
                    'requests' => [],
                    'pendingCount' => 0,
                ],
            ]);
        }

        // enrollments list for student
        $enrollments = Enrollment::query()
            ->where('student_id', (int) $user->id)
            ->with('courseCatalog')
            ->get()
            ->map(function (Enrollment $e) {
                return [
                    'course_id' => (int) $e->course_id,
                    'course' => $e->courseCatalog ? [
                        'id' => (int) $e->courseCatalog->id,
                        'code' => (string) $e->courseCatalog->code,
                        'title' => (string) $e->courseCatalog->title,
                        'credit_hours' => $e->courseCatalog->credit_hours !== null
                            ? (int) $e->courseCatalog->credit_hours
                            : null,
                    ] : null,
                    'status' => (string) ($e->status ?? 'enrolled'),
                    'enrolled_at' => $e->enrolled_at ? $e->enrolled_at->toISOString() : null,
                    'dropped_at' => $e->dropped_at ? $e->dropped_at->toISOString() : null,
                ];
            });

        // open registration requests
        $requestsQuery = Ticket::query()
            ->where('category', (string) $category->name) // tickets store category as string
            ->where('created_by', (int) $user->id)
            ->where('status', 'open')
            ->with(['registrationRequest.courseCatalog', 'registrationRequest.swapWithCourseCatalog'])
            ->latest('created_at');

        $requests = $requestsQuery->get()->map(function (Ticket $t) {
            return [
                'id' => (string) $t->id,
                'ticket_number' => (string) $t->ticket_number,
                'title' => (string) ($t->title ?? ''),
                'status' => (string) ($t->status ?? ''),
                'priority' => (string) ($t->priority ?? ''),
                'created_at' => $t->created_at ? $t->created_at->toISOString() : null,

                // registration_request specific fields
                'registration_request' => $t->registrationRequest ? [
                    'action' => (string) $t->registrationRequest->action,
                    'course_id' => (int) ($t->registrationRequest->course_id ?? 0),
                    'course' => $t->registrationRequest->courseCatalog ? [
                        'id' => (int) $t->registrationRequest->courseCatalog->id,
                        'code' => (string) $t->registrationRequest->courseCatalog->code,
                        'title' => (string) $t->registrationRequest->courseCatalog->title,
                    ] : null,
                    'swap_with_course_id' => $t->registrationRequest->swap_with_course_id,
                    'swap_with_course' => $t->registrationRequest->swapWithCourseCatalog ? [
                        'id' => (int) $t->registrationRequest->swapWithCourseCatalog->id,
                        'code' => (string) $t->registrationRequest->swapWithCourseCatalog->code,
                        'title' => (string) $t->registrationRequest->swapWithCourseCatalog->title,
                    ] : null,
                ] : null,
            ];
        });

        $pendingCount = $requestsQuery->count();

        return response()->json([
            'data' => [
                'enrollments' => $enrollments,
                'requests' => $requests,
                'pendingCount' => $pendingCount,
            ],
        ]);
    }
}
