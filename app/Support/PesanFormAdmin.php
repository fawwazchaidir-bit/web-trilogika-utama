<?php

namespace App\Support;

/**
 * Pesan validasi berbahasa Indonesia untuk gambar sampul form konten admin (program, artikel,
 * portofolio), kegagalan yang paling sering: pesan bawaan Laravel ("must not be greater than
 * 2048 kilobytes") sulit dipahami admin konten. Pesan field lain tetap memakai terjemahan bawaan
 * Laravel (diuji ProgramAdminTest), jadi tidak diubah di sini (S10).
 */
class PesanFormAdmin
{
    /**
     * Pesan untuk field image (batas ukuran gambar 2 MB).
     *
     * @return array<string, string>
     */
    public static function gambar(): array
    {
        return [
            'image.image' => 'File gambar harus berupa gambar (JPG, PNG, atau GIF).',
            'image.mimes' => 'Format gambar harus JPG, JPEG, PNG, atau GIF.',
            'image.max' => 'Ukuran gambar maksimal 2 MB. Kecilkan gambar lalu unggah lagi.',
            'image.uploaded' => 'Gambar gagal diunggah. Pastikan ukurannya tidak lebih dari 2 MB.',
        ];
    }
}
