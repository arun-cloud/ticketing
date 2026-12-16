<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * LOCAL DEVELOPMENT ONLY. Creates one admin and one student login so the
 * admin panel and the student portal can be tried right after a fresh seed.
 *
 *   php artisan db:seed --class=LocalDemoUsersSeeder
 *
 * Refuses to run when APP_ENV=production.
 */
class LocalDemoUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('LocalDemoUsersSeeder is for local development only.');

            return;
        }

        $accounts = [
            ['email' => 'admin@example.com', 'name' => 'Local Admin', 'role' => 'admin'],
            ['email' => 'student@example.com', 'name' => 'Local Student', 'role' => 'student'],
        ];

        foreach ($accounts as $a) {
            $user = User::query()->updateOrCreate(
                ['email' => $a['email']],
                [
                    'name' => $a['name'],
                    'role' => $a['role'],
                    'status' => 'active',
                    'password' => Hash::make('password'),
                    'email_verified_at' => now(),
                ]
            );

            $role = Role::query()->where('name', $a['role'])->first();
            if ($role) {
                $user->roles()->syncWithoutDetaching([$role->id]);
            }

            $this->command?->info("{$a['email']} / password ({$a['role']})");
        }
    }
}
