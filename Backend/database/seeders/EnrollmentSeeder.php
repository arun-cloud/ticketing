<?php

namespace Database\Seeders;

use App\Models\Enrollment;
use App\Models\User;
use App\Models\Course;
use Illuminate\Database\Seeder;

class EnrollmentSeeder extends Seeder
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

        $courses = Course::query()->whereIn('code', ['MED-301', 'MED-305', 'MED-310'])->get();

        foreach ($courses as $course) {
            Enrollment::query()->firstOrCreate(
                [
                    'student_id' => (int) $student->id,
                    'course_id' => (int) $course->id,
                ],
                [
                    'status' => 'enrolled',
                    'enrolled_at' => now(),
                    'dropped_at' => null,
                ]
            );
        }
    }
}
