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
        'kode_skema',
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

    public function eSertifs()
    {
        return $this->hasMany(ESertif::class);
    }

    public function sertifikatKompetensis()
    {
        return $this->hasMany(SertifikatKompetensi::class);
    }

    /**
     * Scope: tambahkan atribut boolean punya_esertif_terbit / punya_kompetensi_terbit
     * (sertifikat berstatus published) tanpa N+1, untuk dipakai DataTable.
     */
    public function scopeDenganStatusSertifikatTerbit($query)
    {
        return $query->withExists([
            'eSertifs as punya_esertif_terbit' => fn ($q) => $q->where('status', 'published'),
            'sertifikatKompetensis as punya_kompetensi_terbit' => fn ($q) => $q->where('status', 'published'),
        ]);
    }

    /**
     * Apakah peserta punya sertifikat yang sudah terbit (published)? Definisi sama dengan guard
     * pastikanBolehDiubah di ESertifController dan SertifikatKompetensiController.
     */
    public function punyaSertifikatTerbit(): bool
    {
        if (array_key_exists('punya_esertif_terbit', $this->attributes)) {
            return (bool) ($this->attributes['punya_esertif_terbit'] || ($this->attributes['punya_kompetensi_terbit'] ?? false));
        }

        return $this->eSertifs()->where('status', 'published')->exists()
            || $this->sertifikatKompetensis()->where('status', 'published')->exists();
    }

    /**
     * Versi punyaSertifikatTerbit() untuk dipakai DI DALAM transaksi sebelum menghapus peserta.
     * Semua baris sertifikat peserta dikunci (SELECT ... FOR UPDATE), sehingga publish yang sedang
     * berjalan (UPDATE pada baris yang sama) menunggu transaksi ini, dan publish yang sudah commit
     * terbaca di sini. Selalu membaca dari database, tidak memakai atribut withExists dari index.
     */
    public function punyaSertifikatTerbitTerkunci(): bool
    {
        $statusESertif = $this->eSertifs()->lockForUpdate()->pluck('status');
        $statusKompetensi = $this->sertifikatKompetensis()->lockForUpdate()->pluck('status');

        return $statusESertif->contains('published') || $statusKompetensi->contains('published');
    }
}
