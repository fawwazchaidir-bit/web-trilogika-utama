<?php

namespace App\Services\Fms;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Hasil satu panggilan ke FMS, sudah dipilah menjadi bagian yang aman disimpan dan dicatat.
 *
 * Yang SENGAJA tidak disimpan di sini: badan permintaan, header otentikasi, dan nilai pada fieldErrors. Badan balasan
 * hanya dibawa dalam bentuk array hasil decode (`json`) agar pemanggil dapat membaca data sukses (invoice, PDF base64);
 * jangan mencatatnya ke log. Untuk kegagalan, yang layak disimpan hanya status HTTP, `code`, `reason`, jalur
 * `fieldErrors` (bukan isinya), dan `requestId` (X-Request-Id, untuk dilaporkan ke tim FMS).
 *
 * status 0 berarti permintaan tidak pernah mendapat jawaban (timeout, DNS, TLS, koneksi putus): lihat $jaringanGagal.
 */
final class FmsResponse
{
    /**
     * @param  array<string, mixed>|null  $json  badan balasan yang di-decode (null bila bukan JSON)
     * @param  list<string>  $jalurFieldErrors  hanya KUNCI fieldErrors, mis. registration.participant.email
     */
    public function __construct(
        public readonly int $status,
        public readonly ?array $json,
        public readonly ?string $code,
        public readonly ?string $reason,
        public readonly ?string $pesan,
        public readonly array $jalurFieldErrors,
        public readonly ?int $retryAfter,
        public readonly ?string $requestId,
        public readonly bool $replay,
        public readonly bool $jaringanGagal,
        public readonly int $durasiMs,
    ) {}

    public static function dariHttp(Response $response, int $durasiMs): self
    {
        $json = $response->json();
        $json = is_array($json) ? $json : null;
        $galat = is_array($json['error'] ?? null) ? $json['error'] : [];

        $fieldErrors = is_array($galat['fieldErrors'] ?? null) ? array_keys($galat['fieldErrors']) : [];

        return new self(
            status: $response->status(),
            json: $json,
            code: self::teks($galat['code'] ?? null, 60),
            reason: self::teks($galat['reason'] ?? null, 60),
            pesan: self::teks($galat['message'] ?? null, 300),
            jalurFieldErrors: array_values(array_map(static fn ($k): string => mb_substr((string) $k, 0, 100), array_slice($fieldErrors, 0, 20))),
            retryAfter: self::detikRetryAfter($response->header('Retry-After')),
            requestId: self::teks($response->header('X-Request-Id'), 64),
            replay: strtolower(trim((string) $response->header('Idempotent-Replay'))) === 'true',
            jaringanGagal: false,
            durasiMs: $durasiMs,
        );
    }

    /** Permintaan tidak pernah dijawab. Pesan galat transportasi dipotong; tidak memuat badan maupun header. */
    public static function jaringanGagal(Throwable $e, int $durasiMs): self
    {
        return new self(
            status: 0,
            json: null,
            code: null,
            reason: null,
            pesan: self::teks(class_basename($e).': '.$e->getMessage(), 200),
            jalurFieldErrors: [],
            retryAfter: null,
            requestId: null,
            replay: false,
            jaringanGagal: true,
            durasiMs: $durasiMs,
        );
    }

    /** 200 atau 201: pembayaran dicatat (atau sudah pernah dicatat) di FMS. Web memperlakukan keduanya sama. */
    public function berhasil(): bool
    {
        return $this->status === 200 || $this->status === 201;
    }

    /** Bagian "data" pada balasan sukses (invoice, payment, customer, created), atau null. */
    public function data(): ?array
    {
        $data = $this->json['data'] ?? null;

        return is_array($data) ? $data : null;
    }

    /** Teks pendek yang aman: string saja, karakter kontrol dibuang, dipotong. */
    private static function teks(mixed $nilai, int $maks): ?string
    {
        if (! is_string($nilai)) {
            return null;
        }

        $bersih = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $nilai));

        return $bersih === '' ? null : mb_substr($bersih, 0, $maks);
    }

    /** Retry-After berupa detik atau tanggal HTTP; dibatasi 0..86400 detik. */
    private static function detikRetryAfter(mixed $nilai): ?int
    {
        $nilai = is_string($nilai) ? trim($nilai) : '';

        if ($nilai === '') {
            return null;
        }

        if (ctype_digit($nilai)) {
            return min(86400, (int) $nilai);
        }

        try {
            $detik = Carbon::now()->diffInSeconds(Carbon::parse($nilai), false);
        } catch (Throwable) {
            return null;
        }

        return (int) max(0, min(86400, $detik));
    }
}
