<?php

namespace App\Support;

/**
 * Pengaman "formula injection" (CSV/Excel injection) untuk sel teks hasil ekspor. Isi sel yang berasal dari pengguna
 * (nama pendaftar dari formulir publik, nomor kwitansi, alasan, nama pencatat) bisa saja diawali = + - @ (atau tab / CR
 * yang dilepas Excel di depan rumus): PhpSpreadsheet menyimpan teks berawalan "=" sebagai RUMUS, dan perangkat lunak
 * spreadsheet lain bisa mengeksekusi + - @ saat berkas dibuka admin (mis. =HYPERLINK, =cmd|...). Nilai seperti itu diberi
 * awalan apostrof supaya dibaca sebagai teks biasa; apostrof akan tampak di sel, itu harga pengamannya (pola OWASP).
 *
 * Yang sengaja TIDAK diubah: bukan string (angka, tanggal, null), string satu karakter (mis. "-" sebagai pengisi kosong),
 * dan nilai yang hanya berupa angka berawalan + atau - (nomor telepon "+62 812-3456", angka negatif "-300000"), karena
 * tidak bisa membentuk rumus dan tampak rusak bila diberi apostrof.
 */
final class AmankanSelExcel
{
    /** Karakter awal yang membuat spreadsheet membaca teks sebagai rumus. */
    private const AWAL_BERBAHAYA = ['=', '+', '-', '@', "\t", "\r"];

    /** Hanya angka dengan pemisah umum (spasi, titik, koma, strip, kurung) setelah satu + atau - di depan. */
    private const POLA_ANGKA_AMAN = '/^[+\-]?[0-9][0-9\s().,\-]*$/';

    public static function sel(mixed $nilai): mixed
    {
        if (! is_string($nilai) || mb_strlen($nilai) <= 1) {
            return $nilai;
        }

        if (! in_array($nilai[0], self::AWAL_BERBAHAYA, true)) {
            return $nilai;
        }

        if (preg_match(self::POLA_ANGKA_AMAN, $nilai) === 1) {
            return $nilai;
        }

        return "'".$nilai;
    }

    /**
     * @param  array<int|string, mixed>  $baris
     * @return array<int|string, mixed>
     */
    public static function baris(array $baris): array
    {
        return array_map(fn ($nilai) => self::sel($nilai), $baris);
    }
}
