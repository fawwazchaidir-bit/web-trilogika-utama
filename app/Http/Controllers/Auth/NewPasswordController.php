<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AdminInvitations;
use App\Support\AuditLog;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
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

        // Akun ter-suspend tidak boleh mengatur password lewat token apa pun. Link undangan juga hanya untuk akun
        // yang BELUM mengatur password: bila password_set_at sudah terisi, undangan yang tersisa tidak boleh
        // menimpa password pemiliknya (lapis kedua; lapis pertama: token dicabut oleh hook model User).
        // Balasan sengaja sama dengan token tidak valid supaya status akun tidak terbuka kepada pemegang link lama.
        $akun = User::where('email', $request->email)->first();
        if ($akun && ($akun->isSuspended() || ($request->boolean('invite') && ! AdminInvitations::isRedeemable($akun)))) {
            return back()->withInput($request->only('email', 'invite'))
                ->withErrors(['email' => __(Password::INVALID_TOKEN)]);
        }

        // Link undangan memakai broker `invites` (24 jam, tabel token terpisah); link lupa password
        // memakai broker `users` (60 menit). Flag `invite` hanya MEMILIH tabel; token palsu tetap ditolak,
        // dan flag tidak bisa memperpanjang umur token reset karena tabelnya berbeda.
        $broker = $request->boolean('invite') ? AdminInvitations::BROKER : null;

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        $status = Password::broker($broker)->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) use ($request) {
                $user->forceFill([
                    'password' => Hash::make($request->password),
                    'password_set_at' => now(),
                    'remember_token' => Str::random(60),
                ])->save();

                if ($request->boolean('invite')) {
                    // Pemilik akun menerima undangan dan memasang password sendiri.
                    AuditLog::record('undangan_diterima', $user, [], 'auth', $user);
                }

                event(new PasswordReset($user));
            }
        );

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        return $status == Password::PASSWORD_RESET
                    ? redirect()->route('login')->with('status', __($status))
                    : back()->withInput($request->only('email', 'invite'))
                            ->withErrors(['email' => __($status)]);
    }
}
