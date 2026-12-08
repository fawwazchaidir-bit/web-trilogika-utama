<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AdminInvitations;
use App\Support\AuditLog;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request): View
    {
        $invite = $request->boolean('invite');

        return view('auth.reset-password', [
            'request' => $request,
            'invite' => $invite,
            // Undangan yang sudah mati (dipakai, kedaluwarsa, dicabut, akun sudah aktif/ter-suspend) tidak diberi
            // form. Semua penyebab tampil sama, jadi halaman ini tidak membuka status akun kepada pemegang link lama.
            'undanganTidakBerlaku' => $invite
                && ! AdminInvitations::isUsable((string) $request->query('email'), (string) $request->route('token')),
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        // Link undangan memakai broker `invites` (24 jam, tabel token terpisah); link lupa password
        // memakai broker `users` (60 menit). Flag `invite` hanya MEMILIH tabel; token palsu tetap ditolak,
        // dan flag tidak bisa memperpanjang umur token reset karena tabelnya berbeda.
        $invite = $request->boolean('invite');
        $broker = $invite ? AdminInvitations::BROKER : config('auth.defaults.passwords');

        // Pemeriksaan token, penulisan password, dan pencabutan token satu transaksi: bila ada langkah yang gagal,
        // token tidak ikut hangus.
        try {
            $status = DB::transaction(fn () => $this->aturPassword($request, $broker, $invite));
        } catch (ValidationException) {
            // Token baru saja diambil request lain (lihat aturPassword). Balasannya sama dengan token tidak valid.
            $status = Password::INVALID_TOKEN;
        }

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        return $status == Password::PASSWORD_RESET
                    ? redirect()->route('login')->with('status', __($status))
                    : back()->withInput($request->only('email', 'invite'))
                            ->withErrors(['email' => __($status)]);
    }

    /**
     * Pakai token untuk mengatur password. Harus dipanggil di dalam transaksi.
     *
     * Token hanya boleh dipakai SEKALI, juga bila dua request dengan token yang sama tiba bersamaan (link yang
     * bocor ditekan penyusup pada detik yang sama dengan pemiliknya). Broker Laravel memeriksa token, menghitung hash
     * password, baru menghapus token, tanpa kunci, jadi dua request bisa sama-sama lolos. Dua lapis menutupnya:
     *  1. Baris akun dikunci (SELECT ... FOR UPDATE). Request kedua menunggu di sini sampai yang pertama commit,
     *     lalu memeriksa ulang akun dan token terhadap keadaan yang sudah berubah (mis. akun baru saja di-suspend).
     *     Mengunci akun lebih dulu juga menjaga urutan kunci (akun, lalu token) sama dengan suspend, yang mengubah
     *     akun lalu dihapus tokennya oleh hook model dalam satu transaksi, supaya keduanya tidak saling menunggu.
     *  2. Token diambil lewat satu DELETE yang hasilnya diperiksa (AdminInvitations::klaim). Hanya satu request yang
     *     mendapat baris itu, tidak bergantung pada kunci tadi (SQLite di tes dan lingkungan dev mengabaikannya).
     */
    private function aturPassword(Request $request, string $broker, bool $invite): string
    {
        $akun = User::where('email', $request->email)->lockForUpdate()->first();

        // Akun ter-suspend tidak boleh mengatur password lewat token apa pun. Link undangan juga hanya untuk akun
        // yang BELUM mengatur password: bila password_set_at sudah terisi, undangan yang tersisa tidak boleh
        // menimpa password pemiliknya (lapis kedua; lapis pertama: token dicabut oleh hook model User).
        // Balasan sengaja sama dengan token tidak valid supaya status akun tidak terbuka kepada pemegang link lama.
        if ($akun && ($akun->isSuspended() || ($invite && ! AdminInvitations::isRedeemable($akun)))) {
            return Password::INVALID_TOKEN;
        }

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        return Password::broker($broker)->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) use ($request, $broker, $invite) {
                if (! AdminInvitations::klaim($broker, $user->email)) {
                    throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
                }

                $user->forceFill([
                    'password' => Hash::make($request->password),
                    'password_set_at' => now(),
                    'remember_token' => Str::random(60),
                ])->save();

                if ($invite) {
                    // Pemilik akun menerima undangan dan memasang password sendiri.
                    AuditLog::record('undangan_diterima', $user, [], 'auth', $user);
                }

                event(new PasswordReset($user));
            }
        );
    }
}
