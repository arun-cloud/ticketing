<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\RegistrationRequest;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Ticketing\Models\TicketCategory;
use App\Modules\Ticketing\Models\TicketEvent;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class RegistrationRequestSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()->where('email', 'test@example.com')->first();

        if (!$student) {
            $student = User::factory()->create([
                'name' => 'Test Student',
                'email' => 'test@example.com',
            ]);
        }

        // ensure some enrollment exists (best-effort)
        $course = Course::query()->where('code', 'MED-305')->first();
        if (!$course) {
            return;
        }

        Enrollment::query()->firstOrCreate([
            'student_id' => (int) $student->id,
            'course_id' => (int) $course->id,
        ], [
            'status' => 'enrolled',
            'enrolled_at' => Carbon::now(),
            'dropped_at' => null,
        ]);

        $category = TicketCategory::query()->where('name', 'registration')->first();
        if (!$category) {
            return;
        }

        DB::transaction(function () use ($student, $course, $category) {
            // if already seeded, skip (match by created_by + category + course)
            $existingTicket = Ticket::query()
                ->where('created_by', (int) $student->id)
                ->where('category', (string) $category->name)
                ->whereHas('registrationRequest', function ($q) use ($course) {
                    $q->where('course_id', (int) $course->id);
                })
                ->first();

            if ($existingTicket) {
                return;
            }

            $ticket = Ticket::query()->create([
                'ticket_number' => 'TKT-2024-0003',
                'title' => 'Registration request: ' . (string) $course->title,
                'description' => 'Sample registration request (seed)',
                'category' => (string) $category->name,
                'status' => 'pending',
                'priority' => 'medium',
                'department_id' => $course->department_id ? (int) $course->department_id : null,
                'created_by' => (int) $student->id,
                'assigned_to' => null,
                'due_date' => null,
            ]);

            RegistrationRequest::query()->create([
                'ticket_id' => (int) $ticket->id,
                'course_id' => (int) $course->id,
                'swap_with_course_id' => null,
                'action' => 'add',
            ]);

            TicketEvent::query()->create([
                'ticket_id' => (int) $ticket->id,
                'actor_user_id' => (int) $student->id,
                'event_type' => 'registration_requested',
                'metadata' => json_encode([
                    'action' => 'add',
                    'course_id' => (int) $course->id,
                    'swap_with_course_id' => null,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        });
    }
}
