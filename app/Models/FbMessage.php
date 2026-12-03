<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FbMessage extends Model
{
    use HasFactory, SoftDeletes;
    
    /**
     * Data dari formulir lead publik. status (check/uncheck) hanya diubah
     * admin di sisi server, jadi tidak fillable.
     */
    protected $fillable = ['fbads_id', 'name', 'no_tlp', 'instansi'];

    public function fbads(){
        return $this->belongsTo(FbAds::class);
    }
}
