<?php

use App\Modules\Ticketing\Http\Controllers\ApprovalChainsController;
use App\Modules\Ticketing\Http\Controllers\AttachmentsController;
use App\Modules\Ticketing\Http\Controllers\ApprovalsController;
use App\Modules\Ticketing\Http\Controllers\AssignmentsController;
use App\Modules\Ticketing\Http\Controllers\CommentsController;
use App\Modules\Ticketing\Http\Controllers\DashboardController;
use App\Modules\Ticketing\Http\Controllers\DepartmentsController;
use App\Modules\Ticketing\Http\Controllers\EventsController;
use App\Modules\Ticketing\Http\Controllers\NotificationsController;
use App\Modules\Ticketing\Http\Controllers\TicketsController;
use App\Modules\Ticketing\Http\Controllers\TicketStatusController;
use App\Modules\Ticketing\Http\Controllers\AdminTicketsController;
use App\Modules\Ticketing\Http\Controllers\AdminEventsController;
use App\Modules\Ticketing\Http\Controllers\AdminEventAttendanceController;
use App\Modules\Ticketing\Http\Controllers\StaffApproversController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    // Allow: student OR staff OR admin (NOT all three).
    \App\Http\Middleware\EnsureRole::class . ':student,staff,admin',
])->group(function () {

    // Departments
    Route::get('/departments', [\App\Modules\Ticketing\Http\Controllers\DepartmentsController::class, 'index']);

    // Tickets (student/staff "my tickets" + ticket CRUD endpoints)
    Route::get('/tickets', [TicketsController::class, 'index']);
    Route::get('/tickets/{id}', [TicketsController::class, 'show']);
    Route::post('/tickets', [TicketsController::class, 'store']);
    Route::post('/tickets/{id}/cancel', [TicketsController::class, 'cancel']);
    Route::post('/tickets/{id}/close', [TicketStatusController::class, 'close']);
    Route::post('/tickets/{id}/reopen', [TicketStatusController::class, 'reopen']);
    // Staff-initiated tickets (forms opened by staff about a student) and student acknowledgement.
    Route::post('/tickets/{id}/acknowledge', [\App\Modules\Ticketing\Http\Controllers\TicketFormsController::class, 'acknowledge']);
    Route::get('/admin/ticket-forms', [\App\Modules\Ticketing\Http\Controllers\TicketFormsController::class, 'forms']);
    Route::get('/admin/students', [\App\Modules\Ticketing\Http\Controllers\TicketFormsController::class, 'students']);

    // Admin tickets (all tickets with filters + ticket details)
    Route::get('/admin/tickets', [AdminTicketsController::class, 'index']);
    // Static paths must stay above /admin/tickets/{id}.
    Route::get('/admin/tickets/export', [AdminTicketsController::class, 'export']);
    Route::post('/admin/tickets/bulk/preview', [\App\Modules\Ticketing\Http\Controllers\BulkTicketsController::class, 'preview']);
    Route::post('/admin/tickets/bulk', [\App\Modules\Ticketing\Http\Controllers\BulkTicketsController::class, 'store']);
    Route::get('/admin/tickets/assignable-users', [AdminTicketsController::class, 'assignableUsers']);
    Route::get('/admin/tickets/{id}', [AdminTicketsController::class, 'show']);
    Route::get('/admin/dashboard', [DashboardController::class, 'adminOverview']);

    // Comments
    Route::post('/tickets/{id}/comments', [CommentsController::class, 'store']);

    // Approval actions
    Route::post('/tickets/bulk-approve', [\App\Modules\Ticketing\Http\Controllers\BulkTicketsController::class, 'approve']);
    Route::post('/tickets/{id}/approve', [ApprovalsController::class, 'approve']);
    Route::post('/tickets/{id}/reject', [ApprovalsController::class, 'reject']);
    Route::post('/tickets/{ticket}/escalate', [ApprovalsController::class, 'escalate']);
    Route::patch('/tickets/{ticket}/payment', [ApprovalsController::class, 'confirmPayment']);
    Route::delete('/tickets/{ticket}/payment', [ApprovalsController::class, 'revertPayment']);
    // Add files (e.g. a payment receipt) to an existing ticket.
    Route::post('/tickets/{id}/attachments', [AttachmentsController::class, 'store']);

    // Assignment
    Route::post('/tickets/{id}/assign', [AssignmentsController::class, 'assign']);

    // Attachments
    Route::get('/attachments/{attachmentId}/download', [AttachmentsController::class, 'download']);

    // Dashboard
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

    // Notifications
    Route::get('/notifications', [NotificationsController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationsController::class, 'unreadCount']);
    Route::post('/notifications/{id}/read', [NotificationsController::class, 'markRead']);
    Route::post('/notifications/read-all', [NotificationsController::class, 'markAllRead']);

    // Student/staff event announcements
    Route::get('/events', [EventsController::class, 'index']);
    Route::get('/events/my-credits', [EventsController::class, 'myCredits']);
    Route::get('/events/{id}', [EventsController::class, 'show']);
    Route::post('/events/{id}/join', [EventsController::class, 'join']);

    // ────────────────────────────────────────────────────────────────────────
    // Management of approval chains, departments, staff and events.
    // Gated by permission (not by the literal "admin" role) so custom roles work; the
    // permissions match what the admin UI requires for the corresponding pages.
    // ────────────────────────────────────────────────────────────────────────
    Route::middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.departments.view')->group(function () {

        // Approval chains (service categories + their ordered department steps)
        Route::get('/admin/approval-chains', [ApprovalChainsController::class, 'index']);
        Route::get('/admin/approval-chains/{categoryId}', [ApprovalChainsController::class, 'show']);
        Route::post('/admin/approval-chains', [ApprovalChainsController::class, 'store']);
        Route::put('/admin/approval-chains/{categoryId}', [ApprovalChainsController::class, 'update']);
        Route::delete('/admin/approval-chains/{categoryId}', [ApprovalChainsController::class, 'destroy']);

        // Approval chain steps
        Route::post('/admin/approval-chains/{categoryId}/steps', [ApprovalChainsController::class, 'storeStep']);
        Route::put('/admin/approval-chains/{categoryId}/steps/{stepId}', [ApprovalChainsController::class, 'updateStep']);
        Route::delete('/admin/approval-chains/{categoryId}/steps/{stepId}', [ApprovalChainsController::class, 'destroyStep']);

        // Departments
        Route::get('/admin/departments', [DepartmentsController::class, 'adminIndex']);
        Route::post('/admin/departments', [DepartmentsController::class, 'store']);
        Route::put('/admin/departments/{id}', [DepartmentsController::class, 'update']);
        Route::delete('/admin/departments/{id}', [DepartmentsController::class, 'destroy']);

        // Staff / approvers
        Route::get('/admin/approval-staff', [StaffApproversController::class, 'index']);
        Route::put('/admin/users/{id}/department', [StaffApproversController::class, 'updateDepartment']);
    });

    // Events
    Route::middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.events.manage')->group(function () {
        Route::get('/admin/events', [AdminEventsController::class, 'index']);
        Route::get('/admin/events/{id}', [AdminEventsController::class, 'show']);
        Route::post('/admin/events', [AdminEventsController::class, 'store']);
        Route::post('/admin/events/upload-banner', [AdminEventsController::class, 'uploadBanner']);
        Route::put('/admin/events/{id}', [AdminEventsController::class, 'update']);
        Route::delete('/admin/events/{id}', [AdminEventsController::class, 'destroy']);

        Route::get('/admin/events-attendance', [AdminEventAttendanceController::class, 'index']);
        Route::get('/admin/events/{id}/attendees', [AdminEventAttendanceController::class, 'attendees']);
        Route::post('/admin/events/{eventId}/attendees/{registrationId}/confirm-attendance', [AdminEventAttendanceController::class, 'confirmAttendance']);
    });
});
