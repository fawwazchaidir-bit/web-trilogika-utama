<?php

namespace App\Http\Requests\Pembayaran;

use App\Models\PembayaranPesanan;
use Illuminate\Validation\Rule;

/**
 * Form "Catat Pembayaran" di panel Pembayaran halaman detail pesanan (POST admin.pesan-program.pembayaran.store).
 * Admin dan super-admin. Jenis yang boleh dipilih hanya dp, penuh, pelunasan; refund punya form dan hak akses sendiri.
 * Boleh atau tidaknya jenis itu untuk pesanan ini (mis. DP hanya yang pertama) diputuskan PembayaranService.
 */
class CatatPembayaranRequest extends PembayaranFormRequest
{
    public const JENIS_BOLEH = [
        PembayaranPesanan::JENIS_DP,
        PembayaranPesanan::JENIS_PENUH,
        PembayaranPesanan::JENIS_PELUNASAN,
    ];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** Error validasi kembali ke halaman detail (panel), bukan ke halaman sebelumnya yang bisa saja berbeda. */
    protected function getRedirectUrl(): string
    {
        return route('admin.pesan-program.show', $this->parameterRute('pesanProgram'));
    }

    public function rules(): array
    {
        return ['jenis' => ['required', 'string', Rule::in(self::JENIS_BOLEH)]] + $this->aturanBayar();
    }

    public function messages(): array
    {
        return parent::messages() + [
            'jenis.required' => 'Jenis pembayaran wajib dipilih.',
            'jenis.in' => 'Jenis pembayaran tidak valid (DP, pembayaran penuh, atau pelunasan).',
        ];
    }

    /** @return array<string, mixed> */
    public function dataPembayaran(): array
    {
        return $this->dataBayar($this->validated('jenis'));
    }
}
