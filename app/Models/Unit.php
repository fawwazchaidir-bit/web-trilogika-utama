<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    use HasFactory;

    protected $fillable = [
        'schema_id',
        'code',
        'title',
        'hours',
        'order_number',
    ];

    public function schema()
    {
        return $this->belongsTo(Schema::class);
    }

    public function certificates()
    {
        return $this->belongsToMany(Certificate::class)
            ->withPivot('order_number')
            ->withTimestamps();
    }
}
