<?php

namespace App\Models;

use Carbon\Carbon;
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

    /**
     * Sumber tunggal aturan jadwal: terbuka untuk pendaftaran bila status 'open' dan end_time belum lewat.
     * end_time NULL berarti tanpa batas akhir. Batas: end_time == sekarang masih terbuka (lte),
     * baru tutup sedetik setelahnya. Perbandingan memakai Carbon::now() (zona waktu aplikasi).
     */
    public function isOpenForRegistration(): bool
    {
        if ($this->status !== 'open') {
            return false;
        }

        return $this->end_time === null || Carbon::now()->lte($this->end_time);
    }
}
