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
            // realpath() melempar ValueError (PHP 8) bila path memuat byte NUL; path berasal
            // dari kolom DB, jadi perlakukan sebagai berkas tidak ditemukan.
            if (str_contains($path, "\0")) {
                return '';
            }

            $realPath = realpath(public_path($path));

            // realpath() mengembalikan false bila berkas tidak ada. is_file(), bukan
            // file_exists(): direktori (mis. 'storage/' saat QR kosong) tidak boleh dibaca
            // sebagai gambar. isAllowed(): cegah path traversal ("../") dan symlink keluar.
            if ($realPath !== false && is_file($realPath) && self::isAllowed($realPath)) {
                $type = pathinfo($realPath, PATHINFO_EXTENSION);
                $data = file_get_contents($realPath);

                return 'data:image/'.$type.';base64,'.base64_encode($data);
            }

            // Berkas tidak ditemukan: string kosong mencegah kotak "X" error di PDF.
            return '';
        }

        return asset($path);
    }

    /**
     * Berkas hanya boleh dibaca bila hasil realpath() berada di dalam public_path()
     * atau di dalam target symlink resmi (config filesystems.links, mis. public/storage
     * -> storage/app/public), karena foto/QR disimpan lewat symlink tersebut.
     */
    private static function isAllowed(string $realPath): bool
    {
        $roots = [public_path()];

        foreach (config('filesystems.links', []) as $target) {
            $roots[] = $target;
        }

        foreach ($roots as $root) {
            $root = realpath($root);

            if ($root !== false && str_starts_with($realPath, $root.DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
