<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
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
}
