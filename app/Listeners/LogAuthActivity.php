<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\AuditLog;
use App\Support\AuthLogLimiter;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;

/**
 * Catat otentikasi ke log "auth".
 *
 * Hanya akun admin/super-admin yang dicatat (login alumni/guest membuat tabel cepat membengkak),
 * kecuali login_gagal yang dicatat untuk email apa pun supaya serangan tebak-password terlihat.
 * Password TIDAK PERNAH dicatat: dari event Failed hanya email yang diambil.
 *
 * login_gagal dan login_terkunci bisa dipicu siapa pun tanpa login, jadi penulisannya dibatasi (lihat
 * AuthLogLimiter dan config/audit.php): percobaan di atas batas dihitung di baris ringkasan, bukan ditulis satu per satu.
 */
class LogAuthActivity
{
    public const STAFF_ROLES = ['admin', 'super-admin'];

    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'handleLogin',
            Logout::class => 'handleLogout',
            Failed::class => 'handleFailed',
            Lockout::class => 'handleLockout',
            PasswordReset::class => 'handlePasswordReset',
        ];
    }

    public function handleLogin(Login $event): void
    {
        $this->recordForStaff('login', $event->user);
    }

    public function handleLogout(Logout $event): void
    {
        $this->recordForStaff('logout', $event->user);
    }

    public function handleFailed(Failed $event): void
    {
        $akunStaff = $event->user instanceof User && $this->isStaff($event->user);

        if (! AuthLogLimiter::reserve($akunStaff ? AuthLogLimiter::KELOMPOK_STAFF : AuthLogLimiter::KELOMPOK_UMUM, AuditLog::ip())) {
            return;
        }

        AuditLog::record('login_gagal', null, [
            // Bukan isian mentah: kolom email sering terisi password yang salah diketik, atau string raksasa.
            'email' => AuthLogLimiter::emailUntukLog($event->credentials['email'] ?? ''),
            'akun_ditemukan' => $event->user !== null,
        ], 'auth', null);
    }

    public function handleLockout(Lockout $event): void
    {
        $input = $event->request->input('email', '');
        $email = is_string($input) && strlen($input) <= 255 ? $input : '';
        $user = $email !== '' ? User::where('email', $email)->first() : null;

        if (! $user || ! $this->isStaff($user)) {
            return;
        }

        $ip = AuditLog::ip();

        // Selama terkunci, setiap percobaan memicu event ini lagi: cukup satu baris per akun + IP per menit,
        // sisanya dihitung di ringkasan.
        $kunci = 'audit:auth:terkunci:'.sha1(strtolower($email).'|'.$ip).':'.now()->format('YmdHi');
        if (! Cache::add($kunci, 1, 120)) {
            AuthLogLimiter::ringkas(AuthLogLimiter::KELOMPOK_STAFF, $ip);

            return;
        }

        if (AuthLogLimiter::reserve(AuthLogLimiter::KELOMPOK_STAFF, $ip)) {
            AuditLog::record('login_terkunci', $user, ['email' => AuthLogLimiter::emailUntukLog($email)], 'auth', $user);
        }
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $this->recordForStaff('password_direset', $event->user);
    }

    private function recordForStaff(string $name, $user): void
    {
        if ($user instanceof User && $this->isStaff($user)) {
            AuditLog::record($name, $user, [], 'auth', $user);
        }
    }

    private function isStaff(User $user): bool
    {
        return $user->hasAnyRole(self::STAFF_ROLES);
    }
}
