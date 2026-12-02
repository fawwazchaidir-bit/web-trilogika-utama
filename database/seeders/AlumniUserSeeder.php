<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\PesanProgram;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class AlumniUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Generates User accounts for Alumni from paid PesanPrograms
     */
    public function run(): void
    {
        // Ensure alumni role exists
        Role::firstOrCreate(['name' => 'alumni']);

        // Get distinct paid alumni emails
        $paidEmails = PesanProgram::whereIn('status', ['paid_full', 'paid_dp'])
            ->whereNotNull('email')
            ->select('email', 'nama')
            ->distinct('email')
            ->get();

        if ($paidEmails->isEmpty()) {
            $this->command->warn('No paid PesanProgram found. No alumni users created.');
            return;
        }

        $created = 0;
        $skipped = 0;
        $credentials = [];

        foreach ($paidEmails as $alumni) {
            // Skip if user already exists
            if (User::where('email', $alumni->email)->exists()) {
                $skipped++;
                continue;
            }

            // Generate random password
            $password = Str::random(8);

            $user = User::create([
                'name' => $alumni->nama ?? 'Alumni ' . Str::random(4),
                'email' => $alumni->email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            $user->assignRole('alumni');

            $credentials[] = [
                'email' => $alumni->email,
                'password' => $password,
            ];

            $created++;
        }

        $this->command->info("Created {$created} alumni users, skipped {$skipped} (already exist).");

        // Output credentials to console for admin
        if (!empty($credentials)) {
            $this->command->newLine();
            $this->command->table(
                ['Email', 'Password'],
                $credentials
            );
            $this->command->warn('⚠️  Please save these credentials securely and share with alumni!');
        }
    }
}
