<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SertifikatKompetensi extends Model
{
    use HasFactory, AuditsChanges;

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). */
    protected function auditAttributes(): array
    {
        return ['no_sertifikat', 'status', 'tanggal_terbit', 'predikat', 'program_id', 'peserta_id'];
    }

    protected $fillable = [
        'peserta_id',
        'program_id',
        'program_schedule_id',
        'schema_id',
        'no_sertifikat',
        'tanggal_terbit',
        'uuid',
        'status', // draft, published
        'qr_code_path',
        'predikat',
        'predikat_en',
    ];

    protected $casts = [
        'tanggal_terbit' => 'date',
    ];

    // Relationships
    public function peserta()
    {
        return $this->belongsTo(Peserta::class);
    }

    public function program()
    {
        return $this->belongsTo(Program::class)->withTrashed();
    }

    public function schema()
    {
        return $this->belongsTo(Schema::class)->withTrashed();
    }

    public function programSchedule()
    {
        return $this->belongsTo(ProgramSchedule::class, 'program_schedule_id')->withTrashed();
    }
}
