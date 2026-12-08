<?php

namespace App\Support;

/**
 * Penyamaran NIK untuk halaman publik (UU PDP): QR sertifikat bisa dibuka siapa saja (HRD, LinkedIn),
 * sehingga NIK utuh tidak boleh tampil. NIK 16 digit tampil 4 digit awal dan 4 digit akhir
 * (3404********0001); NIK yang lebih pendek (data lama/salah ketik) disamarkan lebih banyak.
 */
class NikSamar
{
    public static function samarkan(?string $nik): string
    {
        $nik = trim((string) $nik);
        $panjang = mb_strlen($nik);

        if ($panjang === 0) {
            return '-';
        }

        // NIK sependek ini tidak layak menampilkan satu digit pun.
        if ($panjang <= 4) {
            return str_repeat('*', $panjang);
        }

        // Maksimal 4 digit di tiap sisi; makin pendek NIK, makin sedikit yang ditampilkan (seperempat panjangnya).
        $tampil = min(4, intdiv($panjang, 4));

        return mb_substr($nik, 0, $tampil)
            .str_repeat('*', $panjang - 2 * $tampil)
            .mb_substr($nik, -$tampil);
    }
}
