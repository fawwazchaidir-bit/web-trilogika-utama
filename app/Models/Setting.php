<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use App\Support\AuditLog;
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
        $keys = array_filter(
            [$this->key, $this->getOriginal('key'), $properties['attributes']['key'] ?? null, $properties['old']['key'] ?? null],
            'is_string'
        );

        // Tanpa kunci yang bisa dinilai, bawaannya aman: nilai disembunyikan.
        if ($keys !== [] && collect($keys)->every(fn ($key) => AuditLog::isLoggableSettingKey($key))) {
            return $properties;
        }

        foreach (['attributes', 'old'] as $bag) {
            if (isset($properties[$bag]) && array_key_exists('value', $properties[$bag])) {
                $properties[$bag]['value'] = AuditLog::HIDDEN;
            }
        }

        return $properties;
    }

    protected $fillable = [
        'key',
        'value',
        'type',
        'description',
    ];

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
