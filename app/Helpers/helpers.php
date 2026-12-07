<?php

if (!function_exists('pdf_path')) {
    function pdf_path($path)
    {
        return 'file://' . public_path($path);
    }
}

if (!function_exists('format_duration')) {
    function format_duration($startDate, $endDate)
    {
        if (!$startDate || !$endDate) {
            return '';
        }
        $start = \Carbon\Carbon::parse($startDate);
        $end = \Carbon\Carbon::parse($endDate);

        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $end->translatedFormat('d F Y');
        }

        if ($start->format('Y-m') === $end->format('Y-m')) {
            return $start->translatedFormat('d') . ' - ' . $end->translatedFormat('d F Y');
        } elseif ($start->format('Y') === $end->format('Y')) {
            return $start->translatedFormat('d F') . ' - ' . $end->translatedFormat('d F Y');
        } else {
            return $start->translatedFormat('d F Y') . ' - ' . $end->translatedFormat('d F Y');
        }
    }
}

if (!function_exists('seo')) {
    /**
     * Perakit meta SEO untuk request yang sedang berjalan (satu instance per request).
     * Disimpan di attributes request, bukan singleton container, supaya tidak bocor
     * antar request (mis. beberapa request dalam satu test).
     */
    function seo(): \App\Support\Seo\SeoManager
    {
        $request = request();
        $manager = $request->attributes->get('_seo');

        if (!$manager instanceof \App\Support\Seo\SeoManager) {
            $manager = new \App\Support\Seo\SeoManager();
            $request->attributes->set('_seo', $manager);
        }

        return $manager;
    }
}

if (!function_exists('wa_number')) {
    /** Nomor WhatsApp tujuan lead (admisi), format internasional tanpa + (config/contact.php). */
    function wa_number(): string
    {
        return preg_replace('/\D+/', '', (string) config('contact.whatsapp'));
    }
}

if (!function_exists('wa_url')) {
    /** Tautan wa.me ke nomor WhatsApp lembaga, dengan teks awal opsional. */
    function wa_url(?string $message = null): string
    {
        $url = 'https://wa.me/'.wa_number();

        return filled($message) ? $url.'?text='.rawurlencode($message) : $url;
    }
}

if (!function_exists('phone_number')) {
    /** Nomor telepon/hotline tampilan, format internasional tanpa + (config/contact.php). */
    function phone_number(): string
    {
        return preg_replace('/\D+/', '', (string) config('contact.phone'));
    }
}

if (!function_exists('phone_display')) {
    /** "6285701246319" -> "+62 857-0124-6319". */
    function phone_display(?string $number = null): string
    {
        $digits = preg_replace('/\D+/', '', $number ?? phone_number());
        if (!str_starts_with($digits, '62') || strlen($digits) < 10) {
            return '+'.$digits;
        }

        $local = substr($digits, 2);

        return '+62 '.substr($local, 0, 3).'-'.substr($local, 3, 4).'-'.substr($local, 7);
    }
}

if (!function_exists('demote_h1')) {
    /**
     * Turunkan <h1> di dalam isi buatan editor (program/artikel/portofolio) menjadi <h2>:
     * halaman hanya boleh punya satu h1, yaitu judul halaman itu sendiri.
     */
    function demote_h1(?string $html): string
    {
        return preg_replace(['/<h1(?=[\s>])/i', '/<\/h1>/i'], ['<h2', '</h2>'], (string) $html);
    }
}

if (!function_exists('img_url')) {
    /**
     * URL gambar di folder public. Bila ada salinan WebP berdampingan ("foto.jpg.webp"; dibuat saat
     * unggah atau oleh `php artisan images:webp`), URL .webp yang dipakai; bila tidak, berkas aslinya.
     */
    function img_url(?string $relativePath): string
    {
        $relativePath = ltrim((string) $relativePath, '/');

        return asset(is_file(public_path($relativePath.'.webp')) ? $relativePath.'.webp' : $relativePath);
    }
}
