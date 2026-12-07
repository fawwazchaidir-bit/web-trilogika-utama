<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Slug lama sebuah konten publik (program, artikel, portofolio, kategori) beserta id
 * konten yang kini memilikinya. Diisi otomatis oleh trait TracksSlugHistory.
 */
class SlugRedirect extends Model
{
    /** Panjang kolom old_slug (lihat migrasi create_slug_redirects_table). */
    public const MAX_SLUG_LENGTH = 191;

    protected $fillable = ['type', 'old_slug', 'model_id'];

    /** Kunci jenis konten dari nama kelas model, mis. App\Models\Program -> "program". */
    public static function typeOf(string $modelClass): string
    {
        return Str::snake(class_basename($modelClass));
    }

    /** Catat slug lama; bila slug itu sudah pernah tercatat, arahkan ke konten terbaru. */
    public static function remember(string $modelClass, string $oldSlug, int|string $modelId): void
    {
        static::updateOrCreate(
            ['type' => static::typeOf($modelClass), 'old_slug' => $oldSlug],
            ['model_id' => $modelId],
        );
    }

    /** Hapus catatan slug ini (dipakai saat sebuah konten kembali memakai slug tersebut). */
    public static function forget(string $modelClass, string $slug): void
    {
        static::where('type', static::typeOf($modelClass))->where('old_slug', $slug)->delete();
    }

    /**
     * Konten yang dulu memakai $slug (tanpa memicu query ke model yang sudah terhapus lunak),
     * atau null bila slug ini tidak pernah dipakai.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $modelClass
     * @return T|null
     */
    public static function resolve(string $modelClass, string $slug): ?Model
    {
        $id = static::where('type', static::typeOf($modelClass))->where('old_slug', $slug)->value('model_id');

        return $id ? $modelClass::find($id) : null;
    }
}
