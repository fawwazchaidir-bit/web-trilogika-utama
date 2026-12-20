<?php

namespace App\Services\Fms;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pembaca tunggal konfigurasi integrasi FMS (config/fms.php) dan penentu apakah fitur boleh menyala.
 *
 * Fitur FMS MATI SECARA BAWAAN dan hanya menyala bila SEMUA syarat terpenuhi: FMS_ENABLED=true, FMS_BASE_URL berupa
 * origin yang sah, FMS_KEY_ID berbentuk kunci FMS, FMS_SECRET terisi, dan FMS_GO_LIVE_DATE berupa tanggal yang sah.
 * Kekurangan salah satunya berarti fitur mati: hook outbox tidak menulis apa pun, pengirim tidak memanggil FMS, dan
 * situs berjalan seperti sebelum integrasi ada. Konfigurasi ini sengaja TIDAK masuk REQUIRED_PRODUCTION_CONFIG
 * (AppServiceProvider): kredensial kosong tidak boleh mematikan situs.
 *
 * Bila FMS_ENABLED=true tetapi konfigurasinya tidak lengkap, dicatat SATU warning per jam (Cache::add) yang hanya
 * menyebut NAMA kunci env yang bermasalah, tidak pernah nilainya (rahasia, key id, dan URL tidak masuk log).
 *
 * Kelas ini tanpa keadaan: setiap pemanggilan membaca config() saat itu, sehingga tes dapat mengubah config tanpa
 * membuat ulang objek.
 */
final class FmsKonfigurasi
{
    /** Zona waktu bisnis: tanggal go-live, tanggal jadwal program, dan paidAt FMS semuanya dalam zona ini. */
    public const ZONA = 'Asia/Jakarta';

    /** Bentuk Key ID kredensial FMS (KEY_ID_PATTERN di kontrak). */
    public const POLA_KEY_ID = '/^fmsk_[0-9a-f]{20}\z/';

    private const KUNCI_CACHE_PERINGATAN = 'fms:peringatan-konfigurasi';

    /** Sakelar FMS_ENABLED saja, tanpa menilai kelengkapan. */
    public function diaktifkan(): bool
    {
        return (bool) config('fms.enabled', false);
    }

    /** Sakelar FMS_EMAIL_ENABLED: email invoice/kwitansi ke peserta (bawaan mati; templat harus disetujui pemilik dulu). */
    public function emailDiaktifkan(): bool
    {
        return (bool) config('fms.email_enabled', false);
    }

    /**
     * Apakah fitur boleh bekerja sekarang (sakelar menyala DAN konfigurasi lengkap). Memicu satu warning per jam bila
     * sakelar menyala tetapi konfigurasinya kurang. Aman dipanggil dari jalur webhook: tanpa HTTP, tanpa query DB.
     */
    public function aktif(): bool
    {
        if (! $this->diaktifkan()) {
            return false;
        }

        $kurang = $this->kekurangan();

        if ($kurang === []) {
            return true;
        }

        $this->peringatkan($kurang);

        return false;
    }

    /**
     * Nama kunci env yang belum beres (kosong atau tidak sah). Kosong = konfigurasi lengkap. Tidak bergantung pada
     * sakelar FMS_ENABLED, sehingga halaman admin dapat menjelaskan apa yang kurang.
     *
     * @return list<string>
     */
    public function kekurangan(): array
    {
        $kurang = [];

        if ($this->baseUrl() === null) {
            $kurang[] = 'FMS_BASE_URL';
        }

        if ($this->keyId() === null) {
            $kurang[] = 'FMS_KEY_ID';
        }

        if ($this->secret() === null) {
            $kurang[] = 'FMS_SECRET';
        }

        if ($this->goLive() === null) {
            $kurang[] = 'FMS_GO_LIVE_DATE';
        }

        return $kurang;
    }

    /**
     * Origin FMS yang sudah dinormalkan (skema://host[:port], tanpa garis miring akhir), atau null bila kosong/tidak sah.
     *
     * Path, query, fragmen, dan userinfo ditolak: path permintaan ikut ditandatangani dan dilihat FMS sebagai path
     * aplikasinya, sehingga prefiks yang ditambahkan reverse proxy membuat tanda tangan tidak pernah cocok (kontrak
     * §17.8). Di produksi hanya https yang diterima: badan permintaan memuat data pribadi peserta.
     */
    public function baseUrl(): ?string
    {
        $nilai = trim((string) config('fms.base_url'));

        if ($nilai === '') {
            return null;
        }

        $bagian = parse_url($nilai);

        if ($bagian === false || ! isset($bagian['scheme'], $bagian['host'])) {
            return null;
        }

        $skema = strtolower((string) $bagian['scheme']);

        if (! in_array($skema, ['http', 'https'], true) || ($skema === 'http' && app()->isProduction())) {
            return null;
        }

        if (isset($bagian['user']) || isset($bagian['pass']) || isset($bagian['query']) || isset($bagian['fragment'])) {
            return null;
        }

        $path = (string) ($bagian['path'] ?? '');

        if ($path !== '' && $path !== '/') {
            return null;
        }

        $host = strtolower((string) $bagian['host']);

        if (preg_match('/^[a-z0-9.\-\[\]:]+\z/', $host) !== 1) {
            return null;
        }

        return $skema.'://'.$host.(isset($bagian['port']) ? ':'.(int) $bagian['port'] : '');
    }

    /** Key ID kredensial, atau null bila kosong atau bukan bentuk kunci FMS. */
    public function keyId(): ?string
    {
        $nilai = trim((string) config('fms.key_id'));

        return preg_match(self::POLA_KEY_ID, $nilai) === 1 ? $nilai : null;
    }

    /** Rahasia penanda tangan, atau null bila kosong. Tidak boleh dicatat atau ditampilkan di mana pun. */
    public function secret(): ?string
    {
        $nilai = (string) config('fms.secret');

        return trim($nilai) === '' ? null : $nilai;
    }

    /**
     * Awal tanggal go-live (00:00 WIB), atau null bila kosong atau bukan tanggal Y-m-d yang sah (mis. 2027-02-31).
     * Pembayaran dengan dibayar_at sebelum waktu ini tidak pernah dilaporkan ke FMS.
     */
    public function goLive(): ?CarbonImmutable
    {
        $nilai = trim((string) config('fms.go_live_date'));

        if ($nilai === '') {
            return null;
        }

        try {
            $waktu = CarbonImmutable::createFromFormat('!Y-m-d', $nilai, self::ZONA);
        } catch (Throwable) {
            return null;
        }

        return $waktu instanceof CarbonImmutable && $waktu->format('Y-m-d') === $nilai ? $waktu : null;
    }

    /** Apakah waktu bayar ini sudah termasuk masa pelaporan (>= 00:00 WIB tanggal go-live)? */
    public function sesudahGoLive(CarbonInterface $dibayarAt): bool
    {
        $goLive = $this->goLive();

        return $goLive !== null && $dibayarAt->greaterThanOrEqualTo($goLive);
    }

    public function connectTimeout(): int
    {
        return max(1, (int) config('fms.connect_timeout', 5));
    }

    public function timeout(): int
    {
        return max(1, (int) config('fms.timeout', 15));
    }

    public function pdfTimeout(): int
    {
        return max(1, (int) config('fms.pdf_timeout', 30));
    }

    /** @param  list<string>  $kurang */
    private function peringatkan(array $kurang): void
    {
        try {
            if (! Cache::add(self::KUNCI_CACHE_PERINGATAN, true, now()->addHour())) {
                return;
            }

            Log::warning('FMS: FMS_ENABLED=true tetapi konfigurasi belum lengkap; integrasi FMS dimatikan sampai diperbaiki.', [
                'perlu_diperbaiki' => $kurang,
            ]);
        } catch (Throwable) {
            // Peringatan tidak boleh menggagalkan jalur pembayaran, termasuk bila cache atau log tidak bisa ditulis.
        }
    }
}
