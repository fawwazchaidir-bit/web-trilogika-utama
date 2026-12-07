<?php

namespace App\Models;

use App\Models\Concerns\TracksSlugHistory;
use App\Support\HtmlSanitizer;
use Cviebrock\EloquentSluggable\Sluggable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Article extends Model
{
    use HasFactory, Sluggable, TracksSlugHistory;

    protected $fillable = ['title', 'content', 'image', 'image_alt', 'slug', 'meta_title', 'meta_description', 'created_at'];

    /**
     * Accessor: safe image URL with encoding & fallback
     */
    public function getImageUrlAttribute(): string
    {
        $file = $this->image;
        if (!$file) {
            // local placeholder asset (create one if needed) else external
            return asset('newfront/assets/img/placeholder-article.png');
        }
        // Encode filename for URL safety (spaces etc.)
        $encoded = rawurlencode($file);
        $fullPath = public_path('image/article/' . $file);
        if (file_exists($fullPath)) {
            // Salinan WebP (foto.jpg.webp) dipakai bila ada: lihat ImageOptimizer / images:webp.
            return asset('image/article/' . $encoded . (is_file($fullPath . '.webp') ? '.webp' : ''));
        }
        return 'https://via.placeholder.com/600x400?text=No+Image';
    }

public function tags(){
    return $this->belongsToMany(Tag::class)->withTimestamps();
}

    /**
     * Sanitasi HTML editor saat simpan (W1: stored XSS). Berlaku untuk create/update/fill.
     * Halaman publik merender kolom ini dengan {!! !!}, jadi isinya harus sudah bersih.
     */
    protected function content(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => HtmlSanitizer::clean($value, HtmlSanitizer::PROFILE_EDITOR),
        );
    }

    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'title',
            ],
        ];
    }
}
