<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Support\AuditLog;
use App\Support\FiturModul;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory, AuditsChanges;

    /** Atribut yang dicatat ke log aktivitas (lihat AuditsChanges). */
    protected function auditAttributes(): array
    {
        return ['key', 'value', 'type'];
    }

    /**
     * Nilai Setting hanya dicatat bila kuncinya ada di daftar putih (lihat AuditLog::LOGGABLE_SETTING_KEYS); untuk kunci
     * lain, yang tercatat hanya bahwa kunci itu diubah. Kunci lama ikut diperiksa supaya mengganti nama kunci tidak
     * membuka nilai lama maupun baru: satu saja kunci yang tidak terdaftar menyembunyikan seluruhnya.
     */
    protected function sanitizeAuditProperties(array $properties): array
    {
        // Aturannya satu tempat dengan sisi baca halaman Log Aktivitas (AuditLog::maskSettingValues).
        return AuditLog::maskSettingValues($properties, [$this->key, $this->getOriginal('key')]);
    }

    protected $fillable = [
        'key',
        'value',
        'type',
        'description',
    ];

    /**
     * Cache status modul (FiturModul::aktif) harus ikut usang saat barisnya berubah, apa pun jalur penulisnya
     * (tinker, kode lain): kunci fitur_* di luar FiturModul::atur() tidak boleh meninggalkan nilai lama di cache.
     */
    protected static function booted(): void
    {
        $lupakan = fn (Setting $setting) => FiturModul::lupakanUntukKunciSetting($setting->key, $setting->getOriginal('key'));

        static::saved($lupakan);
        static::deleted($lupakan);
    }

    /**
     * Get setting value by key
     * 
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function getValue($key, $default = null)
    {
        $setting = self::where('key', $key)->first();

        if (!$setting) {
            return $default;
        }

        return $setting->value;
    }

    /**
     * Set setting value
     * 
     * @param string $key
     * @param mixed $value
     * @param string $type
     * @param string $description
     * @return Setting
     */
    public static function setValue($key, $value, $type = 'text', $description = null)
    {
        // Kunci fitur_* (tombol ON/OFF modul) hanya boleh ditulis lewat FiturModul::atur(), yang mencatat jejak audit.
        if (str_starts_with((string) $key, FiturModul::AWALAN_KUNCI)) {
            throw new \InvalidArgumentException('Kunci berawalan "'.FiturModul::AWALAN_KUNCI.'" hanya boleh ditulis lewat FiturModul::atur().');
        }

        $setting = self::updateOrCreate(
            ['key' => $key],
            [
                'value' => $value,
                'type' => $type,
                'description' => $description ?? self::where('key', $key)->value('description'),
            ]
        );

        return $setting;
    }
}
