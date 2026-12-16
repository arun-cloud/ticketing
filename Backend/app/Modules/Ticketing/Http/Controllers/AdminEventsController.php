<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ticketing\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminEventsController extends Controller
{
    public function index(Request $request)
    {
        $isArabic = app()->getLocale() === 'ar';

        $query = Event::query()->withCount('registrations');

        if (in_array($request->query('program'), \App\Modules\Ticketing\Services\ProgramCatalog::ALL, true)) {
            $query->where('program', $request->query('program'));
        }

        if ($request->filled('q')) {
            $q = (string) $request->query('q');
            $query->where(function ($w) use ($q) {
                $w->where('title', 'like', "%{$q}%")
                    ->when(Schema::hasColumn('events', 'title_ar'), fn ($q2) => $q2->orWhere('title_ar', 'like', "%{$q}%"))
                    ->orWhere('summary', 'like', "%{$q}%")
                    ->when(Schema::hasColumn('events', 'summary_ar'), fn ($q2) => $q2->orWhere('summary_ar', 'like', "%{$q}%"))
                    ->orWhere('location', 'like', "%{$q}%");
            });
        }

        $pageSize = max(1, (int) $request->query('pageSize', 20));
        $events = $query->orderByDesc('start_at')->paginate($pageSize);

        return response()->json([
            'data' => $events->map(fn (Event $e) => $this->payload($e, $isArabic))->values(),
            'meta' => [
                'total' => $events->total(),
                'currentPage' => $events->currentPage(),
                'pageSize' => $pageSize,
            ],
        ]);
    }

    public function show(string $id)
    {
        $isArabic = app()->getLocale() === 'ar';
        $event = Event::query()->withCount('registrations')->findOrFail((int) $id);

        return response()->json(['data' => $this->payload($event, $isArabic)]);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);

        $event = Event::query()->create([
            ...$data,
            'slug' => $this->uniqueSlug((string) $data['title']),
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json(['data' => $this->payload($event->fresh()->loadCount('registrations'), app()->getLocale() === 'ar')], 201);
    }

    public function update(Request $request, string $id)
    {
        $event = Event::query()->findOrFail((int) $id);
        $data = $this->validateData($request, true);

        if (array_key_exists('title', $data) && (string) $data['title'] !== (string) $event->title) {
            $data['slug'] = $this->uniqueSlug((string) $data['title'], $event->id);
        }

        $data['updated_by'] = $request->user()?->id;
        $event->update($data);

        return response()->json(['data' => $this->payload($event->fresh()->loadCount('registrations'), app()->getLocale() === 'ar')]);
    }

    public function destroy(string $id)
    {
        $event = Event::query()->findOrFail((int) $id);
        $event->delete();

        return response()->json(['message' => 'Event deleted.']);
    }

    public function uploadBanner(Request $request)
    {
        $data = $request->validate([
            'banner' => ['required', 'file', 'image', 'max:5120'],
        ]);

        $disk = env('EVENTS_BANNER_DISK', 's3');

        if (!array_key_exists($disk, config('filesystems.disks', []))) {
            return response()->json([
                'message' => "Upload disk '{$disk}' is not configured.",
            ], 500);
        }

        $path = Storage::disk($disk)->putFile(
            'events/banners/' . now()->format('Y/m'),
            $data['banner']
        );

        if (!is_string($path) || trim($path) === '') {
            return response()->json([
                'message' => 'Failed to upload banner image to storage disk.',
            ], 500);
        }

        try {
            $url = Storage::disk($disk)->url($path);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Banner uploaded but URL generation failed. Check S3 disk URL configuration.',
                'path' => $path,
                'disk' => $disk,
            ], 500);
        }

        return response()->json([
            'data' => [
                'path' => $path,
                'url' => $url,
                'disk' => $disk,
            ],
        ], 201);
    }

    private function validateData(Request $request, bool $isUpdate = false): array
    {
        $required = $isUpdate ? 'sometimes' : 'required';
        $hasCreditHoursColumn = Schema::hasColumn('events', 'credit_hours');

        if ($request->has('creditHours') && !$request->has('credit_hours')) {
            $request->merge(['credit_hours' => $request->input('creditHours')]);
        }

        if (!$hasCreditHoursColumn && $request->has('credit_hours')) {
            throw new HttpResponseException(response()->json([
                'message' => 'The credit_hours column is missing from events table. Run database migrations first.',
                'error_code' => 'EVENTS_SCHEMA_NOT_READY',
            ], 409));
        }

        $rules = [
            'title' => [$required, 'string', 'max:255'],
            'title_ar' => Schema::hasColumn('events', 'title_ar')
                ? ['sometimes', 'nullable', 'string', 'max:255']
                : ['sometimes'],
            'summary' => ['nullable', 'string', 'max:500'],
            'summary_ar' => Schema::hasColumn('events', 'summary_ar')
                ? ['sometimes', 'nullable', 'string', 'max:500']
                : ['sometimes'],
            'details' => ['nullable', 'string'],
            'details_ar' => Schema::hasColumn('events', 'details_ar')
                ? ['sometimes', 'nullable', 'string']
                : ['sometimes'],
            'location' => ['nullable', 'string', 'max:255'],
            'banner_image_url' => ['nullable', 'url', 'max:2048'],
            'start_at' => [$required, 'date'],
            'end_at' => ['nullable', 'date', 'after_or_equal:start_at'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'program' => ['sometimes', 'nullable', 'string', \Illuminate\Validation\Rule::in(\App\Modules\Ticketing\Services\ProgramCatalog::ALL)],
            'is_published' => ['nullable', 'boolean'],
        ];

        if ($hasCreditHoursColumn) {
            $rules['credit_hours'] = ['nullable', 'numeric', 'min:0', 'max:100'];
        }

        $data = $request->validate($rules);

        if (array_key_exists('program', $data)) {
            $data['program'] = $data['program'] ?: \App\Modules\Ticketing\Services\ProgramCatalog::GENERAL;
        }

        return $data;
    }

    private function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'event';
        }

        $slug = $base;
        $counter = 1;

        while (
            Event::query()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $counter++;
            $slug = $base . '-' . $counter;
        }

        return $slug;
    }

    private function payload(Event $event, bool $isArabic = false): array
    {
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
            'creditHours' => $event->credit_hours !== null ? (float) $event->credit_hours : null,
            'joinedCount' => (int) ($event->registrations_count ?? 0),
            'isPublished' => (bool) $event->is_published,
            'createdAt' => optional($event->created_at)?->toIso8601String(),
            'updatedAt' => optional($event->updated_at)?->toIso8601String(),
        ];
    }
}
