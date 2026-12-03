<?php

namespace App\Models;

use App\Support\HtmlSanitizer;
use Illuminate\Database\Eloquent\Casts\Attribute;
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

    /**
     * Sanitasi HTML editor saat simpan (W1: stored XSS). Berlaku untuk create/update/fill.
     * Isi surat dirender dengan {!! !!} di halaman show dan PDF, jadi harus sudah bersih.
     */
    protected function isiSurat(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => HtmlSanitizer::clean($value, HtmlSanitizer::PROFILE_SURAT),
        );
    }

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
