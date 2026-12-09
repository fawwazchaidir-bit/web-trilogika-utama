<?php

namespace App\Http\Requests\Pembayaran;

/**
 * Konfirmasi "tanggal dan nominal sudah benar" (POST admin.pembayaran.rekonsiliasi.konfirmasi): hanya super-admin.
 * Tidak ada isian; kelas ini ada supaya hak akses dikunci dua lapis (middleware route dan di sini), sama dengan aksi
 * pembayaran khusus super-admin yang lain.
 */
class KonfirmasiRekonsiliasiRequest extends PembayaranFormRequest
{
    public function authorize(): bool
    {
        return $this->hanyaSuperAdmin();
    }

    public function rules(): array
    {
        return [];
    }
}
