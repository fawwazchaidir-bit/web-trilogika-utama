<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class SocialiteController extends Controller
{
    /**
     * Provider login sosial yang diizinkan (sinkron dengan whereIn di routes/web.php).
     */
    private const PROVIDERS = ['google'];

    /**
     * Role yang boleh di-link otomatis ke akun Google. Akun dengan role lain
     * (admin, super-admin, dst.) TIDAK pernah di-link otomatis.
     */
    private const LINKABLE_ROLES = ['guest', 'alumni'];

    public const PESAN_AKUN_TERHUBUNG = 'Akun Anda sekarang terhubung dengan Google. Jika ingin login dengan email & password, gunakan menu Lupa Password.';

    public function redirectToProvider(string $provider)
    {
        abort_unless(in_array($provider, self::PROVIDERS, true), 404);

        return Socialite::driver($provider)->redirect();
    }

    public function handleProvideCallback(Request $request, string $provider)
    {
        abort_unless(in_array($provider, self::PROVIDERS, true), 404);

        try {
            // Mode stateful: parameter `state` OAuth diverifikasi terhadap session.
            $socialUser = Socialite::driver($provider)->user();
        } catch (\Throwable $e) {
            report($e);

            return $this->gagal('Login gagal, silakan coba lagi.');
        }

        $authUser = $this->findOrCreateUser($provider, $socialUser);

        if (! $authUser) {
            return $this->gagal('Login dengan Google tidak dapat digunakan untuk akun ini. Silakan login dengan email dan password.');
        }

        if ($authUser->isSuspended()) {
            return $this->gagal(\App\Http\Middleware\EnsureUserIsActive::PESAN);
        }

        auth()->login($authUser);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Cari / buat user dari akun sosial. Mengembalikan null jika login ditolak.
     */
    public function findOrCreateUser(string $provider, $socialUser): ?User
    {
        $socialAccount = SocialAccount::where('provider_id', $socialUser->getId())
            ->where('provider_name', $provider)
            ->first();

        if ($socialAccount) {
            if ($socialAccount->user) {
                return $socialAccount->user;
            }

            // S12: baris yatim (user sudah dihapus) membuat login Google orang ini ditolak selamanya.
            // Hapus lalu lanjutkan alur normal seperti akun yang belum pernah terhubung.
            $socialAccount->delete();
        }

        // Tanpa email yang terverifikasi di sisi provider, akun lokal tidak boleh dibuat/di-link.
        $email = $socialUser->getEmail();
        if (! $email || ! $this->emailTerverifikasi($socialUser)) {
            return null;
        }

        $user = DB::transaction(function () use ($provider, $socialUser, $email) {
            $user = User::where('email', $email)->first();

            if ($user) {
                // Akun lama hanya di-link jika tidak punya role berprivilese
                // (admin, super-admin, dll.) dan TIDAK diberi role tambahan apa pun.
                if ($user->roles->pluck('name')->diff(self::LINKABLE_ROLES)->isNotEmpty()) {
                    return null;
                }

                // Pencegahan pre-hijacking: pendaftaran lokal tidak memverifikasi email,
                // jadi akun yang belum terverifikasi bisa dibuat pihak lain dengan email
                // korban. Saat di-link ke Google (email terverifikasi di sisi provider),
                // akun ditandai terverifikasi dan password lokal dicabut (pemilik sah
                // bisa mengatur ulang lewat "Lupa password"), serta token remember dirotasi.
                if ($user->email_verified_at === null) {
                    $user->forceFill([
                        'email_verified_at' => now(),
                        'password' => null,
                        'remember_token' => Str::random(60),
                    ])->save();
                }
            } else {
                $user = User::create([
                    'name' => $socialUser->getName() ?: $email,
                    'email' => $email,
                    'email_verified_at' => now(),
                ]);
            }

            $user->socialAccounts()->create([
                'provider_id' => $socialUser->getId(),
                'provider_name' => $provider,
            ]);

            // Role guest hanya untuk akun yang baru dibuat.
            if ($user->wasRecentlyCreated) {
                $user->assignRole('guest');
            }

            return $user;
        });

        // Password lokal baru saja dicabut (cabang anti pre-hijacking di atas). Pemilik akun
        // tidak akan tahu kenapa login password-nya berhenti, jadi beri tahu setelah login.
        if ($user && $user->wasChanged('password') && $user->password === null) {
            session()->flash('akun_google_terhubung', self::PESAN_AKUN_TERHUBUNG);
        }

        return $user;
    }

    private function emailTerverifikasi($socialUser): bool
    {
        $raw = is_array($socialUser->user ?? null) ? $socialUser->user : [];
        $flag = $raw['verified_email'] ?? $raw['email_verified'] ?? false;

        return $flag === true || $flag === 'true' || $flag === 1;
    }

    private function gagal(string $pesan)
    {
        return redirect()->route('login')->with('error', $pesan);
    }
}
