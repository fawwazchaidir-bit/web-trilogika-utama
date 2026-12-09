<?php

namespace App\Http\Requests\Pembayaran;

/**
 * Ubah tanggal bayar dan/atau nominal satu pembayaran dari halaman rekonsiliasi (POST
 * admin.pembayaran.rekonsiliasi.koreksi): hanya super-admin, alasan wajib. Hanya bentuk isian yang diperiksa di sini;
 * aturan bisnis (total tidak melebihi tagihan, bukan pembayaran Midtrans, bukan baris void) milik PembayaranService.
 *
 * Isian tersembunyi `_baris` (id pembayaran) tidak divalidasi: ia ikut tersimpan sebagai isian lama saat validasi gagal
 * sehingga halaman tahu baris mana yang harus dibuka kembali beserta pesan kesalahannya.
 */
class KoreksiPembayaranRequest extends PembayaranFormRequest
{
    public function authorize(): bool
    {
        return $this->hanyaSuperAdmin();
    }

    /** Validasi gagal kembali ke daftar rekonsiliasi, bukan ke URL sebelumnya yang bisa saja halaman lain. */
    protected function getRedirectUrl(): string
    {
        return route('admin.pembayaran.rekonsiliasi.index');
    }

    public function rules(): array
    {
        // Metode dan bukti tidak berubah pada koreksi; yang diubah hanya nominal dan tanggal.
        $aturan = $this->aturanBayar(metodeWajib: false, buktiBoleh: false);

        return [
            'nominal' => $aturan['nominal'],
            'dibayar_at' => $aturan['dibayar_at'],
            'alasan' => ['required', 'string', 'max:500'],
        ];
    }

    public function nominal(): int
    {
        return (int) $this->validated('nominal');
    }

    public function dibayarAt(): string
    {
        return (string) $this->validated('dibayar_at');
    }

    public function alasan(): string
    {
        return trim((string) $this->validated('alasan'));
    }
}
