<?php

namespace App\Support;

use Spatie\Activitylog\ActivityLogger;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\Models\Activity;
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
 * Tahap SEBELUM log() dijaga di getActivity(). Log otomatis model memanggil useLog()/event()/performedOn()/
 * withProperties() lebih dulu, dan setiap panggilan itu memanggil getActivity(), yang membuat model Activity dan
 * menentukan pelaku (CauserResolver). Kegagalan di sana (callback pelaku yang melempar, activity_model yang tidak valid)
 * terjadi di luar log(), jadi tanpa penjaga sendiri ia merambat ke save()/update() model bisnis padahal barisnya sudah
 * tersimpan, sedangkan AuditLog::record() sudah aman karena dibungkus tahanGagal(). Hasilnya sama untuk kedua jalur:
 * baris itu dibatalkan seluruhnya (bukan ditulis tanpa pelaku, yang tampak seperti aksi sistem), kegagalan dilaporkan,
 * dan aksi bisnisnya jalan terus.
 *
 * Didaftarkan lewat AppServiceProvider (menggantikan binding ActivityLogger bawaan paket), jadi helper activity() dan
 * seluruh log otomatis model memakainya tanpa mengubah satu pun pemanggil.
 */
class ActivityLoggerAman extends ActivityLogger
{
    /** Persiapan baris gagal: log() berikutnya membuang penampungnya dan tidak menulis apa pun. */
    private bool $persiapanGagal = false;

    public function log(string $description): ?ActivityContract
    {
        try {
            if ($this->persiapanGagal) {
                // Kegagalannya sudah dilaporkan oleh getActivity(); jangan menyimpan penampung kosong sebagai baris log.
                $this->activity = null;
                $this->persiapanGagal = false;

                return null;
            }

            return parent::log($description);
        } catch (Throwable $e) {
            // Baris setengah jadi tidak boleh terbawa: pemanggil yang memakai ulang instance ini mulai dari nol.
            $this->activity = null;

            // Transaksi bisnis yang sudah dimatikan server (deadlock, koneksi putus) tidak boleh dilanjutkan.
            if (AuditLog::mematikanTransaksi($e)) {
                throw $e;
            }

            AuditLog::laporkan($e, "event {$description}");

            return null;
        }
    }

    /**
     * Menyiapkan baris log (membuat model Activity dan menentukan pelaku) tanpa pernah melempar ke pemanggil.
     *
     * Bila gagal, kegagalan dilaporkan SEKALI di sini dan yang dikembalikan adalah penampung kosong (model bawaan paket,
     * tidak menyentuh database) supaya rantai pemanggilan paket (useLog, event, performedOn, withProperties) tetap
     * berjalan; log() lalu membuangnya tanpa menulis. Penampung dipakai sampai log() dipanggil, jadi kegagalan tidak
     * dilaporkan berulang pada satu baris.
     */
    protected function getActivity(): ActivityContract
    {
        try {
            return parent::getActivity();
        } catch (Throwable $e) {
            if (AuditLog::mematikanTransaksi($e)) {
                $this->activity = null;

                throw $e;
            }

            AuditLog::laporkan($e, 'menyiapkan baris log');

            $penampung = new Activity;
            $penampung->properties = collect();

            $this->persiapanGagal = true;

            return $this->activity = $penampung;
        }
    }
}
