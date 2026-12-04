<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Creates the first admin from ADMIN_EMAIL / ADMIN_PASSWORD in .env.
 * Does nothing when they are not set, so no default password ever ships.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');

        if (blank($email) || blank($password)) {
            $this->command?->warn('ADMIN_EMAIL / ADMIN_PASSWORD not set; no admin created.');

            return;
        }

        $admin = User::firstOrNew(['email' => $email]);
        $admin->name = $admin->name ?: 'Admin';
        $admin->password = Hash::make($password);
        $admin->role = User::ROLE_ADMIN;   // role is not mass assignable, set explicitly
        $admin->email_verified_at ??= now();
        $admin->save();
    }
}
