<?php

namespace App\Models;

use App\Support\HtmlSanitizer;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Cviebrock\EloquentSluggable\Sluggable;

class Portofolio extends Model
{
    use HasFactory, Sluggable;

    protected $fillable = ['title', 'content', 'image', 'slug','created_at'];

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
