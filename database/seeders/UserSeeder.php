<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\UserData;
use Illuminate\Database\Seeder;
use Database\Seeders\Traits\ParsesPhpMyAdminJson;
use Spatie\Permission\Models\Role;

class UserSeeder extends Seeder
{
    use ParsesPhpMyAdminJson;

    /**
     * Run the database seeds.
     * Loads users and user_data from trilogika_laravel.json (PHPMyAdmin backup)
     */
    public function run(): void
    {
        // Ensure roles exist
        $this->seedRoles();

        // Seed users from backup
        $this->seedUsers();

        // Seed user_data from backup
        $this->seedUserData();

        // Ensure default users exist (idempotent)
        $this->seedDefaultUsers();
    }

    /**
     * Seed roles
     */
    private function seedRoles(): void
    {
        $roles = ['admin', 'super-admin', 'guest', 'alumni'];
        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role]);
        }
        $this->command->info('Ensured roles exist: ' . implode(', ', $roles));
    }

    /**
     * Seed users from backup
     */
    private function seedUsers(): void
    {
        $users = $this->getTableDataFromBackup('users');

        if (empty($users)) {
            $this->command->warn('No users found in backup, creating defaults');
            $this->seedDefaultUsers();
            return;
        }

        foreach ($users as $data) {
            $user = User::updateOrCreate(
                ['id' => $data['id']],
                [
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'email_verified_at' => $data['email_verified_at'],
                    'password' => $data['password'], // Preserve original hash
                    'remember_token' => $data['remember_token'],
                    'created_at' => $data['created_at'] ?? now(),
                    'updated_at' => $data['updated_at'] ?? now(),
                ]
            );

            // Assign admin role to first user (trilogikaedutama)
            if ($data['id'] == 1) {
                $user->syncRoles(['admin']);
            }
        }

        $this->command->info('Seeded ' . count($users) . ' users from backup');
    }

    /**
     * Seed user_data from backup
     */
    private function seedUserData(): void
    {
        $userData = $this->getTableDataFromBackup('user_data');

        if (empty($userData)) {
            $this->command->info('No user_data found in backup');
            return;
        }

        foreach ($userData as $data) {
            UserData::updateOrCreate(
                ['id' => $data['id']],
                [
                    'user_id' => $data['user_id'],
                    'nama' => $data['nama'] ?? null,
                    'pendidikan' => $data['pendidikan'] ?? null,
                    'tanggal_lahir' => $data['tanggal_lahir'] ?? null,
                    'tempat_lahir' => $data['tempat_lahir'] ?? null,
                    'alamat' => $data['alamat'] ?? null,
                    'kalurahan' => $data['kalurahan'] ?? null,
                    'kecamatan' => $data['kecamatan'] ?? null,
                    'kabupaten' => $data['kabupaten'] ?? null,
                    'provinsi' => $data['provinsi'] ?? null,
                    'jenis_kelamin' => $data['jenis_kelamin'] ?? null,
                    'warga_negara' => $data['warga_negara'] ?? null,
                    'telepon' => $data['telepon'] ?? null,
                    'kode_pos' => $data['kode_pos'] ?? null,
                    'nik' => $data['nik'] ?? null,
                    'nama_sekolah' => $data['nama_sekolah'] ?? null,
                    'created_at' => $data['created_at'] ?? now(),
                    'updated_at' => $data['updated_at'] ?? now(),
                ]
            );
        }

        $this->command->info('Seeded ' . count($userData) . ' user_data records from backup');
    }

    /**
     * Seed default users if backup is empty
     */
    public function seedDefaultUsers(): void
    {
        // Super Admin - can approve certificates
        $superAdmin = User::updateOrCreate(
            ['email' => 'superadmin@trilogika.id'],
            [
                'name' => 'Super Admin Trilogika',
                'email_verified_at' => now(),
                'password' => bcrypt('Superpasswd3logi'),
            ]
        );
        $superAdmin->syncRoles(['super-admin']);

        // Admin
        $admin = User::updateOrCreate(
            ['email' => 'trilogikaedutamayk@gmail.com'],
            [
                'name' => 'trilogikaedutama',
                'email_verified_at' => now(),
                'password' => bcrypt('passwd3logi'),
            ]
        );
        $admin->syncRoles(['admin']);

        $guest = User::updateOrCreate(
            ['email' => 'test@gmail.com'],
            [
                'name' => 'test',
                'email_verified_at' => now(),
                'password' => bcrypt('password'),
            ]
        );
        $guest->syncRoles(['guest']);

        $this->command?->info('Created/Updated 3 default users (super-admin, admin, guest)');
    }
}
