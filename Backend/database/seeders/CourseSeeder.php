<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Modules\Ticketing\Models\Department;
use Illuminate\Database\Seeder;

class CourseSeeder extends Seeder
{
    public function run(): void
    {
        $medCourses = [
            [
                'code' => 'MED-301',
                'title' => 'Anatomy & Physiology III',
                'credits' => 3,
                'schedule_days' => ['Sun', 'Tue'],
                'start_time' => '09:00',
                'end_time' => '10:30',
                'department_name' => 'Registration',
            ],
            [
                'code' => 'MED-305',
                'title' => 'Clinical Practice III',
                'credits' => 4,
                'schedule_days' => ['Mon', 'Wed'],
                'start_time' => '11:00',
                'end_time' => '13:00',
                'department_name' => 'Academic Affairs',
            ],
            [
                'code' => 'MED-310',
                'title' => 'Medical Ethics',
                'credits' => 2,
                'schedule_days' => ['Thu'],
                'start_time' => '14:00',
                'end_time' => '16:00',
                'department_name' => 'Academic Affairs',
            ],
            [
                'code' => 'MED-315',
                'title' => 'Pathology I',
                'credits' => 3,
                'schedule_days' => ['Sun', 'Tue'],
                'start_time' => '13:00',
                'end_time' => '14:30',
                'department_name' => 'Academic Affairs',
            ],
        ];

        foreach ($medCourses as $row) {
            $department = Department::query()
                ->where('name', $row['department_name'])
                ->firstOrFail();

            Course::query()->updateOrCreate(
                ['code' => $row['code']],
                [
                    // instructor may be null on purpose for seeded offerings
                    'instructor_id' => null,
                    'department_id' => (int) $department->id,

                    'title' => $row['title'],
                    'credits' => (int) $row['credits'],
                    'schedule_days' => json_encode($row['schedule_days']),
                    'start_time' => $row['start_time'],
                    'end_time' => $row['end_time'],
                    'capacity' => 50,
                    'is_active' => true,
                ]
            );
        }
    }
}
