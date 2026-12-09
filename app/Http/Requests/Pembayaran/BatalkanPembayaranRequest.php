<?php

namespace App\Http\Requests\Pembayaran;

/**
 * Void satu baris pembayaran (POST admin.pesan-program.pembayaran.batalkan): hanya super-admin, alasan wajib.
 */
class BatalkanPembayaranRequest extends PembayaranFormRequest
{
    public function authorize(): bool
    {
        return $this->hanyaSuperAdmin();
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.pesan-program.show', $this->parameterRute('pesanProgram'));
    }

    public function rules(): array
    {
        return ['alasan' => ['required', 'string', 'max:500']];
    }

    public function alasan(): string
    {
        return trim((string) $this->validated('alasan'));
    }
}
