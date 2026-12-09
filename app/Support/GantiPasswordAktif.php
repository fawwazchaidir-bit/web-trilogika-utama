<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Satu-satunya cara mengganti password pengguna yang SEDANG login (halaman profil, pengaturan alumni):
 * perangkat ini tetap masuk, perangkat lain terputus.
 *
 * Mengapa tidak cukup memanggil Auth::logoutOtherDevices(): fungsi itu me-REHASH password, jadi hash di database
 * berubah sekali lagi setelah kita menyimpannya, sedangkan hash yang tersimpan di sesi ini (kunci
 * password_hash_<guard>, dipakai middleware auth.session) masih hash lama. Pada request berikutnya auth.session
 * melihat hash sesi != hash database dan mengira sesi ini milik perangkat lain, lalu melempar pemiliknya ke login.
 * Memercayakan pembaruan itu ke auth.session (yang menulis hash baru SETELAH respons) hanya berhasil bila route-nya
 * memang berada di balik auth.session; route ganti password tidak selalu begitu, jadi hash sesi ini diperbarui
 * eksplisit di sini dan hasilnya tidak bergantung pada susunan middleware.
 *
 * Perangkat lain tetap putus karena: (1) hash di sesi mereka tidak lagi cocok dengan database, (2) remember_token
 * dirotasi sehingga cookie "remember" lama tidak dikenali, (3) cookie "remember" perangkat ini dibuat ulang oleh
 * logoutOtherDevices dengan token + hash baru, jadi pemilik akun tidak ikut terlempar ketika sesinya kedaluwarsa.
 *
 * Alur yang tidak sedang login (reset lewat link, NewPasswordController) tidak memakai ini: tidak ada sesi
 * "perangkat ini" yang perlu dipertahankan, dan rotasi remember_token di sana sudah memutus semua perangkat.
 */
class GantiPasswordAktif
{
    public static function terapkan(Request $request, string $passwordBaru): void
    {
        /** @var User $user */
        $user = $request->user();

        $user->forceFill([
            'password' => Hash::make($passwordBaru),
            'password_set_at' => now(),
            'remember_token' => Str::random(60),
        ])->save();

        Auth::logoutOtherDevices($passwordBaru);

        // Dibaca SETELAH logoutOtherDevices: hash yang berlaku adalah hasil rehash, bukan yang disimpan di atas.
        $request->session()->put('password_hash_'.Auth::getDefaultDriver(), $user->getAuthPassword());
    }
}
