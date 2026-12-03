<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProgramImageController extends Controller
{
    private const DIRECTORY = 'program-content';

    private const FILE_RULES = 'file|image|mimes:jpg,jpeg,png,webp,gif|max:5120|dimensions:max_width=4000,max_height=4000';

    /**
     * Handle FilePond image upload.
     * Returns the stored file path as plain text (FilePond requirement).
     *
     * Nama file & ekstensi ditentukan server dari isi file (MIME), bukan dari
     * nama file kiriman user, sehingga file seperti "shell.php" tidak bisa
     * tersimpan sebagai .php.
     */
    public function upload(Request $request)
    {
        // FilePond bisa mengirim satu file (content_images) atau array
        // (content_images[]); keduanya harus tervalidasi.
        $request->validate(is_array($request->file('content_images'))
            ? ['content_images' => 'required|array|min:1', 'content_images.*' => self::FILE_RULES]
            : ['content_images' => 'required|'.self::FILE_RULES]);

        $file = Arr::wrap($request->file('content_images'))[0] ?? null;

        if (! $file) {
            return response('No file uploaded', 422)->header('Content-Type', 'text/plain');
        }

        try {
            $path = $file->store(self::DIRECTORY, 'public');
        } catch (\Throwable $e) {
            Log::error('FilePond upload error', ['message' => $e->getMessage()]);

            return response('Upload failed', 500)->header('Content-Type', 'text/plain');
        }

        return response($path, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * Handle FilePond image deletion (revert).
     * Hanya boleh menghapus file di dalam folder program-content/.
     */
    public function delete(Request $request)
    {
        $path = ltrim(trim((string) $request->getContent()), '/');

        abort_unless(
            Str::startsWith($path, self::DIRECTORY.'/')
                && ! Str::contains($path, ['..', '\\', "\0"]),
            422
        );

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);

            return response('Deleted', 200)->header('Content-Type', 'text/plain');
        }

        return response('File not found', 404)->header('Content-Type', 'text/plain');
    }
}
