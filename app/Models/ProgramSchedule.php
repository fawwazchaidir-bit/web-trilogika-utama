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

    /** Catatan jadwal bawaan program LMS (App\Actions\Program\CreateDefaultSchedule dan perintah AddSchedulesToLmsPrograms). */
    public const CATATAN_SELF_PACED = 'Online Self-Paced Learning - Belajar Mandiri';

    /**
     * Rentang (hari) terpanjang untuk sebuah kelas berjadwal. Jadwal yang lebih panjang dari ini bukan kelas
     * yang berlangsung pekan tertentu, melainkan belajar mandiri yang selalu terbuka (jadwal bawaan LMS: 10 tahun).
     */
    public const BATAS_HARI_KELAS_BERJADWAL = 366;

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    /**
     * Jadwal belajar mandiri (self-paced), bukan kelas yang berlangsung pada pekan tertentu: bercatatan self-paced
     * (jadwal bawaan program LMS) atau berentang lebih panjang dari BATAS_HARI_KELAS_BERJADWAL. Jadwal seperti ini
     * "berjalan" setiap pekan, jadi tidak ikut dihitung sebagai jadwal minggu ini di dashboard.
     */
    public function isSelfPaced(): bool
    {
        if (is_string($this->notes) && stripos($this->notes, 'self-paced') !== false) {
            return true;
        }

        return $this->start_time !== null && $this->end_time !== null
            && $this->start_time->diffInDays($this->end_time) > self::BATAS_HARI_KELAS_BERJADWAL;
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
