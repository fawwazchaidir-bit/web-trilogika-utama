<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\ReservesUsageQuota;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class PromoCode extends Model
{
    use HasFactory, ReservesUsageQuota, AuditsChanges;

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). */
    protected function auditAttributes(): array
    {
        return ['code', 'name', 'value', 'is_percentage', 'is_active', 'expired_at', 'max_usage'];
    }

    protected $fillable = [
        'code',
        'name',
        'value',
        'is_percentage',
        'is_active',
        'expired_at',
        'max_usage',
        'used_count',
        'created_by',
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'is_percentage' => 'boolean',
        'is_active' => 'boolean',
        'used_count' => 'integer',
        'max_usage' => 'integer',
        'expired_at' => 'datetime',
    ];

    /**
     * Relasi ke user yang membuat kode
     */
    public function creator()
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    /**
     * Relasi ke pendaftaran yang menggunakan kode ini
     */
    public function pesanPrograms()
    {
        return $this->hasMany(\App\Models\PesanProgram::class, 'promo_code_id');
    }

    /**
     * Relasi ke program yang bisa menggunakan kode ini (many-to-many)
     */
    public function programs()
    {
        return $this->belongsToMany(\App\Models\Program::class, 'promo_code_program');
    }

    /**
     * Hitung nilai diskon berdasarkan harga
     */
    public function calculateDiscount($price)
    {
        if ($this->is_percentage) {
            // Persen di atas 100 (data lama) tidak boleh menghasilkan diskon/cashback melebihi harga
            return min(ceil($price * ($this->value / 100)), $price);
        }
        return min($this->value, $price); // Tidak boleh lebih dari harga
    }

    protected function usageForeignKey(): string
    {
        return 'promo_code_id';
    }

    /**
     * Check if code is expired
     */
    public function isExpired()
    {
        if (!$this->expired_at) {
            return false;
        }
        return Carbon::now()->greaterThan($this->expired_at);
    }

    /**
     * Check if code is valid for use (general check)
     */
    public function isValid()
    {
        if (!$this->is_active) return false;
        if ($this->isExpired()) return false;
        if ($this->isUsageLimitReached()) return false;
        return true;
    }

    /**
     * Check if code is valid for a specific program
     */
    public function isValidForProgram($programId)
    {
        if (!$this->isValid()) return false;
        
        // Check if linked to ANY programs
        if ($this->programs()->count() === 0) {
            return true; // Tidak di-link = Berlaku untuk SEMUA program (Global)
        }
        
        // Check if linked to THIS specific program
        return $this->programs()->where('programs.id', $programId)->exists();
    }

    /**
     * Get validation error message
     */
    public function getValidationError($programId = null)
    {
        if (!$this->is_active) {
            return 'Kode ini sedang tidak aktif.';
        }
        if ($this->isExpired()) {
            return 'Kode ini sudah kedaluwarsa.';
        }
        if ($this->isUsageLimitReached()) {
            return 'Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.';
        }
        if ($programId && !$this->isValidForProgram($programId)) {
            return 'Kode ini tidak berlaku untuk program ini.';
        }
        return null;
    }
}
