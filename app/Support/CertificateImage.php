<?php

namespace App\Support;

/**
 * Resolusi sumber gambar pada view sertifikat.
 *
 * Menggantikan fungsi global imgPath() yang sebelumnya dideklarasikan di dalam
 * Blade (fatal "Cannot redeclare imgPath()" pada render kedua dalam satu proses).
 * Static method aman dipanggil berulang kali.
 */
class CertificateImage
{
    /**
     * Untuk tampilan PDF, gambar di-embed sebagai data URI base64 (string kosong
     * bila berkas tidak ditemukan). Untuk tampilan web biasa, kembalikan URL asset().
     *
     * @param  string  $path  Path relatif terhadap public_path()
     */
    public static function path(string $path, bool $isPdfView): string
    {
        if ($isPdfView) {
            $realPath = public_path($path);

            // is_file(), bukan file_exists(): direktori (mis. 'storage/' saat QR kosong)
            // tidak boleh dibaca sebagai gambar.
            if (is_file($realPath)) {
                $type = pathinfo($realPath, PATHINFO_EXTENSION);
                $data = file_get_contents($realPath);

                return 'data:image/'.$type.';base64,'.base64_encode($data);
            }

            // Berkas tidak ditemukan: string kosong mencegah kotak "X" error di PDF.
            return '';
        }

        return asset($path);
    }
}
