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

    /** Bawaan FMS_EMAIL_PELUNASAN_HARI: batas pelunasan di email invoice DP = H-1 jadwal (keputusan CEO 1 Jan 2027; sebelumnya 7). */
    public const PELUNASAN_HARI_BAWAAN = 1;

    /** Batas atas yang masuk akal untuk FMS_EMAIL_PELUNASAN_HARI; lebih dari ini dianggap salah ketik. */
    public const PELUNASAN_HARI_MAKS = 60;

    /** Bawaan FMS_PAYLOAD_RETENSI_HARI dan FMS_PERCOBAAN_RETENSI_HARI (keputusan pemilik D8, 22 Des 2026). */
    public const RETENSI_HARI_BAWAAN = 90;

    private const KUNCI_CACHE_PERINGATAN = 'fms:peringatan-konfigurasi';

    /** Sakelar FMS_ENABLED saja, tanpa menilai kelengkapan. */
    public function diaktifkan(): bool
    {
        return (bool) config('fms.enabled', false);
    }

    /** Sakelar FMS_EMAIL_ENABLED: email invoice/kwitansi ke peserta (bawaan mati sampai uji staging lulus; templat disetujui pemilik 22 Des 2026). */
    public function emailDiaktifkan(): bool
    {
        return (bool) config('fms.email_enabled', false);
    }

    /**
     * Berapa hari sebelum tanggal mulai kelas email invoice DP meminta pelunasan (FMS_EMAIL_PELUNASAN_HARI, bawaan 1).
     * Hanya bilangan bulat 0 sampai 60 yang diterima; selain itu (kosong, bukan angka, pecahan, notasi ilmiah, negatif,
     * terlalu besar, atau bukan angka sama sekali) dibaca sebagai bawaan. Salah ketik di .env tidak boleh melempar galat
     * di tengah pengiriman email, dan tidak boleh diam-diam menggeser batas pelunasan ke tanggal yang aneh.
     */
    public function emailPelunasanHari(): int
    {
        return self::pelunasanHariDari(config('fms.email_pelunasan_hari'));
    }

    /**
     * Nilai FMS_EMAIL_PELUNASAN_HARI yang dipakai untuk $nilai mentah: bilangan bulat 0 sampai 60, selain itu 1. Dipanggil
     * config/fms.php pada nilai env mentah (supaya "3.5" tidak terpotong menjadi 3 dan "1e1" tidak dihitung menjadi 10 sebelum
     * divalidasi) dan emailPelunasanHari() pada nilai config (yang di tes bisa disuntik langsung).
     */
    public static function pelunasanHariDari(mixed $nilai): int
    {
        $hari = self::bilanganBulat($nilai);

        return $hari !== null && $hari >= 0 && $hari <= self::PELUNASAN_HARI_MAKS ? $hari : self::PELUNASAN_HARI_BAWAAN;
    }

    /** Masa simpan payload beku (hari sejak dibuat) untuk fms:prune: bilangan bulat >= 1, selain itu 90. */
    public function payloadRetensiHari(): int
    {
        return self::retensiHariDari(config('fms.payload_retensi_hari'));
    }

    /** Masa simpan riwayat percobaan (hari sejak dicatat) untuk fms:prune: bilangan bulat >= 1, selain itu 90. */
    public function percobaanRetensiHari(): int
    {
        return self::retensiHariDari(config('fms.percobaan_retensi_hari'));
    }

    /**
     * Hari retensi untuk $nilai mentah: bilangan bulat >= 1, selain itu 90 (RETENSI_HARI_BAWAAN). Nilai kosong, 0, negatif,
     * pecahan, atau teks (mis. baris FMS_PAYLOAD_RETENSI_HARI= yang dikosongkan di .env) TIDAK boleh menjadi 1 hari: fms:prune
     * menghapus riwayat dan mengosongkan payload yang lebih tua dari itu dan tidak dapat dipulihkan. Bawaan 90 adalah
     * keputusan pemilik, jadi nilai yang tidak dapat dibaca jatuh ke sana, bukan ke batas terpendek.
     */
    public static function retensiHariDari(mixed $nilai): int
    {
        $hari = self::bilanganBulat($nilai);

        return $hari !== null && $hari >= 1 ? $hari : self::RETENSI_HARI_BAWAAN;
    }

    /**
     * Bilangan bulat murni dari int atau string ("14", " 10 "), atau null. Pecahan ("3.5"), notasi ilmiah ("1e1"), teks, kosong,
     * boolean, larik, dan float ditolak: tidak ada pembulatan atau penghitungan diam-diam.
     */
    private static function bilanganBulat(mixed $nilai): ?int
    {
        if (is_string($nilai)) {
            $nilai = trim($nilai);
        } elseif (! is_int($nilai)) {
            return null;
        }

        if ($nilai === '') {
            return null;
        }

        $hasil = filter_var($nilai, FILTER_VALIDATE_INT);

        return $hasil === false ? null : $hasil;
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
