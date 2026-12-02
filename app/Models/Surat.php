<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Surat extends Model
{
    use HasFactory;

    protected $fillable = [
        'nomor_surat',
        'tipe',
        'perihal',
        'sequence',
        'custom_number',
        'tanggal_surat',
        'tujuan_nama',
        'tujuan_perusahaan',
        'tujuan_tempat',
        'salam_pembuka',
        'isi_surat',
        'lampiran',
        'penandatangan_nama',
        'penandatangan_jabatan',
        'uuid',
        'qr_code_path',
        'status',
        'created_by',
    ];

    protected $casts = [
        'tanggal_surat' => 'date',
    ];

    // Relationships
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Scopes
    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    // Helpers
    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }
}
