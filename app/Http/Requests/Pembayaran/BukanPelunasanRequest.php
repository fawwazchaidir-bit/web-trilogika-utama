<?php

namespace App\Http\Requests\Pembayaran;

/**
 * Aksi "Bukan pelunasan (harga program naik)" pada halaman rekonsiliasi (POST
 * admin.pembayaran.rekonsiliasi.bukan-pelunasan): hanya super-admin, alasan wajib. Hanya bentuk isian yang diperiksa di
 * sini; aturan bisnis (hanya baris pelunasan hasil backfill yang menunggu rekonsiliasi, harus ada pembayaran lain yang
 * berlaku) milik PembayaranService::bukanPelunasan.
 *
 * Isian tersembunyi `_baris` (id pembayaran) tidak divalidasi: ia ikut tersimpan sebagai isian lama saat validasi gagal
 * sehingga halaman tahu baris mana yang harus dibuka kembali beserta pesan kesalahannya.
 */
class BukanPelunasanRequest extends PembayaranFormRequest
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
        return ['alasan' => ['required', 'string', 'max:500']];
    }

    public function alasan(): string
    {
        return trim((string) $this->validated('alasan'));
    }
}
