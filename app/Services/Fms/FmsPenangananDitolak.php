<?php

namespace App\Services\Fms;

use RuntimeException;

/**
 * Tindakan admin pada sinkron FMS (kirim ulang, kirim ulang email, tandai ditangani manual, perbaiki email peserta) tidak
 * dapat dijalankan: tanpa wewenang (403), baris atau pesanan tidak ditemukan (404), atau keadaan baris tidak mengizinkan
 * (422, bawaan). Pesannya berbahasa Indonesia, tanpa data pribadi, dan aman ditampilkan ke admin apa adanya. $kolom adalah
 * nama isian form tempat pesan ditampilkan (bawaan "fms": kotak pesan umum di panel).
 */
final class FmsPenangananDitolak extends RuntimeException
{
    public function __construct(string $pesan, public readonly string $kolom = 'fms', public readonly int $httpStatus = 422)
    {
        parent::__construct($pesan);
    }

    public static function tanpaWewenang(string $tindakan): self
    {
        return new self($tindakan.' tidak diizinkan untuk peran Anda.', 'fms', 403);
    }
}
