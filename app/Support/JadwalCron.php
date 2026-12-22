<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pendukung jadwal cron (App\Console\Kernel) untuk server yang mematikan proc_open bagi PHP CLI (cPanel).
 *
 * $schedule->command() menjalankan tiap command lewat Symfony Process (proc_open), sehingga di server seperti itu
 * schedule:run tidak bisa menjalankan satu pun command terjadwal. Kernel memakai kelas ini untuk menjalankan command
 * di dalam proses yang sama (Artisan::call) bila proc_open tidak tersedia, dan untuk mencatat kapan tiap command
 * terakhir BERHASIL (cache) supaya tim bisa memastikan cron benar-benar jalan (php artisan app:cek-jadwal).
 *
 * Data pribadi: pesan galat dan keluaran command bisa memuat data peserta, jadi log hanya berisi nama command, kelas
 * galat, dan exit code.
 */
final class JadwalCron
{
    /** Awalan kunci cache waktu terakhir berhasil; diikuti nama jadwal (= teks command lengkap beserta argumen). */
    public const AWALAN_KUNCI_TERAKHIR = 'jadwal:terakhir:';

    /** proc_open dianggap tersedia bila fungsinya ada DAN tidak tercantum di disable_functions (tak peka huruf besar). */
    public static function procOpenTersedia(): bool
    {
        return function_exists('proc_open') && ! self::dinonaktifkan('proc_open', (string) ini_get('disable_functions'));
    }

    /** Apakah $fungsi tercantum di daftar disable_functions (dipisah koma dan/atau spasi, tak peka huruf besar). */
    public static function dinonaktifkan(string $fungsi, string $daftar): bool
    {
        $nama = preg_split('/[\s,]+/', strtolower($daftar), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return in_array(strtolower(trim($fungsi)), $nama, true);
    }

    public static function kunciTerakhir(string $nama): string
    {
        return self::AWALAN_KUNCI_TERAKHIR.$nama;
    }

    /**
     * Isi callback jadwal mode dalam-proses: jalankan command lewat Artisan::call tanpa pernah melempar galat ke
     * schedule:run (satu command bermasalah tidak boleh menghentikan command lain di putaran yang sama).
     *
     * Mengembalikan false bila gagal: CallbackEvent menganggap hasil false sebagai exit code 1 (mutex tetap dilepas).
     */
    public static function jalankanDalamProses(string $perintah): bool
    {
        try {
            $kode = (int) Artisan::call($perintah);
        } catch (Throwable $galat) {
            // Sengaja TANPA pesan galat: bisa memuat data pribadi peserta.
            Log::error('Perintah terjadwal melempar galat; putaran schedule:run dilanjutkan.', [
                'perintah' => $perintah,
                'galat' => $galat::class,
            ]);

            return false;
        }

        if ($kode !== 0) {
            self::catatKodeKeluar($perintah, $kode);

            return false;
        }

        self::catatBerhasil($perintah);

        return true;
    }

    /** Log exit code bukan 0: hanya nama command dan kodenya, tanpa keluaran command. */
    public static function catatKodeKeluar(string $perintah, int $kode): void
    {
        Log::warning('Perintah terjadwal selesai dengan exit code bukan 0.', [
            'perintah' => $perintah,
            'exit_code' => $kode,
        ]);
    }

    /** Catat waktu (ISO-8601 UTC) command ini terakhir berhasil. Gagal menulis cache tidak boleh membuat command dianggap gagal. */
    public static function catatBerhasil(string $nama): void
    {
        try {
            Cache::forever(self::kunciTerakhir($nama), Carbon::now('UTC')->toIso8601String());
        } catch (Throwable $galat) {
            Log::warning('Waktu terakhir berhasil perintah terjadwal gagal dicatat di cache.', [
                'perintah' => $nama,
                'galat' => $galat::class,
            ]);
        }
    }

    /** Waktu command ini terakhir berhasil, atau null bila belum pernah tercatat (atau cache tidak terbaca). */
    public static function terakhirBerhasil(string $nama): ?Carbon
    {
        try {
            $nilai = Cache::get(self::kunciTerakhir($nama));

            return is_string($nilai) && $nilai !== '' ? Carbon::parse($nilai) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
