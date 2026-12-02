<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FbAds extends Model
{
    use HasFactory;

    // Kolom yang bisa diisi
    protected $fillable = ['title', 'price', 'image', 'link', 'pixels'];
    /**
     * Relasi dengan model FbMessage (One-to-Many)
     */
    public function fbmessages()
    {
        return $this->hasMany(FbMessage::class, 'fbads_id');
    }
}
