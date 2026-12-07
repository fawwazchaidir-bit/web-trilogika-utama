<?php

namespace App\Models\Concerns;

use App\Support\AuditLog;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Catat perubahan model ke log aktivitas (log "data"): hanya atribut yang disebut di auditAttributes(),
 * hanya yang berubah (nilai lama + baru), dan tanpa baris kosong. Pelaku, IP, dan user agent diisi otomatis.
 *
 * Model wajib mendefinisikan auditAttributes(). Opsional: $auditEvents untuk membatasi event yang dicatat
 * (bawaan: created, updated, deleted, restored).
 */
trait AuditsChanges
{
    use LogsActivity;

    /** Daftar atribut yang dicatat; JANGAN memasukkan password, token, atau rahasia lain. */
    abstract protected function auditAttributes(): array;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('data')
            ->logOnly($this->auditAttributes())
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** Dipanggil Spatie sebelum baris log disimpan. */
    public function tapActivity(Activity $activity, string $eventName): void
    {
        AuditLog::stamp($activity);
        $activity->properties = collect(AuditLog::sanitize($this->sanitizeAuditProperties($activity->properties->toArray())));
    }

    /** Hook bagi model yang butuh masking tambahan (mis. Setting). */
    protected function sanitizeAuditProperties(array $properties): array
    {
        return $properties;
    }
}
