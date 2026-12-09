<?php

namespace App\Http\Requests\Pembayaran;

/**
 * "Anggap lunas" dari panel Pembayaran (POST admin.pesan-program.pembayaran.anggap-lunas): sisa tagihan dijadikan
 * potongan harga. Hanya super-admin, alasan wajib.
 */
class AnggapLunasRequest extends PembayaranFormRequest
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
