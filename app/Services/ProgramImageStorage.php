<?php

namespace App\Services;

use App\Models\Program;
use App\Support\ImageOptimizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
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
     * Berkas LAMA TIDAK dihapus di sini: pemanggil menyimpan ke database lebih dulu, lalu
     * memanggil deleteReplaced() bila sukses atau discardNew() bila gagal, supaya program
     * tidak pernah kehilangan sampul karena penyimpanan/pembaruan yang gagal. Bila rundown
     * gagal disimpan, sampul baru yang sudah tertulis dibuang lagi. Awalan tanggal-jam dipakai
     * bersama oleh kedua berkas: "<tanggal-jam>_<hash>" untuk sampul, "<tanggal-jam>_RD_<hash>"
     * untuk rundown.
     *
     * @return array{image: ?string, rundown: ?string}
     */
    public function store(?Program $current, ?UploadedFile $image, ?UploadedFile $rundown): array
    {
        $date = str_replace([' ', '-', ':'], '', date('Y-m-d H:i:s', time()));

        $before = ['image' => $current?->image, 'rundown' => $current?->rundown];
        $files = ['image' => $this->save($before['image'], $image, $date.'_'), 'rundown' => $before['rundown']];

        try {
            $files['rundown'] = $this->save($before['rundown'], $rundown, $date.'_RD_');
        } catch (\Throwable $e) {
            $this->discardNew($before, $files);

            throw $e;
        }

        return $files;
    }

    /**
     * Setelah database berhasil diperbarui: hapus berkas lama yang sudah diganti.
     *
     * @param  array{image: ?string, rundown: ?string}  $before  nilai kolom sebelum diubah
     * @param  array{image: ?string, rundown: ?string}  $after  hasil store()
     */
    public function deleteReplaced(array $before, array $after): void
    {
        foreach (['image', 'rundown'] as $kolom) {
            if (($before[$kolom] ?? null) !== ($after[$kolom] ?? null)) {
                $this->deleteQuietly($before[$kolom] ?? null);
            }
        }
    }

    /**
     * Bila simpan/perbarui database gagal: buang berkas baru yang sudah tertulis;
     * berkas lama dibiarkan utuh.
     *
     * @param  array{image: ?string, rundown: ?string}  $before
     * @param  array{image: ?string, rundown: ?string}  $after
     */
    public function discardNew(array $before, array $after): void
    {
        foreach (['image', 'rundown'] as $kolom) {
            if (($after[$kolom] ?? null) !== ($before[$kolom] ?? null)) {
                $this->deleteQuietly($after[$kolom] ?? null);
            }
        }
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

    private function save(?string $existing, ?UploadedFile $upload, string $prefix): ?string
    {
        if (! $upload) {
            return $existing;
        }

        $name = $prefix.$upload->hashName();
        $upload->move(public_path(self::DIRECTORY), $name);
        ImageOptimizer::optimizeAfterResponse(public_path(self::DIRECTORY.'/'.$name));

        return $name;
    }

    /**
     * Pembersihan setelah database sudah menentukan hasilnya (deleteReplaced) atau di dalam penanganan
     * kegagalan (discardNew): berkas yang gagal dihapus hanya dicatat, tidak boleh mengubah hasil request
     * atau menimpa pengecualian asli. Berkas sisa bisa dibersihkan manual.
     */
    private function deleteQuietly(?string $name): void
    {
        try {
            $this->deleteFile($name);
        } catch (\Throwable $e) {
            Log::warning('Gagal menghapus berkas gambar program', ['berkas' => $name, 'error' => $e->getMessage()]);
        }
    }

    private function deleteFile(?string $name): void
    {
        if ($name && file_exists(public_path(self::DIRECTORY.'/'.$name))) {
            ImageOptimizer::forget(public_path(self::DIRECTORY.'/'.$name));
            unlink(public_path(self::DIRECTORY.'/'.$name));
        }
    }
}
