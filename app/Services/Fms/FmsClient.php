<?php

namespace App\Services\Fms;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Klien HTTP ke API integrasi FMS (kontrak v1.1): lapor pembayaran, baca status, ambil PDF. Setiap permintaan
 * ditandatangani FmsSigner. Klien ini TIDAK menulis ke database, TIDAK mengirim email, dan TIDAK mencatat apa pun ke
 * log (badan memuat data pribadi peserta; header memuat tanda tangan); keputusan setelah balasan ada di pengirim outbox.
 *
 * Aturan yang tidak boleh dilonggarkan:
 *  - Badan dikirim sebagai STRING yang sama persis dengan yang di-hash dan ditandatangani (Http::withBody). Jangan
 *    memakai post($url, $array): Laravel akan meng-encode ulang dan tanda tangan tidak cocok. Badan POST adalah
 *    string JSON beku dari outbox (FmsPayloadBuilder), sehingga kirim ulang memakai byte yang sama.
 *  - TANPA redirect: pengalihan mengubah URL/metode di luar yang ditandatangani dan dapat membocorkan header otentikasi.
 *  - TANPA retry bawaan: retry dimiliki outbox (jadwal backoff, kunci idempotensi, sirkuit pemutus). Dan setiap
 *    percobaan harus membawa nonce DAN tanda tangan baru; nonce yang dipakai ulang ditolak FMS (NONCE_REPLAYED).
 *  - FMS_BASE_URL adalah origin tanpa path, jadi path yang ditandatangani = path yang dilihat aplikasi FMS.
 *  - Pemeriksaan sertifikat TLS tetap aktif.
 *
 * Kegagalan jaringan (timeout, DNS, TLS, koneksi putus) dikembalikan sebagai FmsResponse berstatus 0, bukan dilempar.
 * Masukan yang salah dari pemanggil (kunci idempotensi tak sah, orderId bukan UUID) dilempar sebagai
 * InvalidArgumentException karena itu bug program, bukan kondisi FMS.
 */
final class FmsClient
{
    /** Awalan path semua endpoint integrasi (versi kontrak v1). */
    public const AWALAN_PATH = '/api/integration/v1';

    public const PATH_PEMBAYARAN = self::AWALAN_PATH.'/participant-payments';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $keyId,
        private readonly string $rahasia,
        private readonly int $connectTimeout = 5,
        private readonly int $timeout = 15,
        private readonly int $pdfTimeout = 30,
    ) {}

    /**
     * Klien dari config/fms.php. Melempar FmsTidakDikonfigurasi bila ada yang kurang (periksa FmsKonfigurasi::aktif()
     * lebih dulu di setiap jalur yang memanggil FMS).
     */
    public static function dariKonfigurasi(?FmsKonfigurasi $konfigurasi = null): self
    {
        $konfigurasi ??= new FmsKonfigurasi;
        $kurang = $konfigurasi->kekurangan();
        $baseUrl = $konfigurasi->baseUrl();
        $keyId = $konfigurasi->keyId();
        $rahasia = $konfigurasi->secret();

        if ($baseUrl === null || $keyId === null || $rahasia === null) {
            throw new FmsTidakDikonfigurasi('Konfigurasi FMS belum lengkap: '.implode(', ', $kurang).'.');
        }

        return new self($baseUrl, $keyId, $rahasia, $konfigurasi->connectTimeout(), $konfigurasi->timeout(), $konfigurasi->pdfTimeout());
    }

    /**
     * POST /participant-payments. $badanJson = string JSON beku (JANGAN di-encode ulang). $kunciIdempotensi =
     * `wp:<externalId>` untuk percobaan pertama dan semua retry otomatis, `wp:<externalId>:r<n>` untuk kirim ulang.
     */
    public function kirimPembayaran(string $badanJson, string $kunciIdempotensi): FmsResponse
    {
        if (preg_match(FmsSigner::POLA_IDEMPOTENCY_KEY, $kunciIdempotensi) !== 1) {
            throw new InvalidArgumentException('Idempotency-Key tidak memenuhi pola FMS (8-128 karakter A-Za-z0-9_.:-).');
        }

        return $this->kirim('POST', self::PATH_PEMBAYARAN, $badanJson, $kunciIdempotensi, $this->timeout);
    }

    /** GET /participant-payments/{orderId}: status ringkas invoice dan daftar pembayaran. */
    public function status(string $orderId): FmsResponse
    {
        return $this->kirim('GET', self::PATH_PEMBAYARAN.'/'.$this->uuid($orderId), null, null, $this->timeout);
    }

    /** GET /participant-payments/{orderId}/pdf: PDF terkini sebagai base64 di dalam JSON. */
    public function pdf(string $orderId): FmsResponse
    {
        return $this->kirim('GET', self::PATH_PEMBAYARAN.'/'.$this->uuid($orderId).'/pdf', null, null, $this->pdfTimeout);
    }

    /**
     * Ambil PDF terkini dan VERIFIKASI (base64 ketat, sha256, awalan %PDF, batas ukuran, jenis dokumen). Dipakai pengirim
     * email: tidak ada lampiran selain PDF yang lolos di sini. PDF mencerminkan keadaan saat diminta, jadi diambil ulang
     * setiap kali akan dikirim (tidak pernah disimpan). Hasil berupa objek (bukan exception) karena kegagalan jaringan dan
     * 404 adalah keadaan biasa.
     */
    public function ambilPdf(string $orderId): FmsPdfHasil
    {
        return FmsPdfHasil::dariRespons($this->pdf($orderId));
    }

    /** Cegah rahasia ikut tercetak oleh var_dump/dd/log yang melaporkan objek ini. */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'keyId' => $this->keyId, 'rahasia' => '[disembunyikan]'];
    }

    private function kirim(string $method, string $path, ?string $badan, ?string $kunciIdempotensi, int $timeout): FmsResponse
    {
        $badan ??= '';
        // Waktu dari Carbon (bukan time()) supaya tes dapat mengaturnya dengan travelTo; di produksi sama dengan time().
        $timestamp = (string) Carbon::now()->getTimestamp();
        // Nonce BARU di setiap percobaan, juga untuk retry atas badan dan kunci idempotensi yang sama.
        $nonce = bin2hex(random_bytes(16));

        $header = [
            FmsSigner::HEADER_KEY => $this->keyId,
            FmsSigner::HEADER_TIMESTAMP => $timestamp,
            FmsSigner::HEADER_NONCE => $nonce,
            FmsSigner::HEADER_SIGNATURE => FmsSigner::tandaTangan($this->rahasia, $method, $path, [], $timestamp, $nonce, $badan),
            'Accept' => 'application/json',
        ];

        if ($kunciIdempotensi !== null) {
            $header[FmsSigner::HEADER_IDEMPOTENCY] = $kunciIdempotensi;
        }

        $http = Http::withHeaders($header)
            ->withUserAgent('web-utama-fms-client/1')
            ->withoutRedirecting()
            ->connectTimeout($this->connectTimeout)
            ->timeout($timeout);

        $url = $this->baseUrl.$path;
        $mulai = hrtime(true);

        try {
            $response = $this->jalankan($http, $method, $url, $badan);
        } catch (ConnectionException|TransferException|RequestException $e) {
            return FmsResponse::jaringanGagal($e, $this->milidetikSejak($mulai));
        }

        return FmsResponse::dariHttp($response, $this->milidetikSejak($mulai));
    }

    private function jalankan(PendingRequest $http, string $method, string $url, string $badan): Response
    {
        if ($method === 'POST') {
            return $http->withBody($badan, 'application/json')->post($url);
        }

        return $http->get($url);
    }

    private function milidetikSejak(int|float $mulai): int
    {
        return (int) round((hrtime(true) - $mulai) / 1_000_000);
    }

    /** orderId masuk ke path yang ditandatangani: hanya UUID (huruf kecil) yang boleh. */
    private function uuid(string $orderId): string
    {
        $orderId = strtolower(trim($orderId));

        if (! Str::isUuid($orderId)) {
            throw new InvalidArgumentException('orderId FMS harus berupa UUID.');
        }

        return $orderId;
    }
}
