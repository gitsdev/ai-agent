<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([RolesAndPermissionsSeeder::class, ReferenceDataSeeder::class, AiSeeder::class]);

        // Initial administrator. Set ADMIN_EMAIL / ADMIN_PASSWORD in .env before seeding;
        // if no password is given a random one is generated and printed once.
        $email = env('ADMIN_EMAIL', 'admin@example.com');

        if (! User::where('email', $email)->exists()) {
            $password = env('ADMIN_PASSWORD') ?: Str::password(16);

            $admin = User::create([
                'name' => env('ADMIN_NAME', 'Administrator'),
                'email' => $email,
                'password' => $password,
                'is_active' => true,
            ]);
            $admin->forceFill(['email_verified_at' => now()])->save();
            $admin->assignRole(Role::Admin->value);

            if (! env('ADMIN_PASSWORD')) {
                $this->command?->warn("Admin created: {$email} / {$password}  (change it after first login)");
            }
        }
    }
}
