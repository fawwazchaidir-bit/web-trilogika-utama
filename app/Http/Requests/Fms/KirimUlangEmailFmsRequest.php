<?php

namespace App\Http\Requests\Fms;

use App\Models\FmsOutbox;

/**
 * Tombol "Kirim ulang email": admin dan super-admin. Bila email sudah pernah terkirim, kotak konfirmasi wajib dicentang
 * (email ganda ke peserta harus keputusan sadar); aturan itu diperiksa di sini dan lagi di FmsPenanganan.
 */
class KirimUlangEmailFmsRequest extends FmsAksiRequest
{
    public function authorize(): bool
    {
        return $this->staf();
    }

    public function rules(): array
    {
        $sudahTerkirim = $this->baris()->email_sent_at !== null && $this->baris()->status_sinkron === FmsOutbox::SENT;

        return $this->aturanDasar() + [
            'konfirmasi' => $sudahTerkirim ? ['accepted'] : ['nullable', 'boolean'],
        ];
    }

    /** Apakah admin mencentang konfirmasi? */
    public function dikonfirmasi(): bool
    {
        return $this->boolean('konfirmasi');
    }
}
