<?php

namespace App\Actions\Alumni;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Satu-satunya tempat aturan "jadikan alumni": akun non-admin harus punya role alumni
 * (akun admin/super-admin sengaja tidak diberi role itu, lihat ensureRole), dan akun
 * baru dibuat dengan password acak 8 karakter yang sudah terverifikasi.
 *
 * Dipakai oleh promosi pendaftar (PesanProgramController) dan pembuatan kode
 * referral (ReferralCodeController).
 */
class PromoteToAlumni
{
    /**
     * Cari akun berdasarkan email; bila belum ada, buat dengan password acak.
     *
     * @return array{0: User, 1: ?string} akun dan password polos (null bila akun sudah ada)
     */
    public function forEmail(string $name, string $email): array
    {
        $existing = User::where('email', $email)->first();

        if ($existing) {
            return [$this->ensureRole($existing), null];
        }

        $password = Str::random(8);
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
        ]);
        $user->assignRole('alumni');

        return [$user, $password];
    }

    /**
     * Pastikan akun yang sudah ada punya role alumni. Akun admin/super-admin tidak diberi role
     * alumni: dulu akun admin yang dipakai uji pesan jadi selalu mendarat di /alumni saat login.
     */
    public function ensureRole(User $user): User
    {
        if ($user->hasAnyRole(['admin', 'super-admin'])) {
            return $user;
        }

        if (! $user->hasRole('alumni')) {
            $user->assignRole('alumni');
        }

        return $user;
    }
}
