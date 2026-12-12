<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $passwordHash = Hash::make('Sikap@2026');

        // 1. Superadmins (official admin accounts)
        $superadmins = [
            'admin@sikap.ph',
            'admin@sikap.com',
        ];

        foreach ($superadmins as $superEmail) {
            User::updateOrCreate(
                ['email' => $superEmail],
                [
                    'name' => 'Iris Claire Solano',
                    'password' => $passwordHash,
                    'role' => 'admin',
                    'admin_role' => 'superadmin',
                    'phone' => '09170000001',
                    'barangay' => 'San Rafael',
                    'municipality' => 'Bulan',
                    'verification_status' => 'approved',
                    'registration_status' => 'approved',
                    'verification_badge' => true,
                    'is_suspended' => false,
                    'email_verified_at' => now(),
                ]
            );
        }

        // 2. Moderator Admins
        $moderators = [
            [
                'name' => 'Christian Bohol',
                'email' => 'christianvalenzuelabohol@gmail.com',
                'phone' => '09170000002',
            ],
            [
                'name' => 'Michaela Deticio',
                'email' => 'michaela.deticio@sorsu.edu.ph',
                'phone' => '09170000003',
            ],
            [
                'name' => 'John Lloyd Endeno',
                'email' => 'endenojohnlloyd@gmail.com',
                'phone' => '09170000004',
            ],
        ];

        foreach ($moderators as $mod) {
            User::updateOrCreate(
                ['email' => $mod['email']],
                [
                    'name' => $mod['name'],
                    'password' => $passwordHash,
                    'role' => 'admin',
                    'admin_role' => 'moderator',
                    'phone' => $mod['phone'],
                    'barangay' => 'Bibincahan',
                    'municipality' => 'Sorsogon City',
                    'verification_status' => 'approved',
                    'registration_status' => 'approved',
                    'verification_badge' => true,
                    'email_verified_at' => now(),
                ]
            );
        }
    }
}
