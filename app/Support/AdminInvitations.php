<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\AdminInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/**
 * Membuat link undangan (broker `invites`, 24 jam) dan mengirimkannya lewat email.
 *
 * Link berisi token sekali pakai, bukan password. Token lama untuk email yang sama otomatis
 * tertimpa saat dibuat ulang, sehingga "kirim ulang" dan "salin link" selalu mencabut link sebelumnya.
 *
 * Undangan hanya untuk akun yang BELUM mengatur password. Begitu password akun ditetapkan lewat jalur apa pun
 * (link undangan, Lupa Password, profil, tinker), link undangan yang masih beredar harus mati: pencabutannya
 * dipasang terpusat di model User (lihat User::booted), bukan di tiap jalur.
 */
class AdminInvitations
{
    public const BROKER = 'invites';

    /**
     * Buat token baru dan kembalikan URL set-password yang siap dikirim/disalin.
     *
     * @throws \LogicException bila akun sudah mengatur password (tidak boleh ada undangan baru untuk akun aktif)
     */
    public static function createUrl(User $user): string
    {
        if ($user->password_set_at !== null) {
            throw new \LogicException('Undangan hanya untuk akun yang belum mengatur password.');
        }

        $token = Password::broker(self::BROKER)->createToken($user);

        return route('password.reset', [
            'token' => $token,
            'email' => $user->email,
            'invite' => 1,
        ]);
    }

    /**
     * Undangan masih boleh dipakai pada akun ini: password belum pernah ditetapkan dan akun tidak ter-suspend.
     * Pemeriksaan ini terpisah dari token supaya undangan yang tersisa (mis. password_set_at diisi lewat SQL
     * tanpa melewati event model) tetap ditolak.
     */
    public static function isRedeemable(User $user): bool
    {
        return $user->password_set_at === null && ! $user->isSuspended();
    }

    /**
     * Apakah link undangan (email + token) masih bisa dipakai. Dipakai halaman set password untuk memutuskan
     * perlu tidaknya menampilkan form. Semua penyebab "tidak bisa" (akun tidak ada, sudah aktif, ter-suspend,
     * token salah, kedaluwarsa, sudah dicabut) menghasilkan jawaban yang sama supaya status akun tidak terbuka.
     */
    public static function isUsable(string $email, string $token): bool
    {
        $user = User::where('email', $email)->first();

        return $user !== null
            && self::isRedeemable($user)
            && Password::broker(self::BROKER)->tokenExists($user, $token);
    }

    /** Cabut token undangan untuk email-email ini (kunci tabel token adalah email). */
    public static function revoke(string ...$emails): void
    {
        self::hapusToken(self::BROKER, $emails);
    }

    /**
     * Cabut SEMUA link atur-password yang beredar untuk email-email ini: undangan (24 jam) dan Lupa Password
     * (60 menit). Dipanggil saat password, email, atau status suspend akun berubah, atau akun dihapus.
     */
    public static function revokeAll(string ...$emails): void
    {
        self::hapusToken(self::BROKER, $emails);
        self::hapusToken('users', $emails);
    }

    /**
     * Ambil (hapus) token milik email ini dengan SATU pernyataan DELETE dan beri tahu apakah barisnya memang masih
     * ada. Pemeriksaan "token cocok" lalu "hapus token" yang terpisah tidak cukup: dua request dengan token sama
     * bisa sama-sama lolos pemeriksaan. DELETE hanya menghapus satu kali, jadi hanya satu request yang mendapat
     * true; yang lain (false) harus berhenti dan tidak boleh menetapkan password.
     */
    public static function klaim(string $broker, string $email): bool
    {
        return self::hapusToken($broker, [$email]) > 0;
    }

    /**
     * @param  array<int, string>  $emails
     * @return int jumlah baris token yang terhapus
     */
    private static function hapusToken(string $broker, array $emails): int
    {
        $emails = array_values(array_unique(array_filter($emails, fn ($e) => $e !== '')));

        if ($emails === []) {
            return 0;
        }

        return DB::table(config("auth.passwords.{$broker}.table"))->whereIn('email', $emails)->delete();
    }

    public static function expireMinutes(): int
    {
        return (int) config('auth.passwords.'.self::BROKER.'.expire', 1440);
    }

    /**
     * Kirim undangan. Mengembalikan true bila email berhasil diserahkan ke mailer; false bila gagal
     * (SMTP mati, dll.), supaya pemanggil bisa menawarkan fallback "Salin link undangan".
     */
    public static function send(User $user, ?User $invitedBy = null): bool
    {
        try {
            $user->notify(new AdminInvitation(
                self::createUrl($user),
                ucfirst((string) ($user->getRoleNames()->first() ?? 'user')),
                self::expireMinutes(),
                $invitedBy?->name,
            ));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
