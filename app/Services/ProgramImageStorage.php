<?php

namespace App\Services;

use App\Models\Program;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Berkas gambar program: sampul dan rundown di public/image/program (nama dibuat
 * server, bukan nama dari user), serta gambar isi editor di disk "public".
 */
class ProgramImageStorage
{
    private const DIRECTORY = 'image/program';

    /**
     * Simpan sampul/rundown baru dan kembalikan nama berkas yang harus tersimpan di kolom.
     *
     * Berkas yang tidak diunggah mengikuti nilai program saat ini (null untuk program baru).
     * Bila diganti, berkas lama dihapus dari disk lebih dulu. Awalan tanggal-jam dipakai
     * bersama oleh kedua berkas: "<tanggal-jam>_<hash>" untuk sampul, "<tanggal-jam>_RD_<hash>"
     * untuk rundown.
     *
     * @return array{image: ?string, rundown: ?string}
     */
    public function store(?Program $current, ?UploadedFile $image, ?UploadedFile $rundown): array
    {
        $date = str_replace([' ', '-', ':'], '', date('Y-m-d H:i:s', time()));

        return [
            'image' => $this->replace($current?->image, $image, $date.'_'),
            'rundown' => $this->replace($current?->rundown, $rundown, $date.'_RD_'),
        ];
    }

    /**
     * Hapus semua berkas milik program: sampul, rundown, dan gambar isi editor.
     */
    public function deleteAllFor(Program $program): void
    {
        $this->deleteFile($program->image);
        $this->deleteFile($program->rundown);

        if ($program->content_images && is_array($program->content_images)) {
            foreach ($program->content_images as $imagePath) {
                if (Storage::disk('public')->exists($imagePath)) {
                    Storage::disk('public')->delete($imagePath);
                }
            }
        }
    }

    private function replace(?string $existing, ?UploadedFile $upload, string $prefix): ?string
    {
        if (! $upload) {
            return $existing;
        }

        $this->deleteFile($existing);

        $name = $prefix.$upload->hashName();
        $upload->move(public_path(self::DIRECTORY), $name);

        return $name;
    }

    private function deleteFile(?string $name): void
    {
        if ($name && file_exists(public_path(self::DIRECTORY.'/'.$name))) {
            unlink(public_path(self::DIRECTORY.'/'.$name));
        }
    }
}
