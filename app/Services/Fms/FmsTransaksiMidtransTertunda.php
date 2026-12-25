<?php

namespace App\Services\Fms;

use RuntimeException;
use Throwable;

/**
 * Midtrans tidak menjawab saat web mengambil status transaksi untuk membangun payload FMS (FmsOutboxService::
 * ambilTransaksiMidtrans): jaringan putus, batas waktu, HTTP 5xx, kunci ditolak, atau respons yang tidak terbaca. Itu BUKAN
 * jawaban "transaksi ini tidak ada" (HTTP 404 asli, yang tetap menjadi null dan membuat baris ditahan NEEDS_ADMIN dengan
 * alasan lokal yang sama seperti dulu: DATA_TIDAK_LENGKAP untuk id transaksi kosong, FRAUD_STATUS_TIDAK_DIKETAHUI untuk
 * kartu capture; tanpa order id tidak ada yang ditanyakan sama sekali dan pembangun menjawab ID_TIDAK_VALID): web tidak tahu apa-apa tentang transaksinya, jadi tidak boleh menyimpulkan apa pun yang permanen.
 *
 * Pemanggil memutuskan akibatnya:
 *  - pencocokan celah (fms:cocokkan-outbox): baris outbox TIDAK dibuat; pembayaran itu dicoba lagi pada putaran berikutnya;
 *  - "Bangun ulang & kirim" (FmsKirimUlang::kirimUlang dengan $bangunUlang, atau baris tanpa payload): aksi ditolak dan baris
 *    TIDAK diubah (FAILED_RETRYABLE tidak turun ke NEEDS_ADMIN). "Kirim ulang" biasa atas baris berpayload memakai badan beku
 *    dan tidak menghubungi Midtrans.
 *
 * Pesannya hanya memuat nama kelas galat sumbernya (tanpa pesan galat, tanpa order_id, tanpa data peserta) dan aman dicatat
 * dan ditampilkan apa adanya. Pengecualian sumber sengaja tidak disambungkan sebagai "previous": pesannya bisa memuat isi
 * respons atau teks curl mentah.
 */
final class FmsTransaksiMidtransTertunda extends RuntimeException
{
    public static function dariGalat(Throwable $sumber): self
    {
        return new self('Midtrans tidak menjawab saat mengambil status transaksi ('.$sumber::class.').');
    }
}
