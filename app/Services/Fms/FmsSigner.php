<?php

namespace App\Services\Fms;

use InvalidArgumentException;

/**
 * Penanda tangan permintaan mesin-ke-mesin ke FMS (skema "FMS1-HMAC-SHA256"). MURNI: tanpa Laravel, jaringan, jam,
 * maupun config, jadi dapat diuji dengan vektor tetap. Algoritmanya SAMA PERSIS dengan sisi penerima (FMS:
 * src/lib/integration/signing.ts, kontrak v1.1) dan harus tetap begitu: satu byte berbeda = AUTH_FAILED.
 *
 * String kanonik (dipisah "\n", tanpa baris tambahan di akhir):
 *
 *   FMS1-HMAC-SHA256 . METHOD (huruf besar) . PATH (apa adanya, tanpa host/query) . QUERY kanonik . TIMESTAMP (detik
 *   Unix) . NONCE . sha256-hex(BADAN MENTAH)
 *
 * Tanda tangan = hex huruf kecil dari HMAC-SHA256(rahasia, string kanonik). "Badan mentah" adalah byte persis yang
 * dikirim lewat kabel (GET: string kosong). Karena itu pemanggil WAJIB mengirim string badan yang sama dengan yang
 * ditandatangani (FmsClient memakai Http::withBody), tidak pernah meng-encode ulang array.
 *
 * Query kanonik: pasangan (nama, nilai) dikodekan persen gaya RFC 3986 (rawurlencode: hanya A-Z a-z 0-9 - _ . ~ yang
 * tidak dikodekan, heksa huruf besar), diurutkan menurut nama lalu nilai, digabung "&". Pengurutan memakai strcmp
 * (urutan BYTE, sama dengan perbandingan string JavaScript pada keluaran yang sudah ASCII), BUKAN operator <=>:
 * pada string numerik PHP membandingkan sebagai angka (["a","10"] <=> ["a","9"] = 1) sedangkan FMS membandingkan teks
 * ("10" < "9"). Contoh klien FMS memakai <=> dan menyimpang untuk nilai numerik berbeda panjang; jangan disalin.
 */
final class FmsSigner
{
    public const SKEMA = 'FMS1-HMAC-SHA256';

    public const HEADER_KEY = 'X-FMS-Key';

    public const HEADER_TIMESTAMP = 'X-FMS-Timestamp';

    public const HEADER_NONCE = 'X-FMS-Nonce';

    public const HEADER_SIGNATURE = 'X-FMS-Signature';

    public const HEADER_IDEMPOTENCY = 'Idempotency-Key';

    /** Pola nonce, kunci idempotensi, dan tanda tangan di sisi FMS; dipakai untuk menolak masukan yang pasti ditolak. */
    public const POLA_NONCE = '/^[A-Za-z0-9_-]{16,64}\z/';

    public const POLA_IDEMPOTENCY_KEY = '/^[A-Za-z0-9_.:-]{8,128}\z/';

    public const POLA_TANDA_TANGAN = '/^[0-9a-f]{64}\z/';

    /**
     * Query kanonik dari larik nama => nilai (nilai boleh larik untuk nama berulang). Tanpa query = "".
     *
     * @param  array<int|string, string|int|float|bool|null|array<int, string|int|float|bool|null>>  $query
     */
    public static function queryKanonik(array $query): string
    {
        $pasangan = [];

        foreach ($query as $nama => $nilai) {
            foreach ($nilai === null ? [''] : (array) $nilai as $satu) {
                $pasangan[] = [rawurlencode((string) $nama), rawurlencode((string) $satu)];
            }
        }

        return self::gabungkan($pasangan);
    }

    /**
     * Query kanonik dari string query mentah ("b=2&a=1&a=%C3%A9 !", dengan atau tanpa "?" di depan), dengan arti
     * yang sama dengan URLSearchParams di sisi FMS: "+" berarti spasi, persen didekode, pasangan tanpa "=" bernilai "".
     */
    public static function queryKanonikDariString(string $query): string
    {
        $query = ltrim($query, '?');

        if ($query === '') {
            return '';
        }

        $pasangan = [];

        foreach (explode('&', $query) as $bagian) {
            if ($bagian === '') {
                continue;
            }

            $sama = strpos($bagian, '=');
            $nama = $sama === false ? $bagian : substr($bagian, 0, $sama);
            $nilai = $sama === false ? '' : substr($bagian, $sama + 1);

            $pasangan[] = [rawurlencode(urldecode($nama)), rawurlencode(urldecode($nilai))];
        }

        return self::gabungkan($pasangan);
    }

    /**
     * String kanonik yang ditandatangani. $query berupa larik (lihat queryKanonik) atau string query mentah.
     *
     * @param  array<int|string, mixed>|string  $query
     */
    public static function stringKanonik(string $method, string $path, array|string $query, string|int $timestamp, string $nonce, string $badan = ''): string
    {
        return implode("\n", [
            self::SKEMA,
            strtoupper($method),
            $path,
            is_string($query) ? self::queryKanonikDariString($query) : self::queryKanonik($query),
            (string) $timestamp,
            $nonce,
            hash('sha256', $badan),
        ]);
    }

    /**
     * Tanda tangan heksa (huruf kecil, 64 karakter).
     *
     * @param  array<int|string, mixed>|string  $query
     */
    public static function tandaTangan(string $rahasia, string $method, string $path, array|string $query, string|int $timestamp, string $nonce, string $badan = ''): string
    {
        if ($rahasia === '') {
            throw new InvalidArgumentException('Rahasia penanda tangan FMS kosong.');
        }

        return hash_hmac('sha256', self::stringKanonik($method, $path, $query, $timestamp, $nonce, $badan), $rahasia);
    }

    /** Perbandingan tanda tangan waktu-konstan; format atau panjang yang salah menghasilkan false tanpa melempar. */
    public static function samaDenganAman(string $a, string $b): bool
    {
        return preg_match(self::POLA_TANDA_TANGAN, $a) === 1
            && preg_match(self::POLA_TANDA_TANGAN, $b) === 1
            && hash_equals($a, $b);
    }

    /** @param  list<array{0: string, 1: string}>  $pasangan  sudah dikodekan persen */
    private static function gabungkan(array $pasangan): string
    {
        usort($pasangan, static function (array $a, array $b): int {
            $menurutNama = strcmp($a[0], $b[0]);

            return $menurutNama !== 0 ? $menurutNama : strcmp($a[1], $b[1]);
        });

        return implode('&', array_map(static fn (array $p): string => $p[0].'='.$p[1], $pasangan));
    }
}
