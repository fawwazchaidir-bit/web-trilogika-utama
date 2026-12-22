<?php

namespace App\Http\Requests\Fms;

use App\Services\Fms\FmsPenanganan;

/** Tombol "Tandai ditangani manual": hanya super-admin, alasan wajib. */
class TandaiSelesaiFmsRequest extends FmsAksiRequest
{
    public function authorize(): bool
    {
        return $this->hanyaSuperAdmin();
    }

    public function rules(): array
    {
        return $this->aturanDasar() + [
            'alasan' => ['required', 'string', 'min:'.FmsPenanganan::MIN_ALASAN, 'max:'.FmsPenanganan::MAKS_ALASAN],
        ];
    }

    public function alasan(): string
    {
        return trim((string) $this->validated('alasan'));
    }
}
