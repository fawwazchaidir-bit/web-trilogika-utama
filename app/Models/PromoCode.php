<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class PromoCode extends Model
{
    use HasFactory;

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
            return ceil($price * ($this->value / 100));
        }
        return min($this->value, $price); // Tidak boleh lebih dari harga
    }

    /**
     * Increment used_count
     */
    public function incrementUsage()
    {
        $this->increment('used_count');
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
     * Check if usage limit reached
     */
    public function isUsageLimitReached()
    {
        if (!$this->max_usage) {
            return false; // No limit
        }
        return $this->used_count >= $this->max_usage;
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
            return 'Kode promo tidak aktif';
        }
        if ($this->isExpired()) {
            return 'Kode promo sudah expired';
        }
        if ($this->isUsageLimitReached()) {
            return 'Kuota penggunaan kode sudah habis';
        }
        if ($programId && !$this->isValidForProgram($programId)) {
            return 'Kode promo tidak berlaku untuk program ini';
        }
        return null;
    }
}
