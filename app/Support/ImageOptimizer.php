<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Membuat salinan WebP berdampingan dengan gambar unggahan: "foto.jpg" -> "foto.jpg.webp".
 *
 * Berkas asli TIDAK diubah atau dihapus dan nama di database tetap sama, jadi tidak ada
 * migrasi data dan tidak ada tautan lama yang putus. Tampilan memakai img_url() yang
 * memilih .webp bila ada. Gagal membuat WebP (GD tanpa dukungan WebP, memori kurang,
 * berkas rusak) tidak pernah menggagalkan unggahan: situs tetap memakai berkas asli.
 */
class ImageOptimizer
{
    public const MAX_WIDTH = 1600;

    public const QUALITY = 80;

    /**
     * Batas piksel agar GD tidak menghabiskan memori pada foto raksasa (16 megapiksel, cukup untuk foto ponsel
     * 4608x3456). GD memegang ~4 byte per piksel, ditambah salinan kerja saat diputar/diubah ukurannya.
     */
    public const MAX_PIXELS = 16_000_000;

    /** Byte memori per piksel selama konversi: gambar hasil decode (4) + sedikit cadangan untuk salinan kecil hasil resize. */
    private const BYTES_PER_PIXEL = 5;

    /** Foto ponsel yang harus diputar (EXIF) butuh satu salinan penuh lagi saat imagerotate: 4 + 4 byte per piksel. */
    private const BYTES_PER_PIXEL_ROTATED = 8;

    /** Cadangan memori di luar gambar (buffer WebP, overhead PHP). */
    private const MEMORY_HEADROOM = 8_388_608;

    /** Gambar lebih kecil dari ini (ikon, thumbnail) tidak layak dikonversi: untungnya tidak terasa. */
    public const MIN_BYTES = 20_000;

    public static function supported(): bool
    {
        return function_exists('imagewebp') && function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng');
    }

    public static function webpPath(string $path): string
    {
        return $path.'.webp';
    }

    /**
     * Jalankan optimize() SESUDAH respons terkirim ke browser, supaya unggahan admin tidak menunggu
     * decode/encode gambar (dan tidak ikut kena batas waktu/memori request). Dipakai oleh semua
     * controller unggahan; hasilnya sama persis dengan optimize().
     */
    public static function optimizeAfterResponse(string $path, int $maxWidth = self::MAX_WIDTH, int $quality = self::QUALITY): void
    {
        dispatch(function () use ($path, $maxWidth, $quality) {
            self::optimize($path, $maxWidth, $quality);
        })->afterResponse();
    }

    public const SKIP_UNSUPPORTED = 'tidak didukung';

    public const SKIP_SMALL = 'terlalu kecil';

    public const SKIP_TOO_MANY_PIXELS = 'terlalu besar';

    public const SKIP_MEMORY = 'memori kurang';

    /**
     * Alasan sebuah gambar TIDAK akan dikonversi, atau null bila layak. Dicek SEBELUM gambar didecode,
     * karena kehabisan memori di GD adalah fatal error yang tidak bisa ditangkap try/catch dan
     * mematikan seluruh proses (request unggah atau perintah images:webp).
     */
    public static function skipReason(string $path): ?string
    {
        if (! self::supported() || ! is_file($path)) {
            return self::SKIP_UNSUPPORTED;
        }
        if (filesize($path) < self::MIN_BYTES) {
            return self::SKIP_SMALL;
        }

        $info = @getimagesize($path);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return self::SKIP_UNSUPPORTED;
        }

        $pixels = $info[0] * $info[1];
        if ($pixels > self::MAX_PIXELS) {
            return self::SKIP_TOO_MANY_PIXELS;
        }
        $perPixel = ($info[2] === IMAGETYPE_JPEG && self::needsRotation($path)) ? self::BYTES_PER_PIXEL_ROTATED : self::BYTES_PER_PIXEL;
        if (! self::memoryEnough($pixels * $perPixel + self::MEMORY_HEADROOM)) {
            return self::SKIP_MEMORY;
        }

        return null;
    }

    /** Apakah EXIF JPEG ini meminta diputar 90/180 derajat (butuh salinan penuh tambahan)? */
    private static function needsRotation(string $path): bool
    {
        if (! function_exists('exif_read_data')) {
            return false;
        }

        $exif = @exif_read_data($path);

        return in_array((int) ($exif['Orientation'] ?? 1), [3, 6, 8], true);
    }

    /** Cukupkah sisa memory_limit PHP untuk tambahan $bytes? */
    private static function memoryEnough(int $bytes): bool
    {
        $limit = self::memoryLimitBytes();
        if ($limit < 0) {
            return true; // tanpa batas
        }

        return $limit - memory_get_usage(true) >= $bytes;
    }

    /** memory_limit dalam byte; -1 bila tanpa batas. */
    public static function memoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return -1;
        }

        $value = (int) $raw;
        switch (strtolower(substr($raw, -1))) {
            case 'g':
                $value *= 1024;
                // no break
            case 'm':
                $value *= 1024;
                // no break
            case 'k':
                $value *= 1024;
        }

        return $value;
    }

    /**
     * Buat salinan WebP dari $path (path absolut). Mengembalikan path .webp, atau null bila
     * tidak dibuat (format tidak didukung, GD tanpa WebP, hasilnya tidak lebih kecil, atau gagal).
     */
    public static function optimize(string $path, int $maxWidth = self::MAX_WIDTH, int $quality = self::QUALITY): ?string
    {
        $reason = self::skipReason($path);
        if ($reason !== null) {
            if (in_array($reason, [self::SKIP_TOO_MANY_PIXELS, self::SKIP_MEMORY], true)) {
                Log::warning('Gambar dilewati, tidak dibuat WebP: '.$reason, ['berkas' => $path]);
            }

            return null;
        }

        $target = self::webpPath($path);

        try {
            $info = @getimagesize($path);

            $image = $info[2] === IMAGETYPE_JPEG ? @imagecreatefromjpeg($path) : @imagecreatefrompng($path);
            if (! $image) {
                return null;
            }

            if ($info[2] === IMAGETYPE_JPEG) {
                $image = self::applyExifOrientation($image, $path);
            } else {
                imagepalettetotruecolor($image);
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }

            if (imagesx($image) > $maxWidth) {
                $resized = imagescale($image, $maxWidth, -1, IMG_BICUBIC);
                if ($resized) {
                    imagedestroy($image);
                    $image = $resized;
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                }
            }

            $ok = imagewebp($image, $target, $quality);
            imagedestroy($image);

            // WebP yang tidak lebih kecil dari aslinya tidak ada gunanya (ikon kecil, dll.).
            if (! $ok || ! is_file($target) || filesize($target) === 0 || filesize($target) >= filesize($path)) {
                @unlink($target);

                return null;
            }

            return $target;
        } catch (\Throwable $e) {
            @unlink($target);
            Log::warning('Gagal membuat salinan WebP', ['berkas' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Hapus salinan WebP milik $path (dipanggil saat gambar asli diganti atau dihapus). */
    public static function forget(?string $path): void
    {
        if ($path) {
            @unlink(self::webpPath($path));
        }
    }

    /**
     * Foto dari ponsel menyimpan arah putar di EXIF; browser memutarnya sendiri untuk berkas asli,
     * tetapi WebP hasil GD tidak membawa EXIF, jadi arahnya harus diterapkan ke piksel.
     *
     * @param  \GdImage  $image
     * @return \GdImage
     */
    private static function applyExifOrientation($image, string $path)
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        // 2 dan 4 hanya cermin; 3/6/8 putaran (kamera ponsel hanya menghasilkan 1, 3, 6, 8).
        if (in_array($orientation, [2, 4], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $rotate = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if ($rotate !== 0) {
            $rotated = imagerotate($image, $rotate, 0);
            if ($rotated) {
                imagedestroy($image);
                $image = $rotated;
            }
        }

        return $image;
    }
}
