<?php

namespace App\Models;

use App\Models\Concerns\TracksSlugHistory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use HasFactory, TracksSlugHistory;

    protected $fillable = [
        'name',
        'slug',
        'parent_id',
        'image',
        'meta_title',
        'meta_description',
    ];

    protected $appends = ['image_url'];

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function programs()
    {
        return $this->hasMany(Program::class, 'category_id');
    }

    /**
     * Get the image URL with fallback to default image
     */
    public function getImageUrlAttribute()
    {
        if ($this->image) {
            // Check if it's a full URL
            if (str_starts_with($this->image, 'http://') || str_starts_with($this->image, 'https://')) {
                return $this->image;
            }
            
            // Check if file exists in category folder
            if (file_exists(public_path('image/category/' . $this->image))) {
                return img_url('image/category/' . $this->image);
            }
        }
        
        // Fallback to default image
        return asset('image/templageimgcategory.webp');
    }
}
