<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\UserData;
use App\Support\LeakedDefaultPasswords;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Database\Seeders\Traits\ParsesPhpMyAdminJson;
use Spatie\Permission\Models\Role;

class UserSeeder extends Seeder
{
    use ParsesPhpMyAdminJson;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $backupUsers = null;

    /** @var array<int, array{email: string, password: string}> Password acak yang belum dicetak. */
    private array $generated = [];

    /**
     * Run the database seeds.
     * Loads users and user_data from trilogika_laravel.json (PHPMyAdmin backup)
     */
    public function run(): void
    {
        // Production: berhenti sebelum membuat akun apa pun bila password env belum diisi
        $this->assertPasswordsAvailable();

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
     * @return array<int, array<string, mixed>>
     */
    private function backupUsers(): array
    {
        return $this->backupUsers ??= $this->getTableDataFromBackup('users');
    }

    /**
     * Seed users from backup.
     *
     * Password dari backup HANYA dipakai saat akun dibuat. Akun yang sudah ada tidak pernah
     * ditimpa password/remember_token-nya (rotasi lewat users:audit-default-passwords
     * --rotate tidak boleh terbalik oleh seeding ulang). Hash di backup yang cocok dengan
     * password bawaan lama (bocor) tidak dipakai: diganti password env (akun bawaan) atau
     * password acak (non-production). Akun tanpa password (mis. Google) tetap tanpa password.
     */
    private function seedUsers(): void
    {
        $users = $this->backupUsers();

        if (empty($users)) {
            $this->command->warn('No users found in backup, creating defaults');
            $this->seedDefaultUsers();
            return;
        }

        foreach ($users as $data) {
            $attributes = [
                'name' => $data['name'],
                'email' => $data['email'],
                'email_verified_at' => $data['email_verified_at'],
                'created_at' => $data['created_at'] ?? now(),
                'updated_at' => $data['updated_at'] ?? now(),
            ];

            $user = User::find($data['id']);

            if ($user) {
                $user->forceFill($attributes)->save();
            } else {
                $user = (new User)->forceFill($attributes + [
                    'id' => $data['id'],
                    'password' => $this->passwordForNewBackupUser($data),
                    'remember_token' => $data['remember_token'],
                ]);
                $user->save();
            }

            // Assign admin role to first user (trilogikaedutama)
            if ($data['id'] == 1) {
                $user->syncRoles(['admin']);
            }
        }

        $this->command->info('Seeded ' . count($users) . ' users from backup');
    }

    /**
     * Password untuk akun BARU dari backup: hash backup dipertahankan kecuali cocok dengan
     * password bawaan lama yang bocor.
     *
     * @param  array<string, mixed>  $data
     */
    private function passwordForNewBackupUser(array $data): ?string
    {
        if (! LeakedDefaultPasswords::matches($data['password'] ?? null)) {
            // Akun tanpa password (mis. login Google) tetap null: tidak ada hash yang perlu dipertahankan.
            return $data['password'] ?? null;
        }

        $account = $this->defaultAccountByEmail($data['email']);
        $password = $account ? $this->configuredPassword($account['key']) : null;

        if ($password === null) {
            // Production sudah dihentikan di assertPasswordsAvailable(); ini hanya non-production.
            $password = Str::random(20);
            $this->generated[] = ['email' => $data['email'], 'password' => $password];
        }

        return Hash::make($password);
    }

    /**
     * @return array{key: string, env: string, email: string, name: string, role: string}|null
     */
    private function defaultAccountByEmail(string $email): ?array
    {
        foreach ($this->defaultAccounts() as $account) {
            if (strcasecmp($account['email'], $email) === 0) {
                return $account;
            }
        }

        return null;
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
     * Akun bawaan. Password TIDAK ditulis di sini: diambil dari config('seeding.passwords.*')
     * (env SEED_*_PASSWORD) atau dibuat acak di non-production.
     *
     * @return array<int, array{key: string, env: string, email: string, name: string, role: string}>
     */
    private function defaultAccounts(): array
    {
        return [
            // Super Admin - can approve certificates
            ['key' => 'super_admin', 'env' => 'SEED_SUPERADMIN_PASSWORD', 'email' => 'superadmin@trilogika.id', 'name' => 'Super Admin Trilogika', 'role' => 'super-admin'],
            ['key' => 'admin', 'env' => 'SEED_ADMIN_PASSWORD', 'email' => 'trilogikaedutamayk@gmail.com', 'name' => 'trilogikaedutama', 'role' => 'admin'],
            ['key' => 'guest', 'env' => 'SEED_GUEST_PASSWORD', 'email' => 'test@gmail.com', 'name' => 'test', 'role' => 'guest'],
        ];
    }

    private function configuredPassword(string $key): ?string
    {
        $value = config("seeding.passwords.{$key}");

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Di production, hentikan seeding SEBELUM membuat akun apa pun bila:
     * - ada akun bawaan yang belum ada tetapi password-nya tidak diberikan lewat env, atau
     * - backup akan membuat akun baru yang hash-nya cocok dengan password bawaan lama (bocor).
     */
    private function assertPasswordsAvailable(): void
    {
        if (! app()->isProduction()) {
            return;
        }

        $missing = [];
        foreach ($this->defaultAccounts() as $account) {
            if ($this->configuredPassword($account['key']) === null
                && ! User::where('email', $account['email'])->exists()) {
                $missing[] = $account['env'];
            }
        }

        $leaked = [];
        foreach ($this->backupUsers() as $data) {
            if (User::whereKey($data['id'])->exists() || ! LeakedDefaultPasswords::matches($data['password'] ?? null)) {
                continue;
            }

            $account = $this->defaultAccountByEmail($data['email']);
            if ($account === null) {
                $leaked[] = $data['email'];
            } elseif ($this->configuredPassword($account['key']) === null) {
                $missing[] = $account['env'];
            }
        }

        $missing = array_values(array_unique($missing));

        if ($missing !== []) {
            throw new RuntimeException(
                'Seeding dihentikan di production: password akun bawaan wajib diisi lewat environment ('
                .implode(', ', $missing).'). Tidak ada akun yang dibuat. Isi variabel tersebut di .env '
                .'(jalankan php artisan config:clear bila config di-cache), lalu ulangi.'
            );
        }

        if ($leaked !== []) {
            throw new RuntimeException(
                'Seeding dihentikan di production: backup memuat akun dengan password bawaan lama yang sudah bocor ('
                .implode(', ', $leaked).'). Tidak ada akun yang dibuat. Ganti hash password akun tersebut '
                .'di backup, atau hapus dari backup, lalu ulangi.'
            );
        }
    }

    /**
     * Seed default users (idempotent). Password hanya diatur saat akun DIBUAT;
     * akun yang sudah ada tidak pernah ditimpa passwordnya.
     */
    public function seedDefaultUsers(): void
    {
        $this->assertPasswordsAvailable();

        $created = 0;

        foreach ($this->defaultAccounts() as $account) {
            $user = User::where('email', $account['email'])->first();

            if ($user) {
                $user->forceFill([
                    'name' => $account['name'],
                    'email_verified_at' => now(),
                ])->save();
            } else {
                $password = $this->configuredPassword($account['key']);

                if ($password === null) {
                    // Hanya mungkin di non-production (production sudah dihentikan di atas).
                    $password = Str::random(20);
                    $this->generated[] = ['email' => $account['email'], 'password' => $password];
                }

                $user = User::create([
                    'name' => $account['name'],
                    'email' => $account['email'],
                    'email_verified_at' => now(),
                    'password' => Hash::make($password),
                ]);
                $created++;
            }

            $user->syncRoles([$account['role']]);
        }

        $this->command?->info("Default users: {$created} dibuat, ".(count($this->defaultAccounts()) - $created).' sudah ada (password tidak diubah).');

        if ($this->generated !== [] && $this->command) {
            $this->command->newLine();
            $this->command->warn('Password acak (SEED_*_PASSWORD kosong / hash backup bocor). Dicetak SEKALI ini saja, simpan sekarang:');
            $this->command->table(['Email', 'Password'], $this->generated);
        }
        $this->generated = [];
    }
}
