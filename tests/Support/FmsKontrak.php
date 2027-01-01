<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Pembaca kutipan kontrak integrasi FMS v1.2 (bagian 7 "Katalog error") untuk tes: tabel error dan daftar reason yang masuk
 * kotak Pengecualian FMS, dibaca dari tests/Fixtures/fms/kontrak-v1.2-katalog-error.md (kutipan utuh dari repositori FMS pada
 * commit edc593f9086f53b15ff2cbfb6b6aec64db682004). Tes membandingkan hasilnya dengan kode web (FmsAlasan, FmsKlasifikasi),
 * jadi daftar alasan di kode tidak dapat menyimpang diam-diam dari kontrak.
 *
 * Murni: hanya membaca berkas; tanpa database atau jaringan.
 */
final class FmsKontrak
{
    public const BERKAS = __DIR__.'/../Fixtures/fms/kontrak-v1.2-katalog-error.md';

    /** Commit repositori FMS tempat kontrak v1.2 dibaca. */
    public const COMMIT = 'edc593f9086f53b15ff2cbfb6b6aec64db682004';

    /** @var list<string>|null */
    private static ?array $baris = null;

    /**
     * Daftar `reason` yang masuk kotak Pengecualian FMS menurut paragraf "Daftar kode `reason` yang masuk kotak masuk": hanya
     * token berkurung-balik huruf besar sebelum kata "hanya untuk" (sesudahnya ada alasan yang sengaja TIDAK masuk kotak).
     *
     * @return list<string>
     */
    public static function daftarReasonKotak(): array
    {
        $paragraf = null;

        foreach (self::semuaBaris() as $baris) {
            if (str_starts_with($baris, 'Daftar kode `reason` yang masuk kotak masuk')) {
                $paragraf = $baris;
            }
        }

        if ($paragraf === null) {
            throw new RuntimeException('Paragraf daftar reason tidak ditemukan di kutipan kontrak.');
        }

        $sebelum = explode('hanya untuk', $paragraf, 2)[0];
        $sesudahTitikDua = explode(':', $sebelum, 2)[1] ?? '';
        preg_match_all('/`([A-Z][A-Z0-9_]+)`/', $sesudahTitikDua, $cocok);

        return $cocok[1];
    }

    /**
     * Jumlah alasan yang disebut paragraf daftar reason untuk versi terbaru, mis. "(**18** pada v1.2; ...)".
     */
    public static function jumlahReasonVersiTerbaru(): int
    {
        foreach (self::semuaBaris() as $baris) {
            if (str_starts_with($baris, 'Daftar kode `reason` yang masuk kotak masuk') && preg_match('/\(\*\*(\d+)\*\* pada v1\.2/', $baris, $cocok) === 1) {
                return (int) $cocok[1];
            }
        }

        throw new RuntimeException('Jumlah alasan versi terbaru tidak ditemukan di kutipan kontrak.');
    }

    /**
     * Baris tabel error yang punya `reason` (satu baris per reason): status HTTP, code, apakah masuk kotak Pengecualian
     * ("ya"), dan teks "Sifat → tindakan web".
     *
     * @return array<string, array{http: string, code: string, pengecualian: string, sifat: string}>
     */
    public static function tabelPerReason(): array
    {
        $hasil = [];

        foreach (self::semuaBaris() as $baris) {
            if (! str_starts_with($baris, '| ') || str_starts_with($baris, '| HTTP') || str_starts_with($baris, '|---')) {
                continue;
            }

            $sel = preg_split('/\s\|\s/', trim($baris, '| '));

            if (count($sel) !== 6) {
                throw new RuntimeException('Baris tabel kontrak tidak berisi enam kolom: '.mb_substr($baris, 0, 80));
            }

            [$http, $code, $reason, , $pengecualian, $sifat] = array_map('trim', $sel);

            if (preg_match('/^`([A-Z][A-Z0-9_]+)`$/', $reason, $cocok) === 1) {
                $hasil[$cocok[1]] = [
                    'http' => $http,
                    'code' => trim($code, '`'),
                    'pengecualian' => $pengecualian,
                    'sifat' => $sifat,
                ];
            }
        }

        return $hasil;
    }

    /**
     * Status HTTP tiap reason yang masuk kotak Pengecualian, menurut tabel kontrak.
     *
     * @return array<string, int>
     */
    public static function statusReasonKotak(): array
    {
        $tabel = self::tabelPerReason();
        $status = [];

        foreach (self::daftarReasonKotak() as $reason) {
            $status[$reason] = (int) ($tabel[$reason]['http'] ?? 0);
        }

        return $status;
    }

    /** @return list<string> */
    private static function semuaBaris(): array
    {
        if (self::$baris === null) {
            $isi = file_get_contents(self::BERKAS);

            if ($isi === false) {
                throw new RuntimeException('Kutipan kontrak tidak dapat dibaca: '.self::BERKAS);
            }

            self::$baris = explode("\n", str_replace("\r\n", "\n", $isi));
        }

        return self::$baris;
    }
}
