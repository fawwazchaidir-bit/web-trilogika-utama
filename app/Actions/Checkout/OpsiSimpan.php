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
     * @param  Closure|null  $sesudahKunciKode  dipanggil dengan (ProgramSchedule) SESUDAH kode promo/referral divalidasi dan baris
     *                                          kodenya terkunci, SEBELUM harga disesuaikan dan pesanan disimpan. Tempat mengunci
     *                                          baris jadwal dan mengulang pemeriksaan yang harus atomik dengan penyimpanan
     *                                          (cek duplikat): urutan kunci selalu kode lalu jadwal, jadi tidak ada deadlock
     *                                          antara dua pemanggil yang memakai kode yang sama.
     * @param  Closure|null  $sesudahKode  dipanggil dengan (PriceQuote SETELAH promo/referral diterapkan, model kode yang
     *                                     dipakai atau null); mengembalikan quote akhir (mis. harga khusus, beserta cashback
     *                                     referral yang dihitung ulang dari harga akhir). Quote akhir inilah yang menentukan
     *                                     harga, total tagihan, dan apakah pesanan gratis.
     * @param  Closure|null  $isiTambahan  dipanggil dengan (PesanProgram, PriceQuote akhir) SEBELUM pesanan pertama kali
     *                                     disimpan dan SEBELUM aturan pesanan gratis, sehingga total Rp0 tetap menang atas
     *                                     isian tambahan (payment_type free).
     * @param  Closure|null  $sesudahSimpan  dipanggil dengan (PesanProgram tersimpan, PriceQuote akhir) di transaksi yang sama
     */
    public function __construct(
        public readonly ?Closure $sesudahKunciKode = null,
        public readonly ?Closure $sesudahKode = null,
        public readonly ?Closure $isiTambahan = null,
        public readonly ?Closure $sesudahSimpan = null,
    ) {}
}
