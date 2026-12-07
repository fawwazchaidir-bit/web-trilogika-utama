<?php

namespace App\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/**
 * Satu-satunya pintu pencatatan log aktivitas dari kode aplikasi.
 *
 * Semua controller/listener memanggil AuditLog::record(), bukan activity() langsung, supaya:
 *  - kunci sensitif (password, token, API key, ...) SELALU dibuang sebelum disimpan;
 *  - IP dan user agent selalu terisi dengan cara yang sama;
 *  - log yang dibuat otomatis oleh trait di model (AuditsChanges) ikut melewati masking yang sama.
 */
final class AuditLog
{
    /** Nama kunci yang tidak boleh masuk log (tanpa membedakan huruf besar/kecil, di seluruh kedalaman array). */
    public const SENSITIVE_KEY_PATTERN = '/(password|passwd|secret|token|api[_-]?key|server[_-]?key|client[_-]?key|credential)/i';

    /** Pengganti nilai pada kunci Setting yang sensitif. */
    public const HIDDEN = '[disembunyikan]';

    /**
     * Catat satu aksi.
     *
     * @param  string  $event  mis. 'role_diubah', 'login', 'reset_password_lms'
     * @param  Model|null  $subject  objek yang terkena aksi (opsional)
     * @param  array<string, mixed>  $properties  data tambahan; kunci sensitif dibuang otomatis
     * @param  string  $log  jenis log: 'admin' (aksi sensitif), 'auth' (otentikasi), 'data' (perubahan data)
     * @param  Authenticatable|null  $causer  pelaku; bawaannya user yang sedang login
     */
    public static function record(string $event, ?Model $subject = null, array $properties = [], string $log = 'admin', ?Authenticatable $causer = null): ?Activity
    {
        $logger = activity($log)
            ->event($event)
            ->withProperties(self::sanitize($properties))
            ->tap(fn (Activity $activity) => self::stamp($activity));

        if ($causer instanceof Model) {
            $logger->causedBy($causer);
        }

        if ($subject) {
            $logger->performedOn($subject);
        }

        return $logger->log($event);
    }

    /** Isi IP dan user agent pada baris log (dipanggil juga oleh trait model lewat tapActivity). */
    public static function stamp(Activity $activity): void
    {
        $activity->ip_address = self::ip();
        $activity->user_agent = self::userAgent();
    }

    /** Buang kunci sensitif dari $data secara rekursif. */
    public static function sanitize(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                continue;
            }

            $clean[$key] = is_array($value) ? self::sanitize($value) : $value;
        }

        return $clean;
    }

    public static function ip(): ?string
    {
        if (self::inConsole()) {
            return null;
        }

        return request()->ip();
    }

    public static function userAgent(): ?string
    {
        if (self::inConsole()) {
            return null;
        }

        $agent = request()->userAgent();

        return $agent === null ? null : mb_substr($agent, 0, 255);
    }

    /** Perintah artisan/cron bukan request pengguna: tidak punya IP. (Tes memakai request tiruan, jadi tetap diisi.) */
    private static function inConsole(): bool
    {
        return app()->runningInConsole() && ! app()->runningUnitTests();
    }
}
