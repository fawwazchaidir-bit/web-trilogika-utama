<?php

namespace App\Services\Fms;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Bahan isi email invoice/kwitansi ke peserta: hanya teks dan angka yang sudah dirapikan (satu baris, dipotong), tanpa
 * model dan tanpa PDF. Dibangun dari pesanan, baris buku pembayaran, dan PDF yang SUDAH diverifikasi (FmsPdf). Templat
 * Blade membaca objek ini saja, jadi templat tidak pernah menyentuh database (lazy loading dilarang di non-produksi) dan
 * tidak pernah menerima nilai mentah dari pendaftar.
 *
 * Isi yang berasal dari pendaftar (nama) dan admin (judul program) tetap dianggap TIDAK tepercaya: templat menaruhnya di
 * dalam blok HTML yang di-escape Blade (bukan teks Markdown), supaya nama seperti "[klik](https://...)" tidak menjadi
 * tautan di email resmi (lihat resources/views/emails/fms).
 */
final class FmsEmailIsi
{
    /** Panjang maksimum judul program di baris subjek email. */
    private const MAKS_JUDUL_SUBJEK = 70;

    public function __construct(
        public readonly string $namaPeserta,
        public readonly string $judulProgram,
        /** Rentang tanggal pelaksanaan, atau null (tidak berjadwal, atau belajar mandiri). */
        public readonly ?string $jadwal,
        public readonly string $jenisDokumen,
        public readonly ?string $nomorDokumen,
        /** "Pembayaran DP" atau "Pembayaran Penuh" (dari buku pembayaran, bukan dari jenis dokumen). */
        public readonly string $jenisPembayaran,
        public readonly int $nominal,
        public readonly int $biayaLayanan,
        public readonly ?CarbonInterface $dibayarPada,
    ) {}

    /**
     * @param  PesanProgram  $pesanan  relasi program dan schedule harus sudah dimuat (pembaca memuatnya dengan query eksplisit)
     */
    public static function dari(PesanProgram $pesanan, PembayaranPesanan $buku, FmsPdf $pdf, ?string $nomorCadangan = null): self
    {
        $nama = self::satuBaris((string) $pesanan->nama, 150);
        $judul = self::satuBaris((string) $pesanan->program?->title, 300);

        return new self(
            namaPeserta: $nama !== '' ? $nama : 'Peserta',
            judulProgram: $judul !== '' ? $judul : 'program pelatihan Anda',
            jadwal: self::jadwal($pesanan),
            jenisDokumen: $pdf->jenisDokumen,
            nomorDokumen: $pdf->nomorInvoice ?? $nomorCadangan,
            jenisPembayaran: $buku->frasaPembayaran(),
            nominal: (int) $buku->nominal,
            biayaLayanan: (int) ($buku->admin_fee ?? 0),
            dibayarPada: $buku->dibayar_at?->copy()->setTimezone(FmsKonfigurasi::ZONA),
        );
    }

    public function kwitansi(): bool
    {
        return $this->jenisDokumen === 'KWITANSI';
    }

    public function totalDibayar(): int
    {
        return $this->nominal + $this->biayaLayanan;
    }

    /** "Invoice 00457 - Judul program" / "Kwitansi 00457 - Judul program"; satu baris, judul dipotong. */
    public function subjek(): string
    {
        $dokumen = $this->kwitansi() ? 'Kwitansi' : 'Invoice';
        $awal = $this->nomorDokumen !== null ? $dokumen.' '.$this->nomorDokumen : $dokumen.' pembayaran';

        return $awal.' - '.Str::limit($this->judulProgram, self::MAKS_JUDUL_SUBJEK, '...');
    }

    /** Teks satu baris: spasi dan baris baru berurutan dilipat, karakter kontrol dibuang, dipotong. */
    private static function satuBaris(string $teks, int $maks): string
    {
        $teks = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', mb_scrub($teks)));

        return trim(mb_substr($teks, 0, $maks));
    }

    /**
     * Tanggal pelaksanaan dalam zona WIB. Jadwal belajar mandiri (rentang puluhan tahun) tidak ditampilkan: "20 Des 2026
     * sampai 20 Des 2036" menyesatkan (sama dengan aturan payload ke FMS, keputusan D14).
     */
    private static function jadwal(PesanProgram $pesanan): ?string
    {
        $jadwal = $pesanan->schedule;

        if ($jadwal === null || $jadwal->start_time === null || $jadwal->end_time === null || $jadwal->isSelfPaced()) {
            return null;
        }

        $mulai = $jadwal->start_time->copy()->setTimezone(FmsKonfigurasi::ZONA);
        $selesai = $jadwal->end_time->copy()->setTimezone(FmsKonfigurasi::ZONA);

        if ($selesai->lessThan($mulai)) {
            return null;
        }

        if ($mulai->isSameDay($selesai)) {
            return $mulai->translatedFormat('d F Y');
        }

        return $mulai->translatedFormat('d F Y').' sampai '.$selesai->translatedFormat('d F Y');
    }
}
