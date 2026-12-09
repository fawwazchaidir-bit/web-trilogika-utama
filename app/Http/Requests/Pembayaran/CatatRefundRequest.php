<?php

namespace App\Http\Requests\Pembayaran;

use App\Models\PembayaranPesanan;
use Illuminate\Support\Arr;

/**
 * Catat refund dari panel Pembayaran (POST admin.pesan-program.pembayaran.refund): hanya super-admin, alasan wajib.
 * Tanggal bayar kosong = hari ini, metode boleh kosong (lihat PembayaranService). Nominal maksimal total yang sudah
 * dibayar; batas itu diperiksa service di dalam kunci transaksi.
 */
class CatatRefundRequest extends PembayaranFormRequest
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
        // Catatan bebas diganti alasan (wajib); catatan refund = alasannya.
        $aturan = $this->aturanBayar(tanggalWajib: false, metodeWajib: false);
        unset($aturan['catatan']);

        return $aturan + ['alasan' => ['required', 'string', 'max:500']];
    }

    public function nominal(): int
    {
        return (int) $this->validated('nominal');
    }

    public function alasan(): string
    {
        return trim((string) $this->validated('alasan'));
    }

    /**
     * Isian opsional untuk PembayaranService::catatRefund (tanggal, metode, kwitansi, bukti). Nominal dan alasan dikirim
     * sebagai argumen sendiri.
     *
     * @return array<string, mixed>
     */
    public function dataTambahan(): array
    {
        return array_filter(
            Arr::only($this->dataBayar(PembayaranPesanan::JENIS_REFUND), ['dibayar_at', 'metode', 'no_kwitansi', 'bukti_bayar']),
            fn ($nilai) => $nilai !== null,
        );
    }
}
