<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * Balasan SELALU sama ("Jika email terdaftar, link reset sudah kami kirim.") apa pun hasilnya:
     * email tidak terdaftar, akun ter-suspend, atau sedang kena jeda 60 detik. Dengan begitu form ini
     * tidak bisa dipakai untuk menebak email yang terdaftar. Pengiriman dijalankan SETELAH respons
     * dikirim supaya waktu respons juga tidak membocorkan (kirim email lambat, email tak ada instan).
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = (string) $request->input('email');

        dispatch(function () use ($email) {
            $akun = User::where('email', $email)->first();

            // Akun ter-suspend tidak dikirimi email. Staf yang belum aktivasi tetap boleh (undangan
            // hanya berlaku 24 jam; setelah itu jalur ini cara memasang password pertamanya).
            if ($akun && ! $akun->isSuspended()) {
                try {
                    Password::sendResetLink(['email' => $email]);
                } catch (\Throwable $e) {
                    // SMTP bermasalah: dicatat, tidak boleh menggagalkan permintaan atau membocorkan apa pun ke pengguna.
                    report($e);
                }
            }
        })->afterResponse();

        return back()->with('status', __('passwords.sent'));
    }
}
