<?php

namespace App\Actions\Checkout;

use Closure;

/**
 * Titik sambung opsional CreateRegistration::simpanDalamTransaksi untuk pemanggil selain form publik (pendaftar manual).
 * Semuanya berjalan DI DALAM transaksi yang sama dengan pengecekan kode dan penyimpanan pesanan, jadi kegagalan di salah
 * satunya membatalkan seluruh pesanan. Alur publik tidak memakai satu pun (semua null).
 */
final class OpsiSimpan
{
    /**
     * @param  Closure|null  $sesudahKode  dipanggil dengan quote SETELAH promo/referral diterapkan; mengembalikan quote
     *                                     akhir (mis. harga khusus). Quote akhir inilah yang menentukan harga, total tagihan,
     *                                     dan apakah pesanan gratis.
     * @param  Closure|null  $isiTambahan  dipanggil dengan (PesanProgram, PriceQuote akhir) SEBELUM pesanan pertama kali
     *                                     disimpan dan SEBELUM aturan pesanan gratis, sehingga total Rp0 tetap menang atas
     *                                     isian tambahan (payment_type free).
     * @param  Closure|null  $sesudahSimpan  dipanggil dengan (PesanProgram tersimpan, PriceQuote akhir) di transaksi yang sama
     */
    public function __construct(
        public readonly ?Closure $sesudahKode = null,
        public readonly ?Closure $isiTambahan = null,
        public readonly ?Closure $sesudahSimpan = null,
    ) {}
}
