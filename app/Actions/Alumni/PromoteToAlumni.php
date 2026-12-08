<?php

namespace App\Actions\Alumni;

use App\Models\User;
use App\Support\AdminInvitations;
use App\Support\AuditLog;
use Illuminate\Support\Str;

/**
 * Satu-satunya tempat aturan "jadikan alumni": akun non-admin harus punya role alumni
 * (akun admin/super-admin sengaja tidak diberi role itu, lihat ensureRole), dan akun baru
 * dibuat dengan password acak yang TIDAK PERNAH ditampilkan atau dikirim ke siapa pun.
 * Pemilik akun mengatur sendiri passwordnya lewat link undangan (lihat undang()).
 *
 * Dipakai oleh promosi pendaftar (PesanProgramController) dan pembuatan kode
 * referral (ReferralCodeController).
 */
class PromoteToAlumni
{
    /**
     * Cari akun berdasarkan email; bila belum ada, buat dengan password acak yang tidak diketahui siapa pun.
     *
     * @param  string  $sumber  asal akun, untuk log aktivitas (mis. 'promosi_pendaftar', 'kode_referral')
     * @return array{0: User, 1: bool} akun, dan true bila akun BARU dibuat (perlu diundang lewat undang())
     */
    public function forEmail(string $name, string $email, string $sumber = 'promosi_pendaftar'): array
    {
        $existing = User::where('email', $email)->first();

        if ($existing) {
            return [$this->ensureRole($existing), false];
        }

        // Password acak panjang, di-hash oleh cast 'hashed' pada model User, dan tidak dikembalikan ke
        // pemanggil: admin tidak boleh pernah memegang password alumni.
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Str::random(40),
            'email_verified_at' => now(),
        ]);
        $user->assignRole('alumni');

        AuditLog::record('user_dibuat', $user, ['role' => 'alumni', 'sumber' => $sumber]);

        return [$user, true];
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

    /**
     * Undang akun alumni BARU mengatur password sendiri: kirim email berisi link (broker `invites`, 24 jam).
     *
     * Dipanggil SETELAH transaksi pembuatan akun selesai, supaya kegagalan email tidak membatalkan akun
     * dan token tidak dibuat untuk akun yang belum tersimpan. Bila email gagal, link dikembalikan sekali
     * untuk ditampilkan ke admin sebagai fallback "Salin link" (link kedaluwarsa, BUKAN password).
     * Yang dicatat ke log aktivitas hanya kejadiannya; URL/token tidak pernah.
     *
     * @return array{terkirim: bool, link: ?string, berlaku_menit: int}
     */
    public function undang(User $user, ?User $oleh = null): array
    {
        $berlaku = AdminInvitations::expireMinutes();

        try {
            if (AdminInvitations::send($user, $oleh)) {
                AuditLog::record('undangan_dikirim', $user, ['role' => 'alumni']);

                return ['terkirim' => true, 'link' => null, 'berlaku_menit' => $berlaku];
            }

            AuditLog::record('undangan_gagal_dikirim', $user, ['role' => 'alumni']);

            // Token baru mencabut token yang gagal terkirim tadi (tidak pernah sampai ke siapa pun).
            $link = AdminInvitations::createUrl($user);
            AuditLog::record('undangan_link_disalin', $user);

            return ['terkirim' => false, 'link' => $link, 'berlaku_menit' => $berlaku];
        } catch (\Throwable $e) {
            // Akun sudah tersimpan; jangan gagalkan permintaan. Admin diarahkan ke tombol di daftar user.
            report($e);

            return ['terkirim' => false, 'link' => null, 'berlaku_menit' => $berlaku];
        }
    }
}
