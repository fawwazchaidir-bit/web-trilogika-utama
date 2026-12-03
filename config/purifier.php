<?php

/**
 * Konfigurasi HTMLPurifier (mews/purifier) untuk konten editor WYSIWYG
 * (Quill / Summernote). Dipakai lewat App\Support\HtmlSanitizer saat SIMPAN.
 *
 * Profil:
 *  - editor : program, artikel, portofolio (heading, list, tabel, gambar, link, YouTube/Vimeo)
 *  - surat  : isi surat (teks berformat saja; dirender ke PDF oleh Html2Pdf)
 *  - default: sama dengan editor (dipakai kalau clean() dipanggil tanpa profil)
 *
 * @link http://htmlpurifier.org/live/configdoc/plain.html
 */

// Folder cache HTMLPurifier. Di shared hosting folder bawaan library (vendor/) biasanya
// tidak bisa ditulis, jadi dipakai storage/app/purifier. Dibuat otomatis bila belum ada.
// Kalau tetap tidak bisa ditulis, cache definisi dimatikan (lebih lambat tapi tidak error).
$cachePath = storage_path('app/purifier');
if (! is_dir($cachePath)) {
    @mkdir($cachePath, 0755, true);
}
$cacheWritable = is_dir($cachePath) && is_writable($cachePath);

// Properti CSS inline yang diizinkan (tanpa url(), position, display, dsb).
$cssAllowed = [
    'color', 'background-color',
    'font', 'font-family', 'font-size', 'font-style', 'font-weight',
    'text-align', 'text-decoration', 'text-indent', 'line-height', 'vertical-align',
    'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
    'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    'width', 'height', 'max-width', 'float',
    'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
    'border-color', 'border-style', 'border-width', 'border-collapse',
    'list-style-type',
];

$editor = [
    'HTML.Doctype' => 'HTML 4.01 Transitional',
    // Tag + atribut yang dipakai Quill/Summernote. Atribut global: class, style, title, lang, dir.
    'HTML.Allowed' => implode(',', [
        '*[class|style|title|lang|dir]',
        'p[align]', 'div[align]', 'span', 'br', 'hr',
        'h1[align]', 'h2[align]', 'h3[align]', 'h4[align]', 'h5[align]', 'h6[align]',
        'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'del', 'ins', 'sub', 'sup', 'small', 'big',
        'blockquote', 'pre', 'code', 'kbd', 'samp', 'abbr[title]', 'cite', 'q', 'center',
        'font[color|size|face]',
        'ul[type]', 'ol[type|start]', 'li[value]', 'dl', 'dt', 'dd',
        'a[href|target|rel|title]',
        'img[src|alt|title|width|height|align|border|hspace|vspace]',
        'table[border|cellpadding|cellspacing|width|align|summary|bgcolor]',
        'caption', 'thead', 'tbody', 'tfoot', 'colgroup[span|width]', 'col[span|width]',
        'tr[align|valign|bgcolor]',
        'td[colspan|rowspan|width|height|align|valign|bgcolor|nowrap]',
        'th[colspan|rowspan|width|height|align|valign|bgcolor|nowrap|scope]',
        // iframe hanya lolos bila src cocok URI.SafeIframeRegexp (YouTube/Vimeo)
        'iframe[src|width|height|frameborder|allowfullscreen|title]',
    ]),
    'CSS.AllowedProperties' => $cssAllowed,
    // Jangan mengecilkan gambar lama yang lebih lebar dari 1200px.
    'CSS.MaxImgLength' => null,
    'HTML.MaxImgLength' => null,
    // Tidak mengubah/menormalkan markup lama lebih dari yang perlu.
    'HTML.TidyLevel' => 'none',
    'AutoFormat.AutoParagraph' => false,
    'AutoFormat.RemoveEmpty' => false,
    // Link: hanya skema aman. "data" hanya lolos untuk gambar (png/jpeg/gif) dan tidak untuk href.
    'URI.AllowedSchemes' => ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'data' => true],
    'Attr.AllowedFrameTargets' => ['_blank', '_self'],
    'Attr.AllowedRel' => ['noopener', 'noreferrer', 'nofollow', 'external'],
    'Attr.EnableID' => false,
    // iframe: hanya YouTube dan Vimeo
    'HTML.SafeIframe' => true,
    'URI.SafeIframeRegexp' => '%^(https?:)?//(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/)%',
];

$surat = [
    'HTML.Doctype' => 'HTML 4.01 Transitional',
    'HTML.Allowed' => implode(',', [
        '*[class|style]',
        'p[align]', 'div[align]', 'span', 'br',
        'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup', 'blockquote',
        'ul[type]', 'ol[type|start]', 'li[value]',
    ]),
    'CSS.AllowedProperties' => [
        'color', 'background-color',
        'font-family', 'font-size', 'font-style', 'font-weight',
        'text-align', 'text-decoration', 'text-indent', 'line-height',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'list-style-type',
    ],
    'HTML.TidyLevel' => 'none',
    'AutoFormat.AutoParagraph' => false,
    'AutoFormat.RemoveEmpty' => false,
    'Attr.EnableID' => false,
];

if (! $cacheWritable) {
    $editor['Cache.DefinitionImpl'] = null;
    $surat['Cache.DefinitionImpl'] = null;
}

return [
    'encoding' => 'UTF-8',
    'finalize' => true,
    'ignoreNonStrings' => false,
    'cachePath' => $cachePath,
    'cacheFileMode' => 0755,
    'settings' => [
        'default' => $editor,
        'editor' => $editor,
        'surat' => $surat,

        // Atribut tambahan yang tidak ada di definisi bawaan HTMLPurifier.
        'custom_definition' => [
            'id' => 'trilogika-editor',
            'rev' => 1,
            'debug' => ! $cacheWritable,
            'attributes' => [
                ['iframe', 'allowfullscreen', 'Bool'],
            ],
        ],
    ],
];
