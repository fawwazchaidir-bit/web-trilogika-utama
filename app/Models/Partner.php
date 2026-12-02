<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
   use HasFactory;

   protected $fillable = [
      'title',
      'image',
      'slug',
      'content',
   ];

   protected static function boot()
   {
      parent::boot();

      static::creating(function ($partner) {
         $partner->slug = static::generateUniqueSlug($partner->title);
      });

      static::updating(function ($partner) {
         if ($partner->isDirty('title')) {
            $partner->slug = static::generateUniqueSlug($partner->title, $partner->id);
         }
      });
   }

   protected static function generateUniqueSlug($title, $ignoreId = null)
   {
      $base = \Illuminate\Support\Str::slug($title);
      $slug = $base;
      $i = 2;
      while (static::where('slug', $slug)
         ->when($ignoreId, function ($q) use ($ignoreId) { $q->where('id', '!=', $ignoreId); })
         ->exists()) {
         $slug = $base.'-'.$i;
         $i++;
      }
      return $slug;
   }
}
