<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Participant extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'nik',
        'place_of_birth',
        'date_of_birth',
        'gender',
        'email',
        'phone',
        'address',
        'photo_path',
        'signature_path',
    ];

    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }
}
