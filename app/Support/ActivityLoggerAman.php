<?php

namespace App\Support;

use Spatie\Activitylog\ActivityLogger;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Throwable;

/**
 * ActivityLogger paket spatie yang kegagalan penulisannya tidak pernah sampai ke pemanggil.
 *
 * Mengapa di sini dan bukan di AuditsChanges::tapActivity: log otomatis model (create/update/delete) ditulis oleh
 * closure di dalam paket, yang memanggil ActivityLogger::log(), dan INSERT-nya (Activity::save()) terjadi SESUDAH
 * tapActivity. Exception dari INSERT itu merambat ke save() model, sehingga aksi bisnis ikut gagal; bila terjadi di
 * dalam DB::transaction (mis. publish sertifikat), transaksinya ikut dibatalkan. Seluruh log() dibungkus di satu titik
 * ini, jadi tapActivity, hook saving, dan INSERT tercakup sekaligus.
 *
 * Kegagalan di tapActivity (mis. sanitasi properti gagal) sengaja TIDAK ditelan di dalam tapActivity: spatie akan tetap
 * save() dengan properties mentah, dan nilai rahasia tertulis ke log. Dengan penjaga di sini, kegagalan sanitasi
 * membatalkan SELURUH penulisan baris itu (gagal tertutup), sedangkan aksi bisnisnya tetap jalan.
 *
 * Didaftarkan lewat AppServiceProvider (menggantikan binding ActivityLogger bawaan paket), jadi helper activity() dan
 * seluruh log otomatis model memakainya tanpa mengubah satu pun pemanggil.
 */
class ActivityLoggerAman extends ActivityLogger
{
    public function log(string $description): ?ActivityContract
    {
        try {
            return parent::log($description);
        } catch (Throwable $e) {
            // Baris setengah jadi tidak boleh terbawa: pemanggil yang memakai ulang instance ini mulai dari nol.
            $this->activity = null;

            AuditLog::laporkan($e, "event {$description}");

            return null;
        }
    }
}
