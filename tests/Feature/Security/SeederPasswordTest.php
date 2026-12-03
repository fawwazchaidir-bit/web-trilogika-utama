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
 * Seeder akun bawaan tidak boleh membawa password literal di repo.
 */
class SeederPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Supaya Artisan::call() menangkap output asli (bukan mock bekas migrate RefreshDatabase).
        $this->withoutMockingConsoleOutput();
    }

    private const EMAIL_SUPER = 'superadmin@trilogika.id';

    private const EMAIL_ADMIN = 'trilogikaedutamayk@gmail.com';

    private const EMAIL_GUEST = 'test@gmail.com';

    /** Password bawaan LAMA yang pernah tertulis di repo (kini dianggap bocor). */
    private const PASSWORD_LAMA = ['Superpasswd3logi', 'passwd3logi', 'password'];

    private function setEnvPasswords(?string $super, ?string $admin, ?string $guest): void
    {
        config([
            'seeding.passwords.super_admin' => $super,
            'seeding.passwords.admin' => $admin,
            'seeding.passwords.guest' => $guest,
        ]);
    }

    private function jalankanSeeder(): string
    {
        Artisan::call('db:seed', ['--class' => UserSeeder::class, '--force' => true], $buffer = new BufferedOutput);

        return $buffer->fetch();
    }

    private function passwordTercetak(string $output, string $email): ?string
    {
        $pola = '/'.preg_quote($email, '/').'\s*\|?\s*([A-Za-z0-9]{20})\b/';

        return preg_match($pola, $output, $m) ? $m[1] : null;
    }

    public function test_production_tanpa_env_berhenti_dan_tidak_membuat_akun(): void
    {
        $this->app['env'] = 'production';
        $this->setEnvPasswords(null, null, null);

        try {
            $this->jalankanSeeder();
            $this->fail('Seeder seharusnya berhenti di production tanpa password env.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SEED_SUPERADMIN_PASSWORD', $e->getMessage());
        }

        $this->assertSame(0, User::count());
    }

    public function test_production_dengan_sebagian_env_tetap_berhenti_tanpa_membuat_akun(): void
    {
        $this->app['env'] = 'production';
        $this->setEnvPasswords('Rahasia-Super-Uji-1', null, 'Rahasia-Guest-Uji-3');

        try {
            $this->jalankanSeeder();
            $this->fail('Seeder seharusnya berhenti bila ada password env yang kosong.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SEED_ADMIN_PASSWORD', $e->getMessage());
        }

        $this->assertSame(0, User::count());
    }

    public function test_dengan_env_memakai_nilai_env(): void
    {
        $this->setEnvPasswords('Rahasia-Super-Uji-1', 'Rahasia-Admin-Uji-2', 'Rahasia-Guest-Uji-3');

        $output = $this->jalankanSeeder();

        $this->assertTrue(Hash::check('Rahasia-Super-Uji-1', User::where('email', self::EMAIL_SUPER)->value('password')));
        $this->assertTrue(Hash::check('Rahasia-Admin-Uji-2', User::where('email', self::EMAIL_ADMIN)->value('password')));
        $this->assertTrue(Hash::check('Rahasia-Guest-Uji-3', User::where('email', self::EMAIL_GUEST)->value('password')));
        // Nilai dari env tidak perlu (dan tidak boleh) dicetak ulang.
        $this->assertStringNotContainsString('Rahasia-Super-Uji-1', $output);
        $this->assertTrue(User::where('email', self::EMAIL_SUPER)->first()->hasRole('super-admin'));
        $this->assertTrue(User::where('email', self::EMAIL_ADMIN)->first()->hasRole('admin'));
    }

    public function test_non_production_tanpa_env_membuat_password_acak_dan_mencetaknya_sekali(): void
    {
        $this->setEnvPasswords(null, null, null);

        $output = $this->jalankanSeeder();

        foreach ([self::EMAIL_SUPER, self::EMAIL_ADMIN, self::EMAIL_GUEST] as $email) {
            $hash = User::where('email', $email)->value('password');
            $this->assertNotNull($hash, "Akun {$email} harus dibuat.");

            foreach (self::PASSWORD_LAMA as $lama) {
                $this->assertFalse(Hash::check($lama, $hash), "{$email} tidak boleh memakai password lama.");
            }

            $tercetak = $this->passwordTercetak($output, $email);
            $this->assertNotNull($tercetak, "Password acak untuk {$email} harus dicetak di konsol.");
            $this->assertTrue(Hash::check($tercetak, $hash), "Password yang dicetak harus cocok untuk {$email}.");
            $this->assertSame(1, substr_count($output, $tercetak), 'Password hanya dicetak sekali.');
        }
    }

    public function test_seeding_ulang_tidak_menimpa_password_yang_sudah_ada(): void
    {
        $this->setEnvPasswords('Rahasia-Super-Uji-1', 'Rahasia-Admin-Uji-2', 'Rahasia-Guest-Uji-3');
        $this->jalankanSeeder();
        $hashAwal = User::where('email', self::EMAIL_SUPER)->value('password');

        // Env berubah / kosong; seeding diulang.
        $this->setEnvPasswords('Env-Berbeda-Uji-9', null, null);
        $output = $this->jalankanSeeder();

        $this->assertSame($hashAwal, User::where('email', self::EMAIL_SUPER)->value('password'));
        $this->assertTrue(Hash::check('Rahasia-Admin-Uji-2', User::where('email', self::EMAIL_ADMIN)->value('password')));
        $this->assertSame(3, User::count());
        $this->assertStringNotContainsString('Env-Berbeda-Uji-9', $output);
    }

    public function test_production_seeding_ulang_tanpa_env_tidak_gagal_bila_semua_akun_sudah_ada(): void
    {
        $this->setEnvPasswords('Rahasia-Super-Uji-1', 'Rahasia-Admin-Uji-2', 'Rahasia-Guest-Uji-3');
        $this->jalankanSeeder();
        $hashAwal = User::where('email', self::EMAIL_ADMIN)->value('password');

        $this->app['env'] = 'production';
        $this->setEnvPasswords(null, null, null);
        $this->jalankanSeeder();

        $this->assertSame($hashAwal, User::where('email', self::EMAIL_ADMIN)->value('password'));
        $this->assertSame(3, User::count());
    }

    public function test_kode_seeder_tidak_lagi_memuat_password_bawaan_lama(): void
    {
        $isi = file_get_contents(database_path('seeders/UserSeeder.php'));

        foreach (['Superpasswd3logi', 'passwd3logi', "bcrypt('password')"] as $lama) {
            $this->assertStringNotContainsString($lama, $isi);
        }
    }
}
