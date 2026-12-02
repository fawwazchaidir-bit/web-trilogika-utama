<?php

namespace App\Models;

use Cviebrock\EloquentSluggable\Sluggable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Article extends Model
{
    use HasFactory, Sluggable;

    protected $fillable = ['title', 'content', 'image', 'slug', 'created_at'];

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
            return asset('image/article/' . $encoded);
        }
        return 'https://via.placeholder.com/600x400?text=No+Image';
    }

public function tags(){
    return $this->belongsToMany(Tag::class)->withTimestamps();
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
