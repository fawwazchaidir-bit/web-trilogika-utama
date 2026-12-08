<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Undangan akun baru: berisi tombol "Atur Password" ke halaman reset password dengan token dari
 * broker `invites` (berlaku 24 jam). Password tidak pernah dikirim lewat email.
 */
class AdminInvitation extends Notification
{
    public function __construct(
        public string $url,
        public string $roleLabel = 'Admin',
        public int $expireMinutes = 1440,
        public ?string $invitedBy = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $jam = (int) round($this->expireMinutes / 60);
        $staf = in_array(strtolower($this->roleLabel), ['admin', 'super-admin'], true);
        $judul = $staf ? 'Undangan Admin Trilogika Edutama' : 'Undangan Akun Trilogika Edutama';

        // Staf minta kirim ulang ke super-admin; alumni/pengguna lain tidak punya jalur itu, jadi mereka
        // diarahkan ke "Lupa password" di halaman login untuk meminta link baru sendiri.
        $bilaKedaluwarsa = $staf
            ? 'minta super-admin mengirim ulang undangan.'
            : 'gunakan "Lupa password" di halaman login untuk meminta link baru.';

        $mail = (new MailMessage)
            ->subject($judul)
            ->greeting('Halo, '.($notifiable->name ?? '').'!')
            ->line('Anda diundang untuk bergabung di Trilogika Edutama sebagai **'.$this->roleLabel.'**'
                .($this->invitedBy ? ' oleh '.$this->invitedBy : '').'.')
            ->line('Klik tombol di bawah ini untuk mengatur password Anda sendiri. Setelah itu Anda bisa langsung masuk.')
            ->action('Atur Password', $this->url)
            ->line('Link ini berlaku '.$jam.' jam dan hanya bisa dipakai untuk mengatur password. Jika sudah kedaluwarsa, '.$bilaKedaluwarsa)
            ->line('Jika Anda tidak merasa diundang, abaikan email ini.');

        return $mail->salutation('Salam, Trilogika Edutama');
    }
}
