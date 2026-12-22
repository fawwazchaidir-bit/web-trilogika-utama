<?php

namespace App\Services\Fms;

use App\Support\AuditLog;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\LostConnectionException;
use PDOException;
use Throwable;

/**
 * Pembeda galat INFRASTRUKTUR dari galat PROGRAM pada pemrosesan satu baris (dipakai pengirim dan pemeriksa FMS; keputusan
 * pemilik R-8, F-2). adalah() MURNI: tidak menyentuh database, jam, jaringan, atau log, dan tidak
 * pernah melempar. menghentikanPutaran() menambahkan satu pemeriksaan tingkat transaksi (tanpa query), lihat di bawah.
 *
 *  - Infrastruktur = kegagalan yang berlaku untuk SEMUA baris, bukan salah baris yang sedang dikerjakan: koneksi database
 *    putus atau ditolak, server database mati atau kehabisan koneksi, deadlock dan lock wait timeout, "database is locked"
 *    (SQLite). Putaran dihentikan (break) dan baris TIDAK dihitung sebagai galat program: baris tak bersalah tidak boleh
 *    dieskalasi hanya karena database sedang bermasalah.
 *  - Galat program = selain itu (bug pada pembangun/penangan respons, riwayat gagal ditulis karena data baris itu, TypeError,
 *    dan sebagainya). Dihitung per baris; putaran lanjut ke baris berikutnya.
 *
 * Yang diperiksa HANYA pengecualian database (PDOException, QueryException, LostConnectionException, DeadlockException)
 * di sepanjang rantai getPrevious(), lewat SQLSTATE dan kode driver. Pesan diperiksa (memakai daftar pesan milik Laravel
 * sendiri, sama dengan yang dipakai Laravel untuk menyambung ulang) hanya pada pengecualian driver ASLI: pesan QueryException
 * memuat SQL berikut nilai bind (nama dan email peserta), jadi teks peserta yang kebetulan berbunyi "Lost connection" tidak
 * boleh membuat galat program tampak seperti gangguan infrastruktur. Pesan tidak pernah dikembalikan atau dicatat.
 *
 * Sengaja menolak menebak: galat yang tidak dikenali sebagai database yang mati dianggap galat program, karena salah
 * menganggap galat program sebagai infrastruktur membuat baris racun dicoba tanpa batas (cacat yang diperbaiki K-W5),
 * sedangkan salah sebaliknya hanya menghabiskan jatah tiga percobaan yang tetap berakhir di "perlu tindakan".
 */
final class FmsGalatInfrastruktur
{
    /**
     * Kode galat driver MySQL/MariaDB yang berarti server tidak dapat dipakai atau transaksi dibatalkan server: 1040 terlalu
     * banyak koneksi, 1053 server sedang dimatikan, 1205 lock wait timeout, 1213 deadlock, 2002/2003 tidak dapat tersambung,
     * 2006 server menutup koneksi, 2013 koneksi hilang saat query, 2055 koneksi hilang.
     */
    private const KODE_DRIVER = [1040, 1053, 1205, 1213, 2002, 2003, 2006, 2013, 2055];

    /**
     * Haruskah putaran dihentikan dan baris dilepas tanpa dihitung? Ya bila galatnya infrastruktur (adalah), atau bila server
     * database membatalkan/memutus transaksi yang sedang terbuka (AuditLog::mematikanTransaksi, pembeda yang sama dengan hook
     * pembayaran dan Log Aktivitas): melanjutkan ke baris berikutnya di atas transaksi yang sudah mati tidak aman.
     *
     * Pemeriksaan kedua hanya berlaku pada tingkat transaksi >= 1; pengirim berjalan di luar transaksi, jadi pada
     * produksi hasilnya selalu sama dengan adalah() dan galat nyata (deadlock, koneksi putus) sudah ditutup oleh adalah()
     * (lebih lengkap: kelas SQLSTATE 08, kode driver, lock timeout, DeadlockException/LostConnectionException milik
     * Laravel). Tidak pernah melempar.
     */
    public static function menghentikanPutaran(Throwable $e): bool
    {
        if (self::adalah($e)) {
            return true;
        }

        try {
            return AuditLog::mematikanTransaksi($e);
        } catch (Throwable) {
            return false;
        }
    }

    public static function adalah(Throwable $e): bool
    {
        try {
            for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                if ($x instanceof LostConnectionException || $x instanceof DeadlockException) {
                    return true;
                }

                if (! $x instanceof PDOException) {
                    continue;
                }

                if (self::olehKode($x) || ($x::class === PDOException::class && self::olehPesan($x))) {
                    return true;
                }
            }
        } catch (Throwable) {
            // Penentuan ini tidak boleh ikut melempar: tanpa kepastian, perlakukan sebagai galat program.
        }

        return false;
    }

    /** SQLSTATE 40001 (deadlock/serialization), kelas 08 (koneksi), atau salah satu kode driver di KODE_DRIVER. */
    private static function olehKode(PDOException $e): bool
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : [];
        $sqlstate = (string) ($info[0] ?? $e->getCode());

        return $sqlstate === '40001'
            || str_starts_with($sqlstate, '08')
            || in_array((int) ($info[1] ?? 0), self::KODE_DRIVER, true);
    }

    /** Daftar pesan koneksi putus dan deadlock milik Laravel sendiri, bukan salinan. */
    private static function olehPesan(PDOException $e): bool
    {
        static $deteksi = null;

        $deteksi ??= new class
        {
            use DetectsConcurrencyErrors;
            use DetectsLostConnections;

            public function cocok(Throwable $e): bool
            {
                return $this->causedByLostConnection($e) || $this->causedByConcurrencyError($e);
            }
        };

        return $deteksi->cocok($e);
    }
}
