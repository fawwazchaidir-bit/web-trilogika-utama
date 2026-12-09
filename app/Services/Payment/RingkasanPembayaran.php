<?php

namespace App\Services\Payment;

use App\Models\PembayaranPesanan;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Ringkasan hasil hitung dari sekumpulan pembayaran YANG BERLAKU: murni (tanpa database), dipakai bersama oleh
 * PembayaranService::hitungUlang (pesanan hidup), backfill/dry-run (rencana sebelum ditulis), dan daftar status
 * tidak cocok. Satu logika supaya angka ketiganya tidak pernah berbeda.
 *
 * Aturan (spesifikasi 4.2):
 *  - totalDibayar : dp + pelunasan + penuh - refund;
 *  - statusTurunan: totalDibayar >= tagihan (dan tagihan > 0) => paid_full; 0 < totalDibayar < tagihan => paid_dp;
 *                   totalDibayar = 0 => null (pemanggil yang memutuskan);
 *  - paidAt       : dibayar_at pembayaran (bukan refund) PERTAMA yang berlaku, yaitu arti lama "mulai bayar";
 *  - lunasAt      : dibayar_at pembayaran yang membuat pesanan lunas. Dihitung berurutan menurut tanggal bayar;
 *                   bila lunas lalu turun di bawah tagihan (refund) dan lunas lagi, yang dipakai adalah saat
 *                   lunas yang TERAKHIR. Null bila total akhir belum mencapai tagihan.
 */
final class RingkasanPembayaran
{
    public function __construct(
        public readonly int $totalDibayar,
        public readonly int $totalTagihan,
        public readonly ?Carbon $paidAt,
        public readonly ?Carbon $lunasAt,
    ) {}

    /**
     * @param  iterable<PembayaranPesanan|array{jenis: string, nominal: int|string, dibayar_at: CarbonInterface|string}>  $baris  hanya yang berlaku
     */
    public static function hitung(iterable $baris, int $totalTagihan): self
    {
        $daftar = [];
        $urut = 0;

        foreach ($baris as $b) {
            $jenis = (string) data_get($b, 'jenis');
            $nominal = (int) data_get($b, 'nominal');
            $tanggal = data_get($b, 'dibayar_at');
            $daftar[] = [
                'jenis' => $jenis,
                'nilai' => $jenis === PembayaranPesanan::JENIS_REFUND ? -$nominal : $nominal,
                'tanggal' => Carbon::parse($tanggal),
                'urut' => (int) (data_get($b, 'id') ?? ++$urut),
            ];
        }

        usort($daftar, fn (array $a, array $b) => [$a['tanggal']->getTimestamp(), $a['urut']] <=> [$b['tanggal']->getTimestamp(), $b['urut']]);

        $total = 0;
        $paidAt = null;
        $lunasSejak = null;

        foreach ($daftar as $item) {
            $total += $item['nilai'];

            if ($paidAt === null && $item['jenis'] !== PembayaranPesanan::JENIS_REFUND) {
                $paidAt = $item['tanggal'];
            }

            if ($totalTagihan > 0 && $total >= $totalTagihan) {
                $lunasSejak ??= $item['tanggal'];
            } else {
                $lunasSejak = null;
            }
        }

        return new self($total, $totalTagihan, $paidAt, $totalTagihan > 0 && $total >= $totalTagihan ? $lunasSejak : null);
    }

    public function lunas(): bool
    {
        return $this->totalTagihan > 0 && $this->totalDibayar >= $this->totalTagihan;
    }

    /** paid_full / paid_dp, atau null bila belum ada uang yang diterima (atau tagihan 0). */
    public function statusTurunan(): ?string
    {
        if ($this->totalDibayar <= 0 || $this->totalTagihan <= 0) {
            return null;
        }

        return $this->lunas() ? MidtransPaymentService::STATUS_PAID_FULL : MidtransPaymentService::STATUS_PAID_DP;
    }
}
