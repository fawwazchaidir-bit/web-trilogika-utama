<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\SocialiteController;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Review PR #2: akun lokal yang di-link ke Google kehilangan password-nya
 * (anti pre-hijacking). Pemilik harus diberi tahu, bisa mengatur password lagi
 * lewat Lupa Password, dan percobaan login password diarahkan dengan jelas.
 */
class GoogleLinkedAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'super-admin', 'guest', 'alumni'] as $role) {
            Role::findOrCreate($role);
        }
    }

    private function googleUser(string $email, string $id = 'g-1'): SocialiteUser
    {
        $user = (new SocialiteUser)->map(['id' => $id, 'name' => 'Pengguna Google', 'email' => $email]);
        $user->user = ['email' => $email, 'verified_email' => true];

        return $user;
    }

    private function loginGoogle(SocialiteUser $user): \Illuminate\Testing\TestResponse
    {
        $driver = Mockery::mock();
        $driver->shouldReceive('user')->once()->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($driver);

        return $this->get('/auth/google/callback');
    }

    private function akunLokalBelumTerverifikasi(string $role = 'guest'): User
    {
        $akun = User::factory()->unverified()->create(['email' => 'peserta@example.test', 'password' => 'password-lama']);
        $akun->assignRole($role);

        return $akun;
    }

    // ------------------------------------------------------------------
    // Pemberitahuan setelah login Google
    // ------------------------------------------------------------------

    public function test_flash_pemberitahuan_saat_password_dicabut(): void
    {
        $this->akunLokalBelumTerverifikasi();

        $this->loginGoogle($this->googleUser('peserta@example.test'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('akun_google_terhubung', SocialiteController::PESAN_AKUN_TERHUBUNG);

        $this->assertSame(
            'Akun Anda sekarang terhubung dengan Google. Jika ingin login dengan email & password, gunakan menu Lupa Password.',
            SocialiteController::PESAN_AKUN_TERHUBUNG
        );
    }

    public function test_pemberitahuan_tampil_di_dashboard_peserta(): void
    {
        $this->akunLokalBelumTerverifikasi();

        $this->loginGoogle($this->googleUser('peserta@example.test'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Akun Anda sekarang terhubung dengan Google.')
            ->assertSee('Lupa Password');
    }

    public function test_pemberitahuan_tidak_hilang_untuk_alumni_yang_di_redirect_dua_kali(): void
    {
        $this->akunLokalBelumTerverifikasi('alumni');

        $this->loginGoogle($this->googleUser('peserta@example.test'));

        // dashboard -> redirect ke dashboard alumni; flash harus ikut terbawa.
        $this->get(route('dashboard'))->assertRedirect(route('alumni.dashboard'));
        $this->get(route('alumni.dashboard'))
            ->assertOk()
            ->assertSee('Akun Anda sekarang terhubung dengan Google.');
    }

    public function test_pemberitahuan_tidak_muncul_ketika_password_tidak_dicabut(): void
    {
        // Akun lokal sudah terverifikasi: password tetap, tidak ada yang perlu diberitahukan.
        $akun = User::factory()->create(['email' => 'sah@example.test']);
        $akun->assignRole('guest');

        $this->loginGoogle($this->googleUser('sah@example.test', 'g-sah'))
            ->assertSessionMissing('akun_google_terhubung');
    }

    public function test_pemberitahuan_tidak_muncul_untuk_pengguna_baru_google(): void
    {
        $this->loginGoogle($this->googleUser('baru@example.test', 'g-baru'))
            ->assertSessionMissing('akun_google_terhubung');
    }

    // ------------------------------------------------------------------
    // Lupa Password untuk akun ber-password null
    // ------------------------------------------------------------------

    public function test_lupa_password_berjalan_untuk_akun_tanpa_password_dan_bisa_login_lagi(): void
    {
        Notification::fake();

        $akun = $this->akunLokalBelumTerverifikasi();
        $this->loginGoogle($this->googleUser('peserta@example.test'));
        auth()->logout();
        $this->assertNull($akun->fresh()->password);

        $this->post('/forgot-password', ['email' => 'peserta@example.test'])->assertSessionHasNoErrors();

        Notification::assertSentTo($akun, ResetPassword::class, function ($notification) {
            $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => 'peserta@example.test',
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
            ])->assertSessionHasNoErrors();

            return true;
        });

        $this->assertTrue(Hash::check('password-baru-123', $akun->fresh()->password));

        $this->post('/login', ['email' => 'peserta@example.test', 'password' => 'password-baru-123']);
        $this->assertAuthenticatedAs($akun);
    }

    public function test_lupa_password_untuk_akun_tanpa_password_tanpa_riwayat_google(): void
    {
        Notification::fake();

        $akun = User::factory()->create(['email' => 'nol@example.test']);
        $akun->forceFill(['password' => null])->save();

        $this->post('/forgot-password', ['email' => 'nol@example.test'])->assertSessionHasNoErrors();

        Notification::assertSentTo($akun, ResetPassword::class);
    }

    // ------------------------------------------------------------------
    // Pesan di halaman login
    // ------------------------------------------------------------------

    private function akunGoogleTanpaPassword(string $email = 'nol@example.test'): User
    {
        $akun = User::factory()->create(['email' => $email]);
        $akun->forceFill(['password' => null])->save();
        $akun->socialAccounts()->create(['provider_id' => 'g-'.$email, 'provider_name' => 'google']);

        return $akun;
    }

    public function test_login_password_untuk_akun_google_tanpa_password_diarahkan_ke_google_atau_lupa_password(): void
    {
        $this->akunGoogleTanpaPassword();

        $this->from('/login')->post('/login', ['email' => 'nol@example.test', 'password' => 'apa-saja'])
            ->assertSessionHasErrors('email');

        $pesan = session('errors')->first('email');
        $this->assertStringContainsString('Login Google', $pesan);
        $this->assertStringContainsString('Lupa Password', $pesan);
        $this->assertStringNotContainsString(trans('auth.failed'), $pesan);
        $this->assertGuest();
    }

    public function test_akun_tanpa_password_dan_tanpa_google_tetap_pesan_generik(): void
    {
        // Mis. akun admin berpassword null: klaim "masuk lewat Google" akan salah.
        $admin = User::factory()->create(['email' => 'admin-nol@example.test']);
        $admin->forceFill(['password' => null])->save();

        $this->post('/login', ['email' => 'admin-nol@example.test', 'password' => 'apa-saja']);

        $this->assertSame(trans('auth.failed'), session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_login_password_salah_di_akun_biasa_tetap_pesan_generik(): void
    {
        User::factory()->create(['email' => 'biasa@example.test', 'password' => 'password-benar']);

        $this->post('/login', ['email' => 'biasa@example.test', 'password' => 'salah']);

        $this->assertSame(trans('auth.failed'), session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_login_email_tak_dikenal_tetap_pesan_generik(): void
    {
        $this->post('/login', ['email' => 'hantu@example.test', 'password' => 'salah']);

        $this->assertSame(trans('auth.failed'), session('errors')->first('email'));
    }

    public function test_percobaan_login_akun_tanpa_password_tetap_dihitung_throttle(): void
    {
        $this->akunGoogleTanpaPassword();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'nol@example.test', 'password' => 'tebak']);
        }

        $this->post('/login', ['email' => 'nol@example.test', 'password' => 'tebak']);

        $this->assertStringNotContainsString('Lupa Password', session('errors')->first('email'));
        $this->assertGuest();
    }
}
