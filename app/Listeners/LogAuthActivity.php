<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;

/**
 * Catat otentikasi ke log "auth".
 *
 * Hanya akun admin/super-admin yang dicatat (login alumni/guest membuat tabel cepat membengkak),
 * kecuali login_gagal yang dicatat untuk email apa pun supaya serangan tebak-password terlihat.
 * Password TIDAK PERNAH dicatat: dari event Failed hanya email yang diambil.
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
        AuditLog::record('login_gagal', null, [
            'email' => (string) ($event->credentials['email'] ?? ''),
            'akun_ditemukan' => $event->user !== null,
        ], 'auth', null);
    }

    public function handleLockout(Lockout $event): void
    {
        $email = (string) $event->request->input('email', '');
        $user = $email !== '' ? User::where('email', $email)->first() : null;

        if ($user && $this->isStaff($user)) {
            AuditLog::record('login_terkunci', $user, ['email' => $email], 'auth', $user);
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
