<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * users:audit-default-passwords: operator produksi memeriksa / merotasi akun yang
 * terlanjur dibuat dari seeder lama (password bawaan sudah dianggap bocor).
 */
class AuditDefaultPasswordsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Supaya Artisan::call() menangkap output asli (bukan mock bekas migrate RefreshDatabase).
        $this->withoutMockingConsoleOutput();
    }

    private int $exit = -1;

    private function jalankan(array $opsi = []): string
    {
        $this->exit = Artisan::call('users:audit-default-passwords', $opsi, $buffer = new BufferedOutput);

        return $buffer->fetch();
    }

    private function akun(string $email, string $password): User
    {
        return User::forceCreate([
            'name' => 'Uji',
            'email' => $email,
            'password' => Hash::make($password),
        ]);
    }

    public function test_melaporkan_akun_yang_masih_memakai_password_lama_tanpa_mencetak_password(): void
    {
        $this->akun('superadmin@trilogika.id', 'Superpasswd3logi');
        $this->akun('trilogikaedutamayk@gmail.com', 'passwd3logi');
        $this->akun('test@gmail.com', 'password');
        $lain = $this->akun('orang@example.com', 'password');

        $output = $this->jalankan();

        $this->assertSame(1, $this->exit);
        $this->assertStringContainsString('superadmin@trilogika.id', $output);
        $this->assertStringContainsString('trilogikaedutamayk@gmail.com', $output);
        $this->assertStringContainsString('test@gmail.com', $output);
        // Akun di luar daftar akun bawaan seeder tidak diperiksa/dilaporkan.
        $this->assertStringNotContainsString('orang@example.com', $output);
        $this->assertStringNotContainsString('Superpasswd3logi', $output);
        $this->assertStringNotContainsString('passwd3logi', $output);
        // Tanpa --rotate tidak ada perubahan.
        $this->assertTrue(Hash::check('Superpasswd3logi', User::where('email', 'superadmin@trilogika.id')->value('password')));
        $this->assertTrue(Hash::check('password', $lain->fresh()->password));
    }

    public function test_akun_dengan_password_baru_dilaporkan_aman(): void
    {
        $this->akun('superadmin@trilogika.id', 'Password-Baru-Yang-Kuat-1');

        $output = $this->jalankan();

        $this->assertSame(0, $this->exit);
        $this->assertStringContainsString('Tidak ada akun', $output);
    }

    public function test_database_tanpa_akun_bawaan_tidak_error(): void
    {
        $this->jalankan();

        $this->assertSame(0, $this->exit);
    }

    public function test_rotate_mengganti_password_dengan_acak_dan_mencetaknya_sekali(): void
    {
        $user = $this->akun('superadmin@trilogika.id', 'Superpasswd3logi');
        $aman = $this->akun('trilogikaedutamayk@gmail.com', 'Sudah-Diganti-Operator-7');
        $user->forceFill(['remember_token' => 'token-lama'])->save();

        $output = $this->jalankan(['--rotate' => true]);

        $this->assertSame(0, $this->exit);
        $user->refresh();
        $this->assertFalse(Hash::check('Superpasswd3logi', $user->password));
        $this->assertNotSame('token-lama', $user->remember_token);

        $pola = '/superadmin@trilogika\.id\s*\|?\s*([A-Za-z0-9]{20})\b/';
        $this->assertSame(1, preg_match($pola, $output, $m), 'Password baru harus dicetak di konsol.');
        $this->assertTrue(Hash::check($m[1], $user->password));
        $this->assertSame(1, substr_count($output, $m[1]));

        // Akun yang sudah aman tidak disentuh.
        $this->assertTrue(Hash::check('Sudah-Diganti-Operator-7', $aman->fresh()->password));
        $this->assertStringNotContainsString('trilogikaedutamayk@gmail.com', $output);

        // Jalan ulang: tidak ada lagi yang perlu dirotasi, password tidak berubah.
        $ulang = $this->jalankan(['--rotate' => true]);
        $this->assertSame(0, $this->exit);
        $this->assertStringContainsString('Tidak ada akun', $ulang);
        $this->assertTrue(Hash::check($m[1], $user->fresh()->password));
    }

    private function akunBerperan(string $email, string $password, ?string $peran): User
    {
        $user = $this->akun($email, $password);

        if ($peran !== null) {
            Role::firstOrCreate(['name' => $peran]);
            $user->assignRole($peran);
        }

        return $user;
    }

    public function test_tanpa_all_hanya_memeriksa_akun_bawaan(): void
    {
        $this->akunBerperan('admin-lain@example.com', 'password', 'admin');

        $output = $this->jalankan();

        $this->assertSame(0, $this->exit);
        $this->assertStringNotContainsString('admin-lain@example.com', $output);
    }

    public function test_all_mencakup_admin_dan_super_admin_di_luar_akun_bawaan_tanpa_mencetak_password_atau_hash(): void
    {
        $admin = $this->akunBerperan('admin-lain@example.com', 'passwd3logi', 'admin');
        $this->akunBerperan('root-lain@example.com', 'Superpasswd3logi', 'super-admin');
        $this->akunBerperan('peserta@example.com', 'password', null);
        $this->akunBerperan('aman-admin@example.com', 'Sandi-Aman-Uji-9', 'admin');
        User::forceCreate(['name' => 'Google', 'email' => 'google@example.com', 'password' => null]);

        $output = $this->jalankan(['--all' => true]);

        $this->assertSame(1, $this->exit);
        $this->assertStringContainsString('admin-lain@example.com', $output);
        $this->assertStringContainsString('root-lain@example.com', $output);
        $this->assertStringContainsString('peserta@example.com', $output);
        $this->assertStringNotContainsString('aman-admin@example.com', $output);
        $this->assertStringNotContainsString('google@example.com', $output);
        $this->assertStringNotContainsString('passwd3logi', $output);
        $this->assertStringNotContainsString('Superpasswd3logi', $output);
        $this->assertStringNotContainsString('$2y$', $output);
        $this->assertStringNotContainsString($admin->fresh()->password, $output);
    }

    public function test_all_membaca_user_per_chunk_bukan_seluruh_tabel_sekaligus(): void
    {
        $bocor = Hash::make('password');
        $aman = Hash::make('Sandi-Aman-Uji-9');
        $baris = [];
        for ($i = 1; $i <= 450; $i++) {
            $baris[] = [
                'name' => "u{$i}",
                'email' => "u{$i}@example.com",
                'password' => in_array($i, [1, 225, 450], true) ? $bocor : $aman,
            ];
        }
        foreach (array_chunk($baris, 100) as $potongan) {
            DB::table('users')->insert($potongan);
        }

        $selectUser = [];
        DB::listen(function ($q) use (&$selectUser) {
            if (preg_match('/^select .* from "users"/i', $q->sql)) {
                $selectUser[] = $q->sql;
            }
        });

        $output = $this->jalankan(['--all' => true]);

        $this->assertSame(1, $this->exit);
        foreach (['u1@example.com', 'u225@example.com', 'u450@example.com'] as $email) {
            $this->assertStringContainsString($email, $output);
        }
        $this->assertStringNotContainsString('u2@example.com', $output);
        $this->assertGreaterThanOrEqual(3, count($selectUser), 'User harus dibaca bertahap (chunk).');
        foreach ($selectUser as $sql) {
            $this->assertStringContainsStringIgnoringCase('limit', $sql, 'Tidak boleh ada select seluruh tabel users tanpa limit.');
        }
    }

    public function test_all_rotate_mengganti_password_admin_non_bawaan_dan_mengingatkan_hapus_sesi(): void
    {
        $admin = $this->akunBerperan('admin-lain@example.com', 'passwd3logi', 'admin');
        $aman = $this->akunBerperan('aman-admin@example.com', 'Sandi-Aman-Uji-9', 'admin');
        User::forceCreate(['name' => 'Google', 'email' => 'google@example.com', 'password' => null]);

        $output = $this->jalankan(['--all' => true, '--rotate' => true]);

        $this->assertSame(0, $this->exit);
        $this->assertFalse(Hash::check('passwd3logi', $admin->fresh()->password));
        $this->assertSame(1, preg_match('/admin-lain@example\.com\s*\|?\s*([A-Za-z0-9]{20})\b/', $output, $m));
        $this->assertTrue(Hash::check($m[1], $admin->fresh()->password));
        $this->assertTrue(Hash::check('Sandi-Aman-Uji-9', $aman->fresh()->password));
        $this->assertNull(User::where('email', 'google@example.com')->value('password'));
        $this->assertStringNotContainsString('$2y$', $output);
        $this->assertStringContainsString('sesi', strtolower($output));
    }
}
