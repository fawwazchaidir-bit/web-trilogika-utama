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

    /** Batas piksel agar GD tidak menghabiskan memori pada foto raksasa (~ 40 megapiksel). */
    private const MAX_PIXELS = 40_000_000;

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
     * Buat salinan WebP dari $path (path absolut). Mengembalikan path .webp, atau null bila
     * tidak dibuat (format tidak didukung, GD tanpa WebP, hasilnya tidak lebih kecil, atau gagal).
     */
    public static function optimize(string $path, int $maxWidth = self::MAX_WIDTH, int $quality = self::QUALITY): ?string
    {
        if (! self::supported() || ! is_file($path) || filesize($path) < self::MIN_BYTES) {
            return null;
        }

        $target = self::webpPath($path);

        try {
            $info = @getimagesize($path);
            if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                return null;
            }
            if ($info[0] * $info[1] > self::MAX_PIXELS) {
                Log::warning('Gambar terlalu besar untuk dibuat WebP', ['berkas' => $path]);

                return null;
            }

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
