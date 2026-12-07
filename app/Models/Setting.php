<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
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
     * Setting yang kuncinya mengandung key/secret/token/password (kunci API, rahasia integrasi) tidak boleh
     * menyimpan NILAInya di log: yang tercatat hanya bahwa kunci itu diubah.
     */
    protected function sanitizeAuditProperties(array $properties): array
    {
        $key = (string) ($this->key ?? '');
        if (! preg_match('/(key|secret|token|password)/i', $key)) {
            return $properties;
        }

        foreach (['attributes', 'old'] as $bag) {
            if (isset($properties[$bag]) && array_key_exists('value', $properties[$bag])) {
                $properties[$bag]['value'] = \App\Support\AuditLog::HIDDEN;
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
