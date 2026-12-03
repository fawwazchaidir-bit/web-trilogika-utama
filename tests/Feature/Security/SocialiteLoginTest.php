<?php

namespace Tests\Feature\Security;

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * TUGAS 2.8 — W8: Socialite (whitelist provider, state OAuth aktif,
 * role guest hanya untuk akun baru, tanpa auto-link ke akun berprivilese,
 * pesan exception tidak bocor). Tanpa jaringan: driver Google di-mock.
 */
class SocialiteLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'super-admin', 'guest', 'alumni'] as $role) {
            Role::findOrCreate($role);
        }
    }

    private function googleUser(string $email = 'baru@example.test', bool $verified = true, string $id = 'g-123'): SocialiteUser
    {
        $user = (new SocialiteUser)->map([
            'id' => $id,
            'name' => 'Pengguna Google',
            'email' => $email,
        ]);
        // Socialite GoogleProvider mengisi verified_email dari email_verified.
        $user->user = ['email' => $email, 'verified_email' => $verified];

        return $user;
    }

    /**
     * Mock driver tanpa method stateless(): jika kode memanggil stateless()
     * Mockery melempar BadMethodCallException dan login gagal.
     */
    private function mockGoogle(SocialiteUser|\Throwable $result): void
    {
        $driver = Mockery::mock();
        if ($result instanceof \Throwable) {
            $driver->shouldReceive('user')->once()->andThrow($result);
        } else {
            $driver->shouldReceive('user')->once()->andReturn($result);
        }

        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($driver);
    }

    private function configGoogle(): void
    {
        config([
            'services.google.client_id' => 'cid',
            'services.google.client_secret' => 'secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
        ]);
    }

    public function test_provider_di_luar_whitelist_404(): void
    {
        $this->get('/auth/xyz')->assertNotFound();
        $this->get('/auth/github')->assertNotFound();
        $this->get('/auth/xyz/callback')->assertNotFound();
        $this->get('/auth/github/callback')->assertNotFound();
    }

    public function test_redirect_google_memakai_state_dari_session(): void
    {
        $this->configGoogle();

        $response = $this->get('/auth/google');

        $response->assertRedirect();
        $this->assertStringContainsString('accounts.google.com', $response->headers->get('Location'));
        $this->assertStringContainsString('state=', $response->headers->get('Location'));
        // Mode stateful menyimpan state di session untuk diverifikasi di callback.
        $this->assertNotEmpty(session('state'));
    }

    public function test_callback_dengan_state_tidak_valid_ditolak_tanpa_bocor(): void
    {
        $this->configGoogle();

        $this->get('/auth/google');
        $response = $this->get('/auth/google/callback?code=abc&state=state-palsu');

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('error', 'Login gagal, silakan coba lagi.');
        $this->assertGuest();
    }

    public function test_login_google_membuat_user_baru_dengan_role_guest(): void
    {
        $this->mockGoogle($this->googleUser());

        $response = $this->get('/auth/google/callback');

        $response->assertRedirect(route('dashboard'));
        $user = User::where('email', 'baru@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->hasRole('guest'));
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseHas('social_accounts', [
            'user_id' => $user->id,
            'provider_id' => 'g-123',
            'provider_name' => 'google',
        ]);
    }

    public function test_login_ulang_via_social_account_tidak_menambah_role_atau_akun(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.test']);
        $user->assignRole('admin');
        SocialAccount::unguarded(fn () => SocialAccount::create(['user_id' => $user->id, 'provider_id' => 'g-999', 'provider_name' => 'google']));

        $this->mockGoogle($this->googleUser('lama@example.test', true, 'g-999'));

        $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->fresh()->hasRole('guest'));
        $this->assertSame(1, SocialAccount::count());
        $this->assertSame(1, User::count());
    }

    public function test_akun_admin_lama_tidak_di_link_dan_tidak_dapat_role_guest(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $admin->assignRole('admin');

        $this->mockGoogle($this->googleUser('admin@example.test', true, 'g-attacker'));

        $response = $this->get('/auth/google/callback');

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('error');
        $this->assertGuest();
        $this->assertFalse($admin->fresh()->hasRole('guest'));
        $this->assertTrue($admin->fresh()->hasRole('admin'));
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_akun_super_admin_lama_tidak_di_link(): void
    {
        $su = User::factory()->create(['email' => 'su@example.test']);
        $su->assignRole('super-admin');

        $this->mockGoogle($this->googleUser('su@example.test'));

        $this->get('/auth/google/callback')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_akun_guest_lama_di_link_tanpa_role_ganda(): void
    {
        $guest = User::factory()->create(['email' => 'tamu@example.test']);
        $guest->assignRole('guest');

        $this->mockGoogle($this->googleUser('tamu@example.test', true, 'g-tamu'));

        $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($guest);
        $this->assertSame(['guest'], $guest->fresh()->getRoleNames()->all());
        $this->assertDatabaseHas('social_accounts', ['user_id' => $guest->id, 'provider_id' => 'g-tamu']);
        $this->assertSame(1, User::count());
    }

    public function test_akun_lokal_belum_terverifikasi_di_link_dengan_password_dicabut(): void
    {
        // Skenario pre-hijacking: penyerang mendaftar lokal dengan email korban.
        $akun = User::factory()->unverified()->create([
            'email' => 'korban@example.test',
            'password' => 'password-penyerang',
        ]);
        $akun->assignRole('guest');

        $this->mockGoogle($this->googleUser('korban@example.test', true, 'g-korban'));
        $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

        $akun->refresh();
        $this->assertAuthenticatedAs($akun);
        $this->assertNotNull($akun->email_verified_at);
        $this->assertNull($akun->password);
        $this->assertDatabaseHas('social_accounts', ['user_id' => $akun->id, 'provider_id' => 'g-korban']);

        // Penyerang tidak bisa lagi login dengan password lama.
        auth()->logout();
        $this->post('/login', ['email' => 'korban@example.test', 'password' => 'password-penyerang']);
        $this->assertGuest();
    }

    public function test_akun_lokal_terverifikasi_di_link_tanpa_mencabut_password(): void
    {
        $akun = User::factory()->create(['email' => 'sah@example.test', 'password' => 'password-sah']);
        $akun->assignRole('guest');
        $hash = $akun->password;

        $this->mockGoogle($this->googleUser('sah@example.test', true, 'g-sah'));
        $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

        $this->assertSame($hash, $akun->fresh()->password);
    }

    public function test_akun_lama_tanpa_role_di_link_tapi_tidak_dapat_role_guest(): void
    {
        $lama = User::factory()->create(['email' => 'tanparole@example.test']);

        $this->mockGoogle($this->googleUser('tanparole@example.test', true, 'g-lama'));

        $this->get('/auth/google/callback')->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($lama);
        $this->assertFalse($lama->fresh()->hasRole('guest'));
    }

    public function test_email_google_belum_terverifikasi_ditolak(): void
    {
        User::factory()->create(['email' => 'lama2@example.test']);

        $this->mockGoogle($this->googleUser('lama2@example.test', false));
        $this->get('/auth/google/callback')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->mockGoogle($this->googleUser('baru2@example.test', false));
        $this->get('/auth/google/callback')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->assertSame(0, SocialAccount::count());
        $this->assertDatabaseMissing('users', ['email' => 'baru2@example.test']);
    }

    public function test_kegagalan_tidak_membocorkan_exception_dan_dilaporkan(): void
    {
        $handler = Mockery::spy(ExceptionHandler::class);
        $this->app->instance(ExceptionHandler::class, $handler);

        $this->mockGoogle(new \RuntimeException('SECRET-token-rahasia dari Google'));

        $response = $this->get('/auth/google/callback');

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('error', 'Login gagal, silakan coba lagi.');
        $this->assertStringNotContainsString('SECRET', (string) session('error'));
        $this->assertGuest();
        $handler->shouldHaveReceived('report')->once();
    }

    public function test_halaman_login_menampilkan_pesan_generik_dan_hanya_link_google(): void
    {
        $html = $this->withSession(['error' => 'Login gagal, silakan coba lagi.'])
            ->get('/login')
            ->assertOk()
            ->assertSee('Login gagal, silakan coba lagi.')
            ->assertSee('/auth/google', false)
            ->getContent();

        $this->assertStringNotContainsString('/auth/github', $html);
        $this->assertStringNotContainsString('/auth/github', $this->get('/register')->getContent());
    }
}
