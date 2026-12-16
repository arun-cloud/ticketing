<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Models\Event;
use App\Modules\Ticketing\Models\EventRegistration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AdminEventAttendanceController extends Controller
{
    public function index(Request $request)
    {
        $isArabic = app()->getLocale() === 'ar';
        $hasAttendanceColumns = $this->hasAttendanceColumns();

        $query = Event::query()->withCount('registrations');

        $onlyCompleted = !filter_var($request->query('include_upcoming', false), FILTER_VALIDATE_BOOL);
        if ($onlyCompleted) {
            $query->where(function ($q) {
                $q->whereNotNull('end_at')->where('end_at', '<=', now())
                    ->orWhere(function ($openEnded) {
                        $openEnded->whereNull('end_at')->where('start_at', '<=', now());
                    });
            });
        }

        if ($request->filled('q')) {
            $q = (string) $request->query('q');
            $query->where(function ($w) use ($q) {
                $w->where('title', 'like', "%{$q}%")
                    ->orWhere('title_ar', 'like', "%{$q}%")
                    ->orWhere('location', 'like', "%{$q}%");
            });
        }

        $events = $query
            ->orderByDesc('start_at')
            ->limit(100)
            ->get();

        $eventIds = $events->pluck('id');

        $confirmedCounts = collect();
        if ($hasAttendanceColumns && $eventIds->isNotEmpty()) {
            $confirmedCounts = EventRegistration::query()
                ->selectRaw('event_id, count(*) as total')
                ->whereIn('event_id', $eventIds)
                ->whereNotNull('attendance_confirmed_at')
                ->groupBy('event_id')
                ->pluck('total', 'event_id');
        }

        return response()->json([
            'data' => $events->map(function (Event $event) use ($isArabic, $confirmedCounts) {
                $titleEn = (string) $event->title;
                $titleAr = (string) ($event->title_ar ?? '');
                return [
                    'id' => (string) $event->id,
                    'title' => $isArabic && $titleAr !== '' ? $titleAr : $titleEn,
                    'titleEn' => $titleEn,
                    'titleAr' => $titleAr,
                    'startAt' => optional($event->start_at)?->toIso8601String(),
                    'endAt' => optional($event->end_at)?->toIso8601String(),
                    'creditHours' => $event->credit_hours !== null ? (float) $event->credit_hours : null,
                    'joinedCount' => (int) ($event->registrations_count ?? 0),
                    'attendanceConfirmedCount' => (int) ($confirmedCounts[$event->id] ?? 0),
                ];
            })->values(),
            'meta' => [
                'attendanceTrackingReady' => $hasAttendanceColumns,
            ],
        ]);
    }

    public function attendees(Request $request, string $eventId)
    {
        $event = Event::query()->findOrFail((int) $eventId);
        $hasAttendanceColumns = $this->hasAttendanceColumns();

        $rows = EventRegistration::query()
            ->with(['user', 'attendanceConfirmer'])
            ->where('event_id', $event->id)
            ->orderBy('joined_at')
            ->get();

        return response()->json([
            'data' => $rows->map(function (EventRegistration $registration) use ($event, $hasAttendanceColumns) {
                return [
                    'id' => (string) $registration->id,
                    'userId' => (string) $registration->user_id,
                    'studentName' => (string) ($registration->user?->name ?? 'Unknown'),
                    'studentEmail' => (string) ($registration->user?->email ?? ''),
                    'studentId' => $registration->user?->student_id,
                    'joinedAt' => optional($registration->joined_at)?->toIso8601String(),
                    'attendanceConfirmedAt' => $hasAttendanceColumns ? optional($registration->attendance_confirmed_at)?->toIso8601String() : null,
                    'attendanceConfirmedBy' => $hasAttendanceColumns ? $registration->attendanceConfirmer?->name : null,
                    'creditsGrantedAt' => $hasAttendanceColumns ? optional($registration->credits_granted_at)?->toIso8601String() : null,
                    'creditHoursGranted' => $hasAttendanceColumns && $registration->credits_granted_at ? (float) ($event->credit_hours ?? 0) : 0.0,
                ];
            })->values(),
            'meta' => [
                'attendanceTrackingReady' => $hasAttendanceColumns,
            ],
        ]);
    }

    public function confirmAttendance(Request $request, string $eventId, string $registrationId)
    {
        $event = Event::query()->findOrFail((int) $eventId);

        if (!$this->hasAttendanceColumns()) {
            return response()->json([
                'message' => 'Attendance tracking columns are missing. Please run database migrations.',
                'error_code' => 'ATTENDANCE_SCHEMA_NOT_READY',
            ], 409);
        }

        if (!$this->eventHasEnded($event)) {
            return response()->json([
                'message' => 'Attendance can only be confirmed after event completion.',
            ], 422);
        }

        if ($event->credit_hours === null || (float) $event->credit_hours <= 0) {
            return response()->json([
                'message' => 'Set credit hours for this event before confirming attendance.',
            ], 422);
        }

        $registration = EventRegistration::query()
            ->where('event_id', $event->id)
            ->findOrFail((int) $registrationId);

        $data = $request->validate([
            'attended' => ['required', 'boolean'],
        ]);

        if ((bool) $data['attended']) {
            $registration->attendance_confirmed_at = now();
            $registration->attendance_confirmed_by = $request->user()?->id;
            $registration->credits_granted_at = now();
        } else {
            $registration->attendance_confirmed_at = null;
            $registration->attendance_confirmed_by = null;
            $registration->credits_granted_at = null;
        }

        $registration->save();
        $registration->load(['user', 'attendanceConfirmer']);

        return response()->json([
            'data' => [
                'id' => (string) $registration->id,
                'userId' => (string) $registration->user_id,
                'studentName' => (string) ($registration->user?->name ?? 'Unknown'),
                'studentEmail' => (string) ($registration->user?->email ?? ''),
                'studentId' => $registration->user?->student_id,
                'joinedAt' => optional($registration->joined_at)?->toIso8601String(),
                'attendanceConfirmedAt' => optional($registration->attendance_confirmed_at)?->toIso8601String(),
                'attendanceConfirmedBy' => $registration->attendanceConfirmer?->name,
                'creditsGrantedAt' => optional($registration->credits_granted_at)?->toIso8601String(),
                'creditHoursGranted' => $registration->credits_granted_at ? (float) ($event->credit_hours ?? 0) : 0.0,
            ],
        ]);
    }

    private function eventHasEnded(Event $event): bool
    {
        if ($event->end_at !== null) {
            return $event->end_at->isPast();
        }

        return $event->start_at !== null && $event->start_at->isPast();
    }

    private function hasAttendanceColumns(): bool
    {
        return Schema::hasColumn('event_registrations', 'attendance_confirmed_at')
            && Schema::hasColumn('event_registrations', 'attendance_confirmed_by')
            && Schema::hasColumn('event_registrations', 'credits_granted_at');
    }
}
