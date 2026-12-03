<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Jalur backup UserSeeder::seedUsers() (trilogika_laravel.json) tidak boleh
 * membawa kembali password bocor maupun menimpa password akun yang sudah ada.
 */
class SeederBackupPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL_ADMIN = 'trilogikaedutamayk@gmail.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMockingConsoleOutput();

        config([
            'seeding.passwords.super_admin' => 'Rahasia-Super-Uji-1',
            'seeding.passwords.admin' => 'Rahasia-Admin-Uji-2',
            'seeding.passwords.guest' => 'Rahasia-Guest-Uji-3',
        ]);
    }

    protected function tearDown(): void
    {
        FakeBackupUserSeeder::$rows = [];

        parent::tearDown();
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function backupBerisi(array $rows): void
    {
        FakeBackupUserSeeder::$rows = $rows;
        $this->app->bind(UserSeeder::class, fn () => new FakeBackupUserSeeder);
    }

    /** @return array<string, mixed> */
    private function barisBackup(int $id, string $email, string $password, string $token = 'token-backup'): array
    {
        return [
            'id' => $id,
            'name' => "user {$id}",
            'email' => $email,
            'email_verified_at' => '2024-01-01 00:00:00',
            'password' => Hash::make($password),
            'remember_token' => $token,
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ];
    }

    private function jalankanSeeder(): string
    {
        Artisan::call('db:seed', ['--class' => UserSeeder::class, '--force' => true], $buffer = new BufferedOutput);

        return $buffer->fetch();
    }

    public function test_akun_default_dari_backup_dengan_hash_lama_memakai_password_env(): void
    {
        $this->app['env'] = 'production';
        $this->backupBerisi([$this->barisBackup(1, self::EMAIL_ADMIN, 'passwd3logi')]);

        $this->jalankanSeeder();

        $hash = User::where('email', self::EMAIL_ADMIN)->value('password');
        $this->assertFalse(Hash::check('passwd3logi', $hash), 'Password lama yang bocor tidak boleh terbawa dari backup.');
        $this->assertTrue(Hash::check('Rahasia-Admin-Uji-2', $hash));
    }

    public function test_seeding_ulang_dengan_backup_tidak_mengembalikan_password_lama(): void
    {
        $this->app['env'] = 'production';
        $this->backupBerisi([$this->barisBackup(1, self::EMAIL_ADMIN, 'passwd3logi')]);
        $this->jalankanSeeder();

        // Operator merotasi password lewat users:audit-default-passwords --rotate.
        $user = User::where('email', self::EMAIL_ADMIN)->first();
        $user->forceFill(['password' => Hash::make('Hasil-Rotasi-Uji-4'), 'remember_token' => 'token-rotasi'])->save();

        $this->jalankanSeeder();

        $user->refresh();
        $this->assertTrue(Hash::check('Hasil-Rotasi-Uji-4', $user->password));
        $this->assertFalse(Hash::check('passwd3logi', $user->password));
        $this->assertSame('token-rotasi', $user->remember_token);
    }

    public function test_seeding_ulang_tidak_menimpa_password_user_backup_biasa(): void
    {
        $this->backupBerisi([$this->barisBackup(7, 'peserta@example.test', 'Sandi-Backup-Uji-5')]);
        $this->jalankanSeeder();
        $this->assertTrue(Hash::check('Sandi-Backup-Uji-5', User::find(7)->password), 'Akun baru dari backup mempertahankan hash backup.');

        User::find(7)->forceFill(['password' => Hash::make('Sandi-Baru-Uji-6')])->save();
        $this->jalankanSeeder();

        $this->assertTrue(Hash::check('Sandi-Baru-Uji-6', User::find(7)->password));
    }

    public function test_production_berhenti_bila_backup_membuat_akun_non_default_dengan_hash_lama(): void
    {
        $this->app['env'] = 'production';
        $this->backupBerisi([
            $this->barisBackup(7, 'peserta@example.test', 'Sandi-Backup-Uji-5'),
            $this->barisBackup(8, 'lemah@example.test', 'password'),
        ]);

        try {
            $this->jalankanSeeder();
            $this->fail('Seeder production harus berhenti bila backup membawa password bocor.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lemah@example.test', $e->getMessage());
        }

        $this->assertSame(0, User::count());
    }

    public function test_production_akun_default_dari_backup_hash_lama_tanpa_env_berhenti(): void
    {
        $this->app['env'] = 'production';
        config(['seeding.passwords.admin' => null]);
        $this->backupBerisi([$this->barisBackup(1, self::EMAIL_ADMIN, 'passwd3logi')]);

        try {
            $this->jalankanSeeder();
            $this->fail('Seeder production harus berhenti tanpa SEED_ADMIN_PASSWORD.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SEED_ADMIN_PASSWORD', $e->getMessage());
        }

        $this->assertSame(0, User::count());
    }

    public function test_backup_berisi_user_tanpa_password_tidak_menghentikan_seeder(): void
    {
        $akunGoogle = $this->barisBackup(9, 'google@example.test', 'tidak-dipakai');
        $akunGoogle['password'] = null;
        $akunGoogleTanpaKunci = $this->barisBackup(10, 'google2@example.test', 'tidak-dipakai');
        unset($akunGoogleTanpaKunci['password']);

        $this->backupBerisi([
            $akunGoogle,
            $akunGoogleTanpaKunci,
            $this->barisBackup(11, 'biasa@example.test', 'Sandi-Backup-Uji-8'),
        ]);

        $this->jalankanSeeder();

        $this->assertSame(3, User::whereIn('id', [9, 10, 11])->count());
        $this->assertNull(User::find(9)->password);
        $this->assertNull(User::find(10)->password);
        $this->assertTrue(Hash::check('Sandi-Backup-Uji-8', User::find(11)->password));
    }

    public function test_production_user_tanpa_password_di_backup_tetap_lolos(): void
    {
        $this->app['env'] = 'production';
        $akunGoogle = $this->barisBackup(9, 'google@example.test', 'tidak-dipakai');
        $akunGoogle['password'] = null;
        $this->backupBerisi([$akunGoogle]);

        $this->jalankanSeeder();

        $this->assertNull(User::find(9)->password);
    }

    public function test_non_production_akun_non_default_dengan_hash_lama_diganti_password_acak(): void
    {
        $this->backupBerisi([$this->barisBackup(8, 'lemah@example.test', 'password')]);

        $output = $this->jalankanSeeder();

        $hash = User::where('email', 'lemah@example.test')->value('password');
        $this->assertNotNull($hash);
        $this->assertFalse(Hash::check('password', $hash));
        $this->assertSame(1, preg_match('/lemah@example\.test\s*\|?\s*([A-Za-z0-9]{20})\b/', $output, $m));
        $this->assertTrue(Hash::check($m[1], $hash));
    }
}

class FakeBackupUserSeeder extends UserSeeder
{
    /** @var array<int, array<string, mixed>> */
    public static array $rows = [];

    protected function getTableDataFromBackup(string $tableName, ?string $jsonPath = null): array
    {
        return $tableName === 'users' ? self::$rows : [];
    }
}
