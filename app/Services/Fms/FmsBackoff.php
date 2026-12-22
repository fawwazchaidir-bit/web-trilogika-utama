<?php

namespace App\Services\Fms;

use Closure;

/**
 * Jadwal jeda antar percobaan otomatis ke FMS (kontrak v1.1 §7 "Aturan retry web"): 1 menit, 5 menit, 15 menit, 1 jam,
 * lalu 6 jam berulang, dengan jitter +-10% supaya banyak baris yang gagal bersamaan tidak menyerbu FMS di detik yang sama.
 * Jeda tidak pernah lebih pendek daripada Retry-After dari FMS.
 *
 * Sumber acak dapat diganti lewat konstruktor (tes memakai nilai tetap); bawaannya mt_rand.
 */
final class FmsBackoff
{
    /** Jeda (detik) untuk kegagalan ke-1 sampai ke-4. */
    public const JEDA_AWAL_DETIK = [60, 300, 900, 3600];

    /** Jeda (detik) kegagalan ke-5 dan seterusnya. */
    public const JEDA_BERULANG_DETIK = 21600;

    /** Selisih jitter maksimum (+-10%). */
    public const JITTER = 0.10;

    /** @var Closure(): float|null */
    private ?Closure $acak;

    /** @param  Closure(): float|null  $acak  mengembalikan angka pada [0, 1); null = acak sungguhan */
    public function __construct(?Closure $acak = null)
    {
        $this->acak = $acak;
    }

    /** Jeda dasar (tanpa jitter) untuk kegagalan ke-$gagalKe (mulai 1). */
    public static function dasar(int $gagalKe): int
    {
        $gagalKe = max(1, $gagalKe);

        return self::JEDA_AWAL_DETIK[$gagalKe - 1] ?? self::JEDA_BERULANG_DETIK;
    }

    /**
     * Jeda sebenarnya dalam detik: dasar +- jitter, lalu tidak kurang dari Retry-After.
     *
     * @param  int  $gagalKe  kegagalan beruntun ke berapa (1 = pertama)
     * @param  int|null  $retryAfter  detik dari header Retry-After, bila ada
     */
    public function jeda(int $gagalKe, ?int $retryAfter = null): int
    {
        $dasar = self::dasar($gagalKe);
        $faktor = 1 + (($this->nilaiAcak() * 2) - 1) * self::JITTER;
        $jeda = (int) round($dasar * $faktor);

        return max($jeda, (int) ($retryAfter ?? 0));
    }

    /** Jitter untuk jeda tetap (mis. 15 detik): +-10% dengan sumber acak yang sama. */
    public function jitterTetap(int $detik): int
    {
        return max(1, (int) round($detik * (1 + (($this->nilaiAcak() * 2) - 1) * self::JITTER)));
    }

    private function nilaiAcak(): float
    {
        $nilai = $this->acak !== null ? ($this->acak)() : mt_rand() / (mt_getrandmax() + 1);

        return max(0.0, min(0.999999, (float) $nilai));
    }
}
