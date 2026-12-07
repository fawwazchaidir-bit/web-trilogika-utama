<?php

namespace App\Models\Concerns;

use App\Models\SlugRedirect;

/**
 * Catat slug lama setiap kali slug sebuah model berubah, agar URL lama dialihkan 301
 * (lihat SlugRedirect::resolve di controller publik). Berlaku untuk model berkolom `slug`.
 */
trait TracksSlugHistory
{
    public static function bootTracksSlugHistory(): void
    {
        static::updating(function ($model) {
            $old = $model->getOriginal('slug');

            // Kolom slug_redirects.old_slug hanya 191 karakter: slug lama yang lebih panjang dilewati supaya
            // menyimpan perubahan konten tidak gagal (MySQL strict: "Data too long"); URL lamanya cukup 404.
            if ($model->isDirty('slug') && filled($old) && $old !== $model->slug && mb_strlen((string) $old) <= SlugRedirect::MAX_SLUG_LENGTH) {
                SlugRedirect::remember(static::class, (string) $old, $model->getKey());
            }
        });

        // Slug yang kini dipakai tidak boleh sekaligus tercatat sebagai slug lama (hindari redirect berputar).
        static::saved(function ($model) {
            if (filled($model->slug) && ($model->wasRecentlyCreated || $model->wasChanged('slug'))) {
                SlugRedirect::forget(static::class, (string) $model->slug);
            }
        });
    }
}
