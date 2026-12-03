<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DataSertifikasi extends Model
{
    use HasFactory;

    /**
     * user_id (pemilik), status, dan catatan (catatan admin) sengaja tidak
     * fillable: set eksplisit di sisi server dengan forceFill([...])->save().
     */
    protected $fillable = ['schema_id', 'tujuan'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function schema()
    {
        return $this->belongsTo(Schema::class);
    }
    
}
