<?php

namespace App\Exceptions;

use App\Support\Rupiah;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Kegagalan BISNIS pencatatan pembayaran (bukan kegagalan sistem): nominal melebihi sisa tagihan, pesanan sudah batal,
 * aksi khusus super-admin, dan sejenisnya. Pesannya berbahasa Indonesia dan aman langsung ditampilkan ke admin.
 *
 * Pemanggil (controller, action pendaftar manual) cukup menangkap exception ini:
 *  - $e->getMessage() : teks siap tampil;
 *  - $e->field        : nama field form yang bermasalah (nominal, dibayar_at, jenis, metode, alasan, bukti_bayar, pesanan);
 *  - $e->httpStatus   : 403 untuk aksi tanpa wewenang, selain itu 422;
 *  - $e->toValidationException() : bentuk siap pakai untuk redirect back()->withErrors().
 *
 * Penolakan tidak pernah meninggalkan perubahan: service melemparnya di dalam transaksi sebelum ada baris yang ditulis.
 */
class PembayaranDitolak extends RuntimeException
{
    public const KODE_TIDAK_BERWENANG = 'tidak_berwenang';

    public const KODE_DATA_TIDAK_VALID = 'data_tidak_valid';

    public const KODE_MELEBIHI_SISA = 'melebihi_sisa';

    public const KODE_STATUS_PESANAN = 'status_pesanan';

    public const KODE_ATURAN_JENIS = 'aturan_jenis';

    public const KODE_ALASAN_WAJIB = 'alasan_wajib';

    public const KODE_TIDAK_DITEMUKAN = 'tidak_ditemukan';

    public function __construct(
        string $message,
        public readonly string $field = 'pembayaran',
        public readonly string $kode = self::KODE_DATA_TIDAK_VALID,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message);
    }

    public function toValidationException(): ValidationException
    {
        return ValidationException::withMessages([$this->field => $this->getMessage()]);
    }

    public static function tidakBerwenang(string $aksi = 'Aksi ini'): self
    {
        return new self($aksi.' hanya boleh dilakukan super-admin.', 'pembayaran', self::KODE_TIDAK_BERWENANG, 403);
    }

    public static function nominalTidakValid(): self
    {
        return new self('Nominal harus berupa angka bulat lebih dari Rp 0.', 'nominal');
    }

    public static function melebihiSisa(int $sisa): self
    {
        return new self('Nominal melebihi sisa tagihan ('.Rupiah::format($sisa).').', 'nominal', self::KODE_MELEBIHI_SISA);
    }

    public static function refundMelebihiDibayar(int $totalDibayar): self
    {
        return new self('Nominal refund melebihi total yang sudah dibayar ('.Rupiah::format($totalDibayar).').', 'nominal', self::KODE_MELEBIHI_SISA);
    }

    public static function tanggalMasaDepan(): self
    {
        return new self('Tanggal bayar tidak boleh di masa depan.', 'dibayar_at');
    }

    /** Dipakai juga oleh Form Request supaya pesan di form dan di service tidak berbeda. */
    public const PESAN_TANGGAL_TERLALU_LAMA = 'Tanggal bayar tidak boleh sebelum 1 Januari 2000.';

    public static function tanggalTerlaluLama(): self
    {
        return new self(self::PESAN_TANGGAL_TERLALU_LAMA, 'dibayar_at');
    }

    public static function tanggalTidakValid(): self
    {
        return new self('Tanggal bayar tidak valid.', 'dibayar_at');
    }

    public static function alasanWajib(string $label = 'Alasan'): self
    {
        return new self($label.' wajib diisi.', 'alasan', self::KODE_ALASAN_WAJIB);
    }

    public static function aturanJenis(string $pesan, string $field = 'jenis'): self
    {
        return new self($pesan, $field, self::KODE_ATURAN_JENIS);
    }

    public static function statusPesanan(string $pesan): self
    {
        return new self($pesan, 'pesanan', self::KODE_STATUS_PESANAN);
    }

    public static function tidakDitemukan(string $pesan): self
    {
        return new self($pesan, 'pesanan', self::KODE_TIDAK_DITEMUKAN, 404);
    }
}
