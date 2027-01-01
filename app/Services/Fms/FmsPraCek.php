<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;

/**
 * Pra-cek TEPAT SEBELUM mengirim: apakah baris buku pembayaran sumber masih layak dilaporkan ke FMS? Baris outbox ditulis
 * saat uang dicatat, tetapi pengirimannya baru beberapa menit (atau jam, saat FMS gangguan) kemudian; dalam selang itu
 * admin web dapat membatalkan (void) pembayaran itu atau mengembalikannya penuh (refund). Melaporkan pembayaran yang
 * sudah tidak ada akan membuat invoice (dan email) untuk uang yang tidak ada di web, padahal fase 1 kontrak belum punya
 * jalur membatalkannya di FMS.
 *
 * Hanya MEMBACA buku; tidak pernah menulis. Relasi dimuat dengan query eksplisit karena lazy loading dilarang di
 * lingkungan non-produksi.
 *
 * Refund PARSIAL tidak menghalangi pengiriman (invoice tetap benar untuk uang yang sempat diterima; fase 2 yang
 * menanganinya, peringatannya tampil di panel admin). Yang menghalangi hanya refund yang membuat uang bersih pesanan
 * menjadi nol atau kurang.
 */
final class FmsPraCek
{
    /**
     * Kode alasan (FmsAlasan::PEMBAYARAN_DIBATALKAN atau PEMBAYARAN_DIREFUND) bila baris TIDAK boleh dikirim, null bila
     * boleh. Buku yang hilang (mustahil karena FK RESTRICT) dianggap tidak boleh dikirim sebagai DATA_TIDAK_LENGKAP.
     */
    public function alasanTidakDikirim(FmsOutbox $baris): ?string
    {
        $buku = PembayaranPesanan::query()->find($baris->pembayaran_pesanan_id);

        if ($buku === null) {
            return FmsPayloadHasil::DATA_TIDAK_LENGKAP;
        }

        if ($buku->isVoid()) {
            return FmsAlasan::PEMBAYARAN_DIBATALKAN;
        }

        $berlaku = PembayaranPesanan::query()
            ->where('pesan_program_id', $baris->pesan_program_id)
            ->berlaku()
            ->get(['id', 'jenis', 'nominal']);

        $adaRefund = $berlaku->contains(fn (PembayaranPesanan $b) => $b->isRefund());
        $bersih = (int) $berlaku->sum(fn (PembayaranPesanan $b) => $b->nilai_bersih);

        if ($adaRefund && $bersih <= 0) {
            return FmsAlasan::PEMBAYARAN_DIREFUND;
        }

        return null;
    }
}
