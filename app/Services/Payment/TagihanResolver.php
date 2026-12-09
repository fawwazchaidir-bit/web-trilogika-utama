<?php

namespace App\Services\Payment;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use Illuminate\Support\Carbon;

/**
 * SATU-SATUNYA tempat menentukan total_tagihan (dan baris pembayaran awal) untuk pesanan LAMA yang belum punya
 * total_tagihan. Dipakai dua pihak dengan hasil yang identik:
 *  - command pembayaran:backfill (dry-run dan sungguhan);
 *  - PembayaranService, saat pesanan lama yang belum di-backfill disentuh webhook/sinkron/tombol admin di antara
 *    migrate dan backfill (lihat PembayaranService::siapkan).
 *
 * Aturan (spesifikasi bagian 3), dengan `harga` = nominal transaksi pertama dan `penuhRef` = programs.harga -
 * discount_amount:
 *
 *  | Kondisi                                          | total_tagihan | Baris dibuat                                  |
 *  |--------------------------------------------------|---------------|-----------------------------------------------|
 *  | payment_type = free                              | 0             | tidak ada                                     |
 *  | process_* / canceled / status lain               | FULL: harga   | tidak ada                                     |
 *  |                                                  | DP: programs.harga |                                          |
 *  | paid_full/full dan harga >= penuhRef             | harga         | 1 `penuh`                                     |
 *  | paid_dp/dp                                       | programs.harga| 1 `dp` (nominal = harga)                      |
 *  | paid_full/full dan harga < penuhRef (dulu DP)    | penuhRef      | `dp` (harga) + `pelunasan` (selisih, tanggal  |
 *  |                                                  |               | updated_at, perlu_rekonsiliasi)               |
 *  | program hilang / programs.harga kosong (lunas)   | harga         | seperti di atas + perlu_rekonsiliasi          |
 *  | lunas tetapi harga kosong/0 (bukan free)         | 0             | tidak ada (kategori lunas_tanpa_nominal)      |
 *
 * dibayar_at baris pertama = paid_at ?? updated_at. Status dan paid_at pesanan TIDAK diubah oleh perencanaan ini.
 *
 * Celah spesifikasi yang diputuskan di sini:
 *  - DP vs FULL untuk pesanan `canceled` (jenisnya tidak tersimpan): disimpulkan dari harga < penuhRef (harga di
 *    bawah harga penuh berarti DP), selain itu FULL. Pesanan process_* memakai statusnya.
 *  - Pesanan lunas dengan harga kosong/0 yang bukan 'free' (mis. promo 100% sebelum payment_type dikenal): tidak ada uang
 *    yang bisa dicatat, jadi total_tagihan 0 tanpa baris, dan dilaporkan di kategori tersendiri.
 */
class TagihanResolver
{
    public const KATEGORI_GRATIS = 'gratis';

    public const KATEGORI_BELUM_LUNAS = 'belum_lunas_atau_batal';

    public const KATEGORI_LUNAS_PENUH = 'lunas_penuh';

    public const KATEGORI_DP = 'dp';

    public const KATEGORI_DP_LALU_FULL = 'dp_lalu_full';

    public const KATEGORI_PROGRAM_HILANG = 'program_hilang';

    public const KATEGORI_TANPA_NOMINAL = 'lunas_tanpa_nominal';

    /** Urutan dan label kategori untuk laporan backfill (kategori tanpa pesanan tetap dicetak dengan 0). */
    public const LABEL_KATEGORI = [
        self::KATEGORI_GRATIS => 'Gratis (payment_type free)',
        self::KATEGORI_BELUM_LUNAS => 'Belum lunas / batal (process_*, canceled)',
        self::KATEGORI_LUNAS_PENUH => 'Lunas penuh',
        self::KATEGORI_DP => 'DP (paid_dp)',
        self::KATEGORI_DP_LALU_FULL => 'Lunas penuh, dulunya DP (2 baris)',
        self::KATEGORI_PROGRAM_HILANG => 'Lunas, program hilang / harga program kosong',
        self::KATEGORI_TANPA_NOMINAL => 'Lunas tanpa nominal (harga kosong/0, bukan free)',
    ];

    private const STATUS_LUNAS_PENUH = [MidtransPaymentService::STATUS_PAID_FULL, 'full'];

    private const STATUS_LUNAS_DP = [MidtransPaymentService::STATUS_PAID_DP, 'dp'];

    /**
     * @param  int|null  $hargaProgram  programs.harga (termasuk program soft-deleted); null bila baris program hilang atau harganya kosong
     */
    public function rencana(PesanProgram $pesanan, ?int $hargaProgram): RencanaTagihan
    {
        $harga = $this->rupiah($pesanan->harga);
        $diskon = $this->rupiah($pesanan->discount_amount);
        $status = (string) $pesanan->status;

        if ($pesanan->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            return new RencanaTagihan(0, self::KATEGORI_GRATIS, PembayaranPesanan::JENIS_PENUH);
        }

        $programAda = $hargaProgram !== null && $hargaProgram > 0;
        $penuhRef = $programAda ? max(0, $hargaProgram - $diskon) : null;

        $lunasPenuh = in_array($status, self::STATUS_LUNAS_PENUH, true);
        $lunasDp = in_array($status, self::STATUS_LUNAS_DP, true);

        if (! $lunasPenuh && ! $lunasDp) {
            return $this->belumLunas($pesanan, $status, $harga, $hargaProgram, $penuhRef);
        }

        if ($harga <= 0) {
            return new RencanaTagihan(0, self::KATEGORI_TANPA_NOMINAL, PembayaranPesanan::JENIS_PENUH);
        }

        $dibayarAt = $this->tanggalBayarAwal($pesanan);

        if (! $programAda) {
            // Tidak ada pembanding harga program: tagihan dianggap sama dengan nominal yang tercatat, dan tanggal/nominalnya
            // dimintakan konfirmasi (rekonsiliasi) karena tidak bisa diverifikasi terhadap harga program.
            $jenis = $lunasDp ? PembayaranPesanan::JENIS_DP : PembayaranPesanan::JENIS_PENUH;

            return new RencanaTagihan($harga, self::KATEGORI_PROGRAM_HILANG, $jenis, [
                $this->baris($jenis, $harga, $dibayarAt, true, 'Backfill: program hilang atau harganya kosong; nominal dan tanggal belum bisa diverifikasi.'),
            ]);
        }

        if ($lunasDp) {
            return new RencanaTagihan($hargaProgram, self::KATEGORI_DP, PembayaranPesanan::JENIS_DP, [
                $this->baris(PembayaranPesanan::JENIS_DP, $harga, $dibayarAt, false, 'Backfill: DP dari data lama.'),
            ]);
        }

        if ($harga >= $penuhRef) {
            return new RencanaTagihan($harga, self::KATEGORI_LUNAS_PENUH, PembayaranPesanan::JENIS_PENUH, [
                $this->baris(PembayaranPesanan::JENIS_PENUH, $harga, $dibayarAt, false, 'Backfill: pembayaran penuh dari data lama.'),
            ]);
        }

        // Lunas penuh, tetapi harga (yang semula nominal DP) di bawah harga penuh: dulu DP lalu admin mengubah ke Full.
        // Tanggal pelunasan tidak pernah dicatat; updated_at hanya perkiraan, jadi baris pelunasan wajib direkonsiliasi.
        $pelunasanAt = $pesanan->updated_at ? Carbon::parse($pesanan->updated_at) : $dibayarAt;
        if ($pelunasanAt->lt($dibayarAt)) {
            $pelunasanAt = $dibayarAt->copy();
        }

        return new RencanaTagihan($penuhRef, self::KATEGORI_DP_LALU_FULL, PembayaranPesanan::JENIS_DP, [
            $this->baris(PembayaranPesanan::JENIS_DP, $harga, $dibayarAt, false, 'Backfill: DP dari data lama.'),
            $this->baris(PembayaranPesanan::JENIS_PELUNASAN, $penuhRef - $harga, $pelunasanAt, true, 'Backfill: pelunasan yang dulu hanya diubah lewat status; tanggal diperkirakan dari updated_at.'),
        ]);
    }

    /**
     * total_tagihan untuk pesanan ini menurut aturan di atas, tanpa menulis apa pun (dipakai untuk menampilkan sisa
     * tagihan pesanan yang belum di-backfill). Mencari harga program sendiri (program soft-deleted ikut dicari).
     */
    public function totalTagihanUntuk(PesanProgram $pesanan): int
    {
        return $this->rencana($pesanan, $this->hargaProgram($pesanan->id_program))->totalTagihan;
    }

    /** programs.harga sebagai rupiah bulat, atau null bila program tidak ada (hilang permanen) atau harganya kosong. */
    public function hargaProgram(int|string|null $idProgram): ?int
    {
        if ($idProgram === null) {
            return null;
        }

        $harga = Program::withTrashed()->whereKey($idProgram)->value('harga');

        return $harga === null ? null : $this->rupiah($harga);
    }

    /** Dalam rupiah bulat dari kolom decimal/string/float mana pun. */
    public function rupiah(mixed $nilai): int
    {
        return (int) round((float) $nilai);
    }

    /** DP atau FULL untuk pesanan yang tidak punya baris pembayaran (dipakai bila total_dibayar kembali ke 0). */
    public function jenisAwal(PesanProgram $pesanan, int $totalTagihan): string
    {
        $status = (string) $pesanan->status;

        if ($status === MidtransPaymentService::STATUS_PROCESS_DP) {
            return PembayaranPesanan::JENIS_DP;
        }

        if ($status === MidtransPaymentService::STATUS_PROCESS_FULL) {
            return PembayaranPesanan::JENIS_PENUH;
        }

        return $this->rupiah($pesanan->harga) < $totalTagihan ? PembayaranPesanan::JENIS_DP : PembayaranPesanan::JENIS_PENUH;
    }

    private function belumLunas(PesanProgram $pesanan, string $status, int $harga, ?int $hargaProgram, ?int $penuhRef): RencanaTagihan
    {
        $programAda = $penuhRef !== null;

        $dp = match (true) {
            $status === MidtransPaymentService::STATUS_PROCESS_DP => true,
            $status === MidtransPaymentService::STATUS_PROCESS_FULL => false,
            // canceled dan status lain: jenisnya tidak tersimpan, simpulkan dari nominal di bawah harga penuh
            default => $programAda && $harga > 0 && $harga < $penuhRef,
        };

        $total = $dp && $programAda ? $hargaProgram : $harga;

        return new RencanaTagihan($total, self::KATEGORI_BELUM_LUNAS, $dp ? PembayaranPesanan::JENIS_DP : PembayaranPesanan::JENIS_PENUH);
    }

    /** paid_at (arti lama: mulai bayar), atau updated_at bila kosong. */
    private function tanggalBayarAwal(PesanProgram $pesanan): Carbon
    {
        $nilai = $pesanan->paid_at ?? $pesanan->updated_at ?? now();

        return Carbon::parse($nilai);
    }

    /** @return array{jenis: string, nominal: int, dibayar_at: Carbon, perlu_rekonsiliasi: bool, catatan: string} */
    private function baris(string $jenis, int $nominal, Carbon $dibayarAt, bool $perluRekonsiliasi, string $catatan): array
    {
        return [
            'jenis' => $jenis,
            'nominal' => $nominal,
            'dibayar_at' => $dibayarAt,
            'perlu_rekonsiliasi' => $perluRekonsiliasi,
            'catatan' => $catatan,
        ];
    }
}
