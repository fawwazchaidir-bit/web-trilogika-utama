<?php

namespace App\Http\Requests\Fms;

/** Tombol "Bangun ulang & kirim" (payload dibangun dari data terkini): hanya super-admin. */
class BangunUlangFmsRequest extends FmsAksiRequest
{
    public function authorize(): bool
    {
        return $this->hanyaSuperAdmin();
    }

    public function rules(): array
    {
        return $this->aturanDasar();
    }
}
