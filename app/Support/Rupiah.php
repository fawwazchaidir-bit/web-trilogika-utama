<?php

namespace App\Support;

/**
 * Format rupiah untuk pesan yang tampil ke pengguna: "Rp 1.500.000" (titik pemisah ribuan, tanpa desimal).
 * Satu-satunya tempat format ini didefinisikan untuk modul pembayaran, supaya pesan error service, tampilan,
 * dan ekspor tidak berbeda penulisan.
 */
final class Rupiah
{
    public static function format(int|float|string|null $nilai): string
    {
        return 'Rp '.number_format((float) $nilai, 0, ',', '.');
    }
}
