<?php

namespace Workbench\Database\Seeders;

use Illuminate\Database\Seeder;
use Workbench\App\Models\Submission;
use Workbench\App\Models\User;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(['id' => 'admin-1'], [
            'name' => 'Admin Satu',
            'email' => 'admin@example.test',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        User::updateOrCreate(['id' => 'staff-1'], [
            'name' => 'Staff Satu',
            'email' => 'staff1@example.test',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        User::updateOrCreate(['id' => 'staff-2'], [
            'name' => 'Staff Dua',
            'email' => 'staff2@example.test',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        User::updateOrCreate(['id' => 'bot-1'], [
            'name' => 'MCN Bot Account',
            'email' => 'bot@example.test',
            'password' => bcrypt('password'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        Submission::updateOrCreate(['code' => 'KJ-2026-001'], [
            'user_id' => 'staff-1',
            'title' => 'Pengajuan Cuti Staff 1',
            'status' => 'approved',
        ]);

        Submission::updateOrCreate(['code' => 'KJ-2026-002'], [
            'user_id' => 'staff-2',
            'title' => 'Pengajuan Reimburse Staff 2',
            'status' => 'pending',
        ]);
    }
}
