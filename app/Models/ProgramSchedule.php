<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProgramSchedule extends Model
{
    use HasFactory, SoftDeletes;
    protected $table = 'program_schedules';

    protected $fillable = [
        'program_id',
        'start_time',
        'end_time',
        'quota',
        'status',
        'notes',
    ];

    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
    ];

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }
}
