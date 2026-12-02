<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Peserta extends Model
{
    use HasFactory;

    protected $fillable = [
        'nama',
        'nik',
        'email',
        'telepon',
        'tanggal_lahir',
        'tempat_lahir',
        'jenis_kelamin',
        'warga_negara',
        'pendidikan',
        'alamat',
        'kode_pos',
        'nama_sekolah',
        'status',
        'program_id',
        'foto',
    ];

    protected $casts = [
        'tanggal_lahir' => 'date',
    ];

    /**
     * Relationship: Peserta belongs to a Program
     */
    public function program()
    {
        return $this->belongsTo(Program::class)->withTrashed();
    }
}
