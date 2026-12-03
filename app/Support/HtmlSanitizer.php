<?php

namespace App\Support;

/**
 * Pembersih HTML untuk konten WYSIWYG (membungkus mews/purifier).
 *
 * Dipanggil SAAT SIMPAN (mutator model), bukan saat render, supaya halaman publik
 * tidak menanggung biaya sanitasi di setiap request. Profil ada di config/purifier.php.
 */
class HtmlSanitizer
{
    public const PROFILE_EDITOR = 'editor';

    public const PROFILE_SURAT = 'surat';

    /**
     * Bersihkan HTML. Nilai null/kosong/non-string dikembalikan apa adanya.
     */
    public static function clean(mixed $html, string $profile = self::PROFILE_EDITOR): mixed
    {
        if (! is_string($html) || trim($html) === '') {
            return $html;
        }

        $bersih = clean($html, $profile);

        // iframe dengan src asing dibuang atributnya oleh purifier tetapi tagnya tersisa
        // (<iframe></iframe> kosong). Buang sekalian supaya tidak ada elemen yatim.
        return preg_replace('#<iframe(?![^>]*\ssrc=)[^>]*>\s*</iframe>#i', '', $bersih) ?? $bersih;
    }
}
