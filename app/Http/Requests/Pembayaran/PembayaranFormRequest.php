<?php

namespace App\Http\Requests\Pembayaran;

use App\Exceptions\PembayaranDitolak;
use App\Models\PembayaranPesanan;
use App\Services\Payment\PembayaranService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Dasar semua form pembayaran admin. Menyatukan aturan isian (nominal, tanggal, metode, kwitansi, catatan, bukti) dan
 * pesan Indonesianya, supaya form tombol status di halaman edit dan form "Catat Pembayaran" di halaman detail tidak
 * berbeda aturan. Aturan BISNIS (melebihi sisa, jenis yang boleh, status pesanan) tetap milik PembayaranService; di sini
 * hanya bentuk isian.
 *
 * Aturan batas yang sengaja dibuat sama dengan service: bukti maks 2 MB (PembayaranService::MAKS_BUKTI_KB) dan hanya
 * jpg/jpeg/png/pdf. Tipe diperiksa dari ISI berkas (mimes), bukan dari nama berkas yang dikirim browser.
 */
abstract class PembayaranFormRequest extends FormRequest
{
    /**
     * Parameter route (model hasil route model binding). Lewat parameter() agar tidak terbaca pemindai nama route
     * (RouteStructureTest) sebagai pemanggilan nama route.
     */
    protected function parameterRute(string $nama): mixed
    {
        return $this->route()?->parameter($nama);
    }

    /** Hanya super-admin; dipakai form yang aksinya khusus super-admin (void, refund, anggap lunas). */
    protected function hanyaSuperAdmin(): bool
    {
        return (bool) $this->user()?->hasRole('super-admin');
    }

    /**
     * Admin mengetik nominal seperti "1.500.000" atau "Rp 1.500.000". Titik di sini pemisah ribuan (format Indonesia),
     * bukan desimal. Bentuk yang tidak dikenal dibiarkan apa adanya dan ditolak aturan integer.
     */
    protected function prepareForValidation(): void
    {
        $nominal = $this->input('nominal');

        if (is_string($nominal) && preg_match('/^\s*(?:Rp\.?\s*)?(\d{1,3}(?:\.\d{3})+|\d+)\s*$/i', $nominal, $m) === 1) {
            $this->merge(['nominal' => str_replace('.', '', $m[1])]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function aturanBayar(bool $nominalWajib = true, bool $tanggalWajib = true, bool $metodeWajib = true, bool $buktiBoleh = true): array
    {
        $aturan = [
            'nominal' => [$nominalWajib ? 'required' : 'nullable', 'integer', 'min:1', 'max:999999999999'],
            'dibayar_at' => [$tanggalWajib ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.PembayaranService::TANGGAL_TERAWAL, 'before_or_equal:today'],
            'metode' => [$metodeWajib ? 'required' : 'nullable', 'string', Rule::in(PembayaranPesanan::METODE_MANUAL)],
            'no_kwitansi' => ['nullable', 'string', 'max:100'],
            'catatan' => ['nullable', 'string', 'max:2000'],
        ];

        if ($buktiBoleh) {
            $aturan['bukti_bayar'] = ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:'.PembayaranService::MAKS_BUKTI_KB];
        }

        return $aturan;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'nominal.required' => 'Nominal wajib diisi.',
            'nominal.integer' => 'Nominal harus berupa angka bulat tanpa desimal, mis. 1500000.',
            'nominal.min' => 'Nominal harus lebih dari Rp 0.',
            'nominal.max' => 'Nominal terlalu besar.',
            'dibayar_at.required' => 'Tanggal bayar wajib diisi.',
            'dibayar_at.date_format' => 'Tanggal bayar tidak valid.',
            'dibayar_at.before_or_equal' => 'Tanggal bayar tidak boleh di masa depan.',
            'dibayar_at.after_or_equal' => PembayaranDitolak::PESAN_TANGGAL_TERLALU_LAMA,
            'metode.required' => 'Metode pembayaran wajib dipilih.',
            'metode.in' => 'Metode pembayaran tidak valid (tunai, transfer langsung, EDC, atau lainnya).',
            'no_kwitansi.max' => 'Nomor kwitansi maksimal 100 karakter.',
            'catatan.max' => 'Catatan maksimal 2000 karakter.',
            'alasan.required' => 'Alasan wajib diisi.',
            'alasan.max' => 'Alasan maksimal 500 karakter.',
            'bukti_bayar.file' => 'Bukti pembayaran harus berupa berkas.',
            'bukti_bayar.mimes' => 'Bukti pembayaran harus berupa berkas JPG, PNG, atau PDF.',
            'bukti_bayar.max' => 'Bukti pembayaran maksimal '.(PembayaranService::MAKS_BUKTI_KB / 1024).' MB.',
            'bukti_bayar.uploaded' => 'Bukti pembayaran gagal diunggah. Pastikan ukurannya maksimal '.(PembayaranService::MAKS_BUKTI_KB / 1024).' MB.',
        ];
    }

    /**
     * Data siap pakai untuk PembayaranService::catat(). Hanya kunci yang sudah lolos validasi yang dibawa; jenis ditentukan
     * pemanggil (bukan dari browser, kecuali form yang memang menyediakan pilihan jenis).
     *
     * @return array<string, mixed>
     */
    protected function dataBayar(string $jenis): array
    {
        $valid = $this->validated();
        $bukti = $valid['bukti_bayar'] ?? null;

        return [
            'jenis' => $jenis,
            'nominal' => $valid['nominal'] ?? null,
            'dibayar_at' => $valid['dibayar_at'] ?? null,
            'metode' => $valid['metode'] ?? null,
            'no_kwitansi' => $valid['no_kwitansi'] ?? null,
            'catatan' => $valid['catatan'] ?? null,
            'bukti_bayar' => $bukti instanceof UploadedFile ? $bukti : null,
        ];
    }
}
