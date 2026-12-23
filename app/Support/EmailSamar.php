<?php

namespace App\Support;

/**
 * Penyamaran alamat email untuk Log Aktivitas (keputusan pemilik R-3, 22 Des 2026): log tidak boleh menjadi salinan kedua
 * data pribadi pendaftar. Polanya sama dengan NikSamar: sebagian kecil tetap terbaca supaya admin dan auditor tahu "yang
 * mana", sisanya disembunyikan. Bentuk hasil: huruf pertama bagian lokal, tiga bintang, tanda at, lalu domain apa adanya
 * (contoh lengkap ada di samarkan()). Alamat kosong atau yang bukan alamat wajar menjadi tanda strip.
 *
 * Mengapa begitu:
 *  - Tiga bintang TETAP, bukan sepanjang bagian lokal: panjang nama pengguna ikut menjadi petunjuk identitas, dan bagian
 *    lokal satu huruf tidak tampak lebih pendek dari yang panjang.
 *  - Domain tetap tampil (subdomain utuh, huruf besar-kecil apa adanya) karena membantu perbaikan salah ketik (gmial.com
 *    menjadi gmail.com) tanpa menyebut siapa orangnya.
 *  - Dua alamat berbeda dapat menghasilkan bentuk tersamar yang sama: pemanggil yang perlu membuktikan "alamat berganti"
 *    harus mencatat bendera sendiri (lihat email_diubah di FmsPenanganan).
 *  - Alamat yang tidak sah TIDAK disamarkan sebagian, tetapi menjadi strip. Isian bebas yang kebetulan memuat tanda at
 *    (nama, nomor telepon, kalimat) dengan begitu tidak pernah terbawa ke log lewat bagian lokal atau domain.
 *
 * Murni dan TIDAK PERNAH melempar untuk masukan string apa pun (termasuk UTF-8 rusak dan byte NUL): dipakai di dalam
 * transaksi aksi admin, jadi satu galat di sini akan membatalkan aksi yang sebenarnya sah. Gagal selalu ke sisi aman.
 */
class EmailSamar
{
    /** Hasil untuk masukan kosong atau yang bukan alamat email yang wajar. */
    public const KOSONG = '-';

    /** Penanda bagian lokal yang disembunyikan. */
    public const SAMAR = '***';

    /** Batas panjang alamat email (RFC 5321): 64 karakter bagian lokal, 254 seluruhnya, 253 domain, 63 per label. */
    private const MAKS_TOTAL = 254;

    private const MAKS_LOKAL = 64;

    private const MAKS_DOMAIN = 253;

    private const MAKS_LABEL = 63;

    /** Huruf pertama bagian lokal: karakter tercetak (huruf, angka, tanda baca, simbol), bukan spasi, kontrol, atau penggabung tunggal. */
    private const POLA_LOKAL = '/^[\p{L}\p{N}\p{P}\p{S}][^\s\p{Z}\p{C}@]*$/u';

    /** Satu label domain (termasuk IDN Unicode): huruf/angka di kedua ujung, strip hanya di tengah. */
    private const POLA_LABEL = '/^[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}\-]*[\p{L}\p{M}\p{N}])?$/u';

    /** Label terakhir (TLD): dua huruf atau lebih, atau bentuk punycode xn--. */
    private const POLA_TLD = '/^(?:(?:\p{L}\p{M}*){2,}|xn--[a-z0-9\-]+)$/iu';

    /**
     * Calon alamat di dalam teks bebas: rangkaian karakter tanpa spasi yang mengapit satu "@" (tanda kurung dan tanda
     * baca pemisah tidak ikut). Sengaja longgar: lebih baik menyamarkan yang bukan email daripada membiarkan yang email.
     */
    private const POLA_DALAM_TEKS = '/[^\s@<>()\[\]{}"\',;:|\\\\]+@[^\s@<>()\[\]{}"\',;:|\\\\]+/u';

    public static function samarkan(?string $email): string
    {
        // Contoh hasil (huruf pertama bagian lokal dan domain dipertahankan apa adanya):
        //   budi.santoso@gmail.com  -> b***@gmail.com
        //   budi@mail.kantor.co.id  -> b***@mail.kantor.co.id
        //   a@x.id                  -> a***@x.id
        //   null, "", bukan-email   -> -
        if ($email === null) {
            return self::KOSONG;
        }

        // Byte UTF-8 rusak: bukan alamat yang sah, dan pola Unicode di bawah tidak boleh gagal diam-diam.
        if (! mb_check_encoding($email, 'UTF-8')) {
            return self::KOSONG;
        }

        $email = trim($email);

        if ($email === '' || mb_strlen($email) > self::MAKS_TOTAL || substr_count($email, '@') !== 1) {
            return self::KOSONG;
        }

        [$lokal, $domain] = explode('@', $email, 2);

        if ($lokal === '' || mb_strlen($lokal) > self::MAKS_LOKAL || preg_match(self::POLA_LOKAL, $lokal) !== 1) {
            return self::KOSONG;
        }

        if (! self::domainWajar($domain)) {
            return self::KOSONG;
        }

        return mb_substr($lokal, 0, 1).self::SAMAR.'@'.$domain;
    }

    /**
     * Samarkan setiap alamat email di dalam teks bebas (mis. alasan yang diketik admin). Bagian teks lain tidak berubah.
     * Calon alamat yang tidak sah (mis. "budi@gmail" tanpa akhiran domain) ikut disembunyikan sebagai "-", karena di teks
     * bebas tidak dapat dibedakan antara salah ketik alamat dan sebutan lain yang memuat "@".
     */
    public static function samarkanDalamTeks(?string $teks): string
    {
        if ($teks === null || $teks === '') {
            return '';
        }

        if (! str_contains($teks, '@')) {
            return $teks;
        }

        if (! mb_check_encoding($teks, 'UTF-8')) {
            // Teks yang tidak dapat dipindai dengan aman tidak boleh dicatat apa adanya bila memuat "@".
            return self::KOSONG;
        }

        $hasil = preg_replace_callback(self::POLA_DALAM_TEKS, static function (array $cocok): string {
            // Tanda baca penutup kalimat ("...ke budi@contoh.com.") bukan bagian alamat: dipertahankan di luar penyamaran.
            $inti = rtrim($cocok[0], '.!?');

            return self::samarkan($inti).substr($cocok[0], strlen($inti));
        }, $teks);

        // preg_replace_callback hanya mengembalikan null pada galat PCRE (mis. batas backtrack): sisi aman.
        return $hasil ?? self::KOSONG;
    }

    private static function domainWajar(string $domain): bool
    {
        if ($domain === '' || mb_strlen($domain) > self::MAKS_DOMAIN) {
            return false;
        }

        $label = explode('.', $domain);

        // Alamat peserta selalu berdomain bertitik (nama@contoh.com); "nama@localhost" bukan data pendaftar yang wajar.
        if (count($label) < 2) {
            return false;
        }

        foreach ($label as $bagian) {
            if ($bagian === '' || mb_strlen($bagian) > self::MAKS_LABEL || preg_match(self::POLA_LABEL, $bagian) !== 1) {
                return false;
            }
        }

        return preg_match(self::POLA_TLD, $label[array_key_last($label)]) === 1;
    }
}
