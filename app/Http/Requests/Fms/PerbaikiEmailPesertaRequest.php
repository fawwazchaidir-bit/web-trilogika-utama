<?php

namespace App\Http\Requests\Fms;

use App\Services\Fms\FmsPayloadBuilder;

/**
 * Form "Perbaiki email peserta": hanya super-admin. Bentuk isian diperiksa di sini; aturan email yang sama dengan payload
 * FMS (FmsPayloadBuilder::normalkanEmail) diperiksa lagi di FmsPenanganan, jadi alamat yang lolos di sini tetapi akan
 * ditolak FMS tetap tidak tersimpan. Pemeriksaan DNS sengaja tidak dipakai: tidak ada panggilan jaringan dari request ini.
 */
class PerbaikiEmailPesertaRequest extends FmsAksiRequest
{
    public function authorize(): bool
    {
        return $this->hanyaSuperAdmin();
    }

    public function rules(): array
    {
        return $this->aturanDasar() + [
            'email' => ['required', 'string', 'email:rfc', 'max:'.FmsPayloadBuilder::MAKS_EMAIL],
        ];
    }

    public function email(): string
    {
        return trim((string) $this->validated('email'));
    }
}
