<?php

namespace App\Services\Fms;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sakelar sirkuit pengiriman ke FMS. FMS memblokir IP pengirim setelah 20 kegagalan otentikasi per 5 menit (blokir 10
 * menit) dan membatasi 120 permintaan per menit per kredensial; menembak terus ke FMS saat rahasia/jam/IP salah justru
 * mengunci web dari FMS. Karena itu respons yang menandakan masalah tingkat SISTEM (401, 403, 429, 503, URL salah) atau
 * tiga kegagalan koneksi beruntun membuka sirkuit: pengirim berhenti seluruhnya (bukan hanya satu baris) dan baru mencoba
 * lagi setelah TUNDA_MENIT.
 *
 * Keadaan disimpan di cache (file di produksi; array di tes), bukan database, karena sifatnya sementara dan harus murah
 * dibaca setiap menit. Nilai yang disimpan adalah waktu buka-kembali (epoch) yang dibandingkan dengan Carbon::now(),
 * sehingga tes dengan travelTo konsisten; TTL cache hanya pembersih. Cache yang rusak berarti sirkuit dianggap tertutup:
 * lebih baik mencoba daripada berhenti selamanya.
 */
final class FmsSirkuit
{
    public const KUNCI = 'fms:sirkuit';

    public const KUNCI_KONEKSI = 'fms:koneksi-gagal-beruntun';

    /** Lama sirkuit terbuka (menit). */
    public const TUNDA_MENIT = 15;

    /** Banyak kegagalan koneksi beruntun yang membuka sirkuit. */
    public const BATAS_KONEKSI = 3;

    /** Kegagalan koneksi yang terpisah lebih dari ini (menit) tidak dianggap beruntun. */
    private const JENDELA_KONEKSI_MENIT = 10;

    /**
     * Sebab sirkuit dari sebuah respons, atau null bila respons itu bukan masalah tingkat sistem: 401/403 (kunci, tanda
     * tangan, jam, nonce, IP, izin), 429 (batas laju), 503 (FMS mati atau integrasinya dimatikan). Dipakai semua pemanggil
     * FMS selain POST (pemeriksa status dan pengirim email mengambil PDF); POST punya tabel sendiri di FmsKlasifikasi.
     */
    public static function sebabDariRespons(FmsResponse $respons): ?string
    {
        return match (true) {
            $respons->status === 401, $respons->status === 403 => FmsAlasan::bersihkanKode($respons->reason) ?? FmsAlasan::bersihkanKode($respons->code) ?? 'AUTH_FAILED',
            $respons->status === 429 => 'RATE_LIMITED',
            $respons->status === 503 => FmsAlasan::bersihkanKode($respons->code) ?? 'LAYANAN_TIDAK_TERSEDIA',
            default => null,
        };
    }

    /** Kapan sirkuit terbuka kembali ditutup, atau null bila sedang tertutup. */
    public function sampai(): ?CarbonImmutable
    {
        $data = $this->baca(self::KUNCI);
        $sampai = is_array($data) ? (int) ($data['sampai'] ?? 0) : 0;

        if ($sampai <= CarbonImmutable::now()->getTimestamp()) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp($sampai, CarbonImmutable::now()->getTimezone());
    }

    public function terbuka(): bool
    {
        return $this->sampai() !== null;
    }

    /** Sebab sirkuit terbuka (kode pendek tanpa data pribadi), atau null bila tertutup. */
    public function sebab(): ?string
    {
        if (! $this->terbuka()) {
            return null;
        }

        $data = $this->baca(self::KUNCI);

        return is_array($data) && is_string($data['sebab'] ?? null) ? $data['sebab'] : null;
    }

    /**
     * Buka sirkuit selama TUNDA_MENIT (diperpanjang bila Retry-After dari FMS lebih lama). Memperpanjang sirkuit yang
     * sudah terbuka tidak pernah memperpendeknya.
     */
    public function buka(string $sebab, ?int $retryAfterDetik = null): CarbonImmutable
    {
        $sekarang = CarbonImmutable::now();
        $detik = max(self::TUNDA_MENIT * 60, (int) ($retryAfterDetik ?? 0));
        $sampai = $sekarang->addSeconds($detik);
        $lama = $this->sampai();

        if ($lama !== null && $lama->greaterThan($sampai)) {
            return $lama;
        }

        $this->tulis(self::KUNCI, ['sampai' => $sampai->getTimestamp(), 'sebab' => mb_substr($sebab, 0, 60)], $detik + 60);
        $this->lupakan(self::KUNCI_KONEKSI);

        return $sampai;
    }

    /** Tutup paksa (tes dan perintah operasional). */
    public function tutup(): void
    {
        $this->lupakan(self::KUNCI);
        $this->lupakan(self::KUNCI_KONEKSI);
    }

    /**
     * Catat hasil satu panggilan. $koneksiGagal=false (ada jawaban HTTP, apa pun isinya) memutus rangkaian. Mengembalikan
     * true bila ini kegagalan koneksi ke-BATAS_KONEKSI beruntun: pemanggil harus membuka sirkuit.
     */
    public function catatKoneksi(bool $koneksiGagal): bool
    {
        if (! $koneksiGagal) {
            $this->lupakan(self::KUNCI_KONEKSI);

            return false;
        }

        $data = $this->baca(self::KUNCI_KONEKSI);
        $jumlah = is_array($data) ? (int) ($data['jumlah'] ?? 0) : 0;
        $terakhir = is_array($data) ? (int) ($data['terakhir'] ?? 0) : 0;
        $sekarang = CarbonImmutable::now()->getTimestamp();

        // Rangkaian lama yang sudah basi dimulai dari nol.
        if ($sekarang - $terakhir > self::JENDELA_KONEKSI_MENIT * 60) {
            $jumlah = 0;
        }

        $jumlah++;

        if ($jumlah >= self::BATAS_KONEKSI) {
            $this->lupakan(self::KUNCI_KONEKSI);

            return true;
        }

        $this->tulis(self::KUNCI_KONEKSI, ['jumlah' => $jumlah, 'terakhir' => $sekarang], self::JENDELA_KONEKSI_MENIT * 60 + 60);

        return false;
    }

    private function baca(string $kunci): mixed
    {
        try {
            return Cache::get($kunci);
        } catch (Throwable) {
            return null;
        }
    }

    private function tulis(string $kunci, array $nilai, int $ttlDetik): void
    {
        try {
            Cache::put($kunci, $nilai, CarbonImmutable::now()->addSeconds($ttlDetik));
        } catch (Throwable) {
            // Tanpa cache yang bisa ditulis sirkuit tidak dapat menyala; pengiriman tetap dibatasi 429/backoff biasa.
        }
    }

    private function lupakan(string $kunci): void
    {
        try {
            Cache::forget($kunci);
        } catch (Throwable) {
        }
    }
}
