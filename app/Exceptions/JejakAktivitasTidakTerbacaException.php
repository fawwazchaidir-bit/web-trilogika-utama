<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Log aktivitas tidak bisa dibaca ketika pengaman hapus permanen perlu memeriksanya (tabel hilang, belum dimigrasi,
 * database menolak). Hapus permanen tidak bisa dibatalkan dan akan membuat causer_id di log menjadi yatim, jadi
 * log yang tidak terbaca BUKAN berarti "tidak ada jejak": aksinya ditolak (fail-closed). Kegagalan aslinya sudah
 * dilaporkan lewat AuditLog::tahanGagal() sebelum exception ini dilempar. Pesannya aman ditampilkan ke admin.
 */
class JejakAktivitasTidakTerbacaException extends RuntimeException
{
    public const PESAN = 'Riwayat aktivitas akun tidak bisa diperiksa saat ini, jadi hapus permanen ditolak demi keamanan. Gunakan Suspend, atau coba lagi setelah log aktivitas pulih.';

    public function __construct(string $message = self::PESAN)
    {
        parent::__construct($message);
    }
}
