<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Password;

/**
 * Reset password oleh admin: membuat link reset (broker `users`, 60 menit) lalu mengirimnya
 * ke email pemilik akun. Admin TIDAK PERNAH membuat atau melihat password pengguna.
 *
 * Satu pintu untuk tombol "Kirim link reset" di daftar user dan reset alumni, termasuk pencatatan log.
 */
class PasswordResetLinks
{
    public const BROKER = 'users';

    public static function expireMinutes(): int
    {
        return (int) config('auth.passwords.'.self::BROKER.'.expire', 60);
    }

    /**
     * Alasan akun tidak boleh dikirimi link reset, atau null bila boleh.
     */
    public static function tolak(User $user): ?string
    {
        if ($user->isSuspended()) {
            return 'Akun ter-suspend. Aktifkan kembali dulu sebelum mengirim link reset.';
        }

        if ($user->isAwaitingActivation()) {
            return 'Akun belum aktivasi. Gunakan "Kirim Ulang Undangan" supaya pemilik akun mengatur password pertamanya.';
        }

        return null;
    }

    /** Buat token baru (mencabut token reset sebelumnya) dan kembalikan URL reset. */
    public static function createUrl(User $user): string
    {
        $token = Password::broker(self::BROKER)->createToken($user);

        return route('password.reset', ['token' => $token, 'email' => $user->email]);
    }

    /**
     * Kirim link reset lewat email. Mengembalikan null bila berhasil, atau pesan galat untuk ditampilkan.
     * Kejadian dicatat (tanpa token/URL): `reset_password_dikirim` atau `reset_password_gagal_dikirim`.
     */
    public static function kirim(User $user): ?string
    {
        if ($pesan = self::tolak($user)) {
            return $pesan;
        }

        try {
            $user->sendPasswordResetNotification(Password::broker(self::BROKER)->createToken($user));
        } catch (\Throwable $e) {
            report($e);
            AuditLog::record('reset_password_gagal_dikirim', $user, ['email' => $user->email]);

            return 'Email gagal terkirim. Periksa pengaturan SMTP, atau gunakan "Salin Link Reset".';
        }

        AuditLog::record('reset_password_dikirim', $user, ['email' => $user->email]);

        return null;
    }

    /**
     * Fallback bila email gagal: kembalikan URL reset untuk ditampilkan sekali. Hanya kejadiannya yang dicatat.
     *
     * @return array{url: string}|array{error: string}
     */
    public static function salin(User $user): array
    {
        if ($pesan = self::tolak($user)) {
            return ['error' => $pesan];
        }

        $url = self::createUrl($user);
        AuditLog::record('reset_password_link_disalin', $user, ['email' => $user->email]);

        return ['url' => $url];
    }
}
