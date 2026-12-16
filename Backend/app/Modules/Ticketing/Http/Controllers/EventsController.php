<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Models\Event;
use App\Modules\Ticketing\Models\EventRegistration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class EventsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $isArabic = app()->getLocale() === 'ar';
        $hasAttendanceColumns = $this->hasAttendanceColumns();

        $events = $this->forUsersProgram(Event::query(), $user)
            ->where('is_published', true)
            ->where(function ($q) {
                $q->where('end_at', '>=', now())
                    ->orWhere(function ($openEnded) {
                        $openEnded->whereNull('end_at')
                            ->where('start_at', '>=', now()->subDay());
                    });
            })
            ->withCount('registrations')
            ->orderBy('start_at')
            ->limit(20)
            ->get();

        $registrationColumns = ['event_id'];
        if ($hasAttendanceColumns) {
            $registrationColumns[] = 'attendance_confirmed_at';
            $registrationColumns[] = 'credits_granted_at';
        }

        $myRegistrations = EventRegistration::query()
            ->where('user_id', $user->id)
            ->whereIn('event_id', $events->pluck('id'))
            ->get($registrationColumns)
            ->keyBy('event_id');

        return response()->json([
            'data' => $events->map(function (Event $event) use ($myRegistrations, $isArabic, $hasAttendanceColumns) {
                $registration = $myRegistrations->get($event->id);
                return $this->payload($event, $registration, $isArabic, $hasAttendanceColumns);
            })->values(),
            'meta' => [
                'attendanceTrackingReady' => $hasAttendanceColumns,
            ],
        ]);
    }

    /** Students see general events and events of their own program. */
    private function forUsersProgram($query, $user)
    {
        $programs = app(\App\Modules\Ticketing\Services\ProgramCatalog::class)->visibleProgramsFor($user);

        return $programs === null ? $query : $query->whereIn('program', $programs);
    }

    public function show(Request $request, string $id)
    {
        $isArabic = app()->getLocale() === 'ar';

        $event = $this->forUsersProgram(Event::query(), $request->user())
            ->where('is_published', true)
            ->withCount('registrations')
            ->findOrFail((int) $id);

        $registration = EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $request->user()->id)
            ->first();

        return response()->json(['data' => $this->payload($event, $registration, $isArabic, $this->hasAttendanceColumns())]);
    }

    public function join(Request $request, string $id)
    {
        $event = $this->forUsersProgram(Event::query(), $request->user())
            ->where('is_published', true)
            ->withCount('registrations')
            ->findOrFail((int) $id);

        if ($event->end_at && $event->end_at->isPast()) {
            return response()->json(['message' => 'This event has already ended.'], 422);
        }

        $user = $request->user();

        $alreadyJoined = EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->exists();

        if ($alreadyJoined) {
            return response()->json(['message' => 'You already joined this event.']);
        }

        if ($event->capacity !== null && (int) $event->registrations_count >= (int) $event->capacity) {
            return response()->json(['message' => 'This event is full.'], 422);
        }

        EventRegistration::query()->create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'joined_at' => now(),
        ]);

        $fresh = Event::query()->withCount('registrations')->findOrFail($event->id);

        return response()->json([
            'message' => 'Joined successfully.',
            'data' => $this->payload(
                $fresh,
                EventRegistration::query()
                    ->where('event_id', $fresh->id)
                    ->where('user_id', $user->id)
                    ->first(),
                app()->getLocale() === 'ar',
                $this->hasAttendanceColumns()
            ),
        ]);
    }

    public function myCredits(Request $request)
    {
        $user = $request->user();
        $isArabic = app()->getLocale() === 'ar';
        $hasAttendanceColumns = $this->hasAttendanceColumns();
        $hasCreditHoursColumn = Schema::hasColumn('events', 'credit_hours');

        if (!$hasAttendanceColumns) {
            return response()->json([
                'summary' => [
                    'totalGrantedCredits' => 0,
                    'grantedEventsCount' => 0,
                ],
                'data' => [],
                'meta' => [
                    'attendanceTrackingReady' => false,
                ],
            ]);
        }

        $rows = EventRegistration::query()
            ->with('event')
            ->where('user_id', $user->id)
            ->whereNotNull('credits_granted_at')
            ->orderByDesc('credits_granted_at')
            ->get();

        $totalCredits = $hasCreditHoursColumn
            ? $rows->sum(fn (EventRegistration $row) => (float) ($row->event?->credit_hours ?? 0))
            : 0;

        return response()->json([
            'summary' => [
                'totalGrantedCredits' => $totalCredits,
                'grantedEventsCount' => $rows->count(),
            ],
            'data' => $rows->map(function (EventRegistration $row) use ($isArabic, $hasCreditHoursColumn) {
                $event = $row->event;
                $titleEn = (string) ($event?->title ?? '');
                $titleAr = Schema::hasColumn('events', 'title_ar') ? (string) ($event?->title_ar ?? '') : '';
                return [
                    'registrationId' => (string) $row->id,
                    'eventId' => $event ? (string) $event->id : null,
                    'eventTitle' => $isArabic && $titleAr !== '' ? $titleAr : $titleEn,
                    'eventTitleEn' => $titleEn,
                    'eventTitleAr' => $titleAr,
                    'eventStartAt' => optional($event?->start_at)?->toIso8601String(),
                    'eventEndAt' => optional($event?->end_at)?->toIso8601String(),
                    'creditHours' => $hasCreditHoursColumn ? (float) ($event?->credit_hours ?? 0) : 0,
                    'joinedAt' => optional($row->joined_at)?->toIso8601String(),
                    'attendanceConfirmedAt' => optional($row->attendance_confirmed_at)?->toIso8601String(),
                    'creditsGrantedAt' => optional($row->credits_granted_at)?->toIso8601String(),
                ];
            })->values(),
            'meta' => [
                'attendanceTrackingReady' => true,
            ],
        ]);
    }

    private function payload(Event $event, ?EventRegistration $registration, bool $isArabic = false, bool $hasAttendanceColumns = false): array
    {
        $joinedCount = (int) ($event->registrations_count ?? 0);
        $seatsLeft = $event->capacity !== null ? max(0, (int) $event->capacity - $joinedCount) : null;
        $hasCreditHoursColumn = Schema::hasColumn('events', 'credit_hours');
        $titleEn = (string) $event->title;
        $titleAr = Schema::hasColumn('events', 'title_ar') ? (string) ($event->title_ar ?? '') : '';
        $summaryEn = (string) ($event->summary ?? '');
        $summaryAr = Schema::hasColumn('events', 'summary_ar') ? (string) ($event->summary_ar ?? '') : '';
        $detailsEn = (string) ($event->details ?? '');
        $detailsAr = Schema::hasColumn('events', 'details_ar') ? (string) ($event->details_ar ?? '') : '';

        return [
            'id' => (string) $event->id,
            'title' => $isArabic && $titleAr !== '' ? $titleAr : $titleEn,
            'titleEn' => $titleEn,
            'titleAr' => $titleAr,
            'slug' => $event->slug,
            'summary' => $isArabic && $summaryAr !== '' ? $summaryAr : $summaryEn,
            'summaryEn' => $summaryEn,
            'summaryAr' => $summaryAr,
            'details' => $isArabic && $detailsAr !== '' ? $detailsAr : $detailsEn,
            'detailsEn' => $detailsEn,
            'detailsAr' => $detailsAr,
            'location' => $event->location,
            'bannerImageUrl' => $event->banner_image_url,
            'startAt' => optional($event->start_at)?->toIso8601String(),
            'endAt' => optional($event->end_at)?->toIso8601String(),
            'capacity' => $event->capacity,
            'program' => $event->program ?: 'general',
            'creditHours' => $hasCreditHoursColumn ? ($event->credit_hours !== null ? (float) $event->credit_hours : null) : null,
            'joinedCount' => $joinedCount,
            'seatsLeft' => $seatsLeft,
            'joined' => $registration !== null,
            'attendanceConfirmedAt' => $hasAttendanceColumns ? optional($registration?->attendance_confirmed_at)?->toIso8601String() : null,
            'creditsGrantedAt' => $hasAttendanceColumns ? optional($registration?->credits_granted_at)?->toIso8601String() : null,
        ];
    }

    private function hasAttendanceColumns(): bool
    {
        return Schema::hasColumn('event_registrations', 'attendance_confirmed_at')
            && Schema::hasColumn('event_registrations', 'credits_granted_at');
    }
}
