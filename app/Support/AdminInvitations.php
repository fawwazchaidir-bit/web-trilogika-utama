<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\AdminInvitation;
use Illuminate\Support\Facades\Password;

/**
 * Membuat link undangan (broker `invites`, 24 jam) dan mengirimkannya lewat email.
 *
 * Link berisi token sekali pakai, bukan password. Token lama untuk email yang sama otomatis
 * tertimpa saat dibuat ulang, sehingga "kirim ulang" dan "salin link" selalu mencabut link sebelumnya.
 */
class AdminInvitations
{
    public const BROKER = 'invites';

    /** Buat token baru dan kembalikan URL set-password yang siap dikirim/disalin. */
    public static function createUrl(User $user): string
    {
        $token = Password::broker(self::BROKER)->createToken($user);

        return route('password.reset', [
            'token' => $token,
            'email' => $user->email,
            'invite' => 1,
        ]);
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
