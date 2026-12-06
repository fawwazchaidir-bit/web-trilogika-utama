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

            if ($model->isDirty('slug') && filled($old) && $old !== $model->slug) {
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
