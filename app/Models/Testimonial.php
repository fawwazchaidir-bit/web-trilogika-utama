<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Testimonial extends Model
{
    protected $fillable = [
        'name',
        'testimonial',
        'position',
        'company',
        'youtube_url',
        'rating',
        'photo',
        'is_active',
        'is_highlight',
    ];
}
