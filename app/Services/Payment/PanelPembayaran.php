<?php

namespace App\Services\Payment;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Support\Rupiah;
use Illuminate\Support\Collection;

/**
 * Model baca untuk tampilan pembayaran satu pesanan: panel di halaman detail, form tombol status di halaman edit, dan
 * halaman bayar peserta. HANYA MEMBACA (tidak pernah menulis); semua penulisan tetap lewat PembayaranService.
 *
 * Dua keadaan data:
 *  - pesanan SUDAH dimigrasi (total_tagihan terisi): angka diambil dari kolom total_tagihan/total_dibayar (cache yang dijaga
 *    service) dan riwayat dari tabel pembayaran_pesanan;
 *  - pesanan LAMA yang belum di-backfill (total_tagihan NULL, jendela antara migrate dan backfill): angka dihitung dari
 *    rencana TagihanResolver yang sama persis dengan backfill, TANPA menulis. Total_dibayar = 0 pada pesanan seperti itu
 *    BUKAN berarti belum bayar (pesanan lunas lama), jadi tidak boleh dibaca dari kolomnya. Riwayatnya kosong dan
 *    $belumDimigrasi true, supaya tampilan memberi tahu admin.
 *
 * Keputusan "jenis apa yang dicatat" untuk tombol Paid Full ada di sini (jenisPaidFull) supaya form dan controller memakai
 * aturan yang sama; service tetap yang memutuskan boleh atau tidaknya di dalam kunci transaksi.
 */
final class PanelPembayaran
{
    /**
     * @param  Collection<int, PembayaranPesanan>  $riwayat  seluruh baris termasuk yang di-void, urut tanggal bayar
     */
    private function __construct(
        public readonly PesanProgram $pesanan,
        public readonly int $totalTagihan,
        public readonly int $totalDibayar,
        public readonly bool $belumDimigrasi,
        public readonly bool $adaPembayaran,
        public readonly int $jumlahPembayaranMasuk,
        public readonly Collection $riwayat,
        public readonly ?int $hargaDpProgram,
    ) {}

    public static function untuk(PesanProgram $pesanan): self
    {
        $resolver = app(TagihanResolver::class);

        // Satu query untuk harga penuh (bahan rencana pesanan lama) dan harga DP program; program soft-deleted ikut dicari.
        $program = $pesanan->id_program === null
            ? null
            : Program::withTrashed()->whereKey($pesanan->id_program)->first(['id', 'harga', 'harga_dp']);
        $hargaProgram = $program?->harga === null ? null : $resolver->rupiah($program->harga);
        $hargaDp = $program?->harga_dp === null ? null : $resolver->rupiah($program->harga_dp);

        if ($pesanan->total_tagihan === null) {
            $rencana = $resolver->rencana($pesanan, $hargaProgram);
            $ringkas = RingkasanPembayaran::hitung($rencana->baris, $rencana->totalTagihan);
            $masuk = count(array_filter($rencana->baris, fn (array $b) => $b['jenis'] !== PembayaranPesanan::JENIS_REFUND));

            return new self($pesanan, $rencana->totalTagihan, max(0, $ringkas->totalDibayar), true, $masuk > 0, $masuk, collect(), $hargaDp);
        }

        $riwayat = $pesanan->pembayaran()
            ->with(['pencatat:id,name', 'pembatal:id,name'])
            ->orderBy('dibayar_at')
            ->orderBy('id')
            ->get();

        $masuk = $riwayat->filter(fn (PembayaranPesanan $b) => ! $b->isVoid() && ! $b->isRefund())->count();

        return new self(
            $pesanan,
            (int) $pesanan->total_tagihan,
            (int) $pesanan->total_dibayar,
            false,
            $masuk > 0,
            $masuk,
            $riwayat,
            $hargaDp,
        );
    }

    /**
     * Angka ringkas satu baris untuk DAFTAR pesanan (kolom "Dibayar / Tagihan"), tanpa query tambahan per baris: pesanan
     * yang sudah dimigrasi memakai kolom total_tagihan/total_dibayar; pesanan lama (total_tagihan NULL) dihitung dari
     * rencana TagihanResolver memakai harga program dari relasi `program` yang HARUS sudah di-eager-load pemanggil (bila
     * tidak, ia di-lazy-load: benar tetapi satu query per baris).
     *
     * @return array{tagihan: int, dibayar: int, sisa: int, perkiraan: bool} perkiraan = true untuk pesanan yang belum dimigrasi
     */
    public static function angkaDaftar(PesanProgram $pesanan): array
    {
        if ($pesanan->total_tagihan !== null) {
            $tagihan = (int) $pesanan->total_tagihan;
            $dibayar = (int) $pesanan->total_dibayar;

            return ['tagihan' => $tagihan, 'dibayar' => $dibayar, 'sisa' => max(0, $tagihan - $dibayar), 'perkiraan' => false];
        }

        $resolver = app(TagihanResolver::class);
        $harga = $pesanan->program?->harga;
        $rencana = $resolver->rencana($pesanan, $harga === null ? null : $resolver->rupiah($harga));
        $dibayar = max(0, RingkasanPembayaran::hitung($rencana->baris, $rencana->totalTagihan)->totalDibayar);

        return [
            'tagihan' => $rencana->totalTagihan,
            'dibayar' => $dibayar,
            'sisa' => max(0, $rencana->totalTagihan - $dibayar),
            'perkiraan' => true,
        ];
    }

    public function sisa(): int
    {
        return max(0, $this->totalTagihan - $this->totalDibayar);
    }

    public function gratis(): bool
    {
        return $this->pesanan->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE;
    }

    public function batal(): bool
    {
        return $this->pesanan->status === MidtransPaymentService::STATUS_CANCELED;
    }

    /** Pesanan menerima pembayaran baru? Tidak untuk gratis (Rp0), dibatalkan, atau sudah lunas penuh. */
    public function bisaMencatat(): bool
    {
        return ! $this->gratis() && ! $this->batal() && $this->sisa() > 0;
    }

    /** Tombol Paid DP hanya untuk pesanan yang belum menerima pembayaran apa pun (aturan service: DP hanya yang pertama). */
    public function bisaPaidDp(): bool
    {
        return $this->bisaMencatat() && ! $this->adaPembayaran;
    }

    /** Pesanan yang sudah menerima uang boleh direfund (hanya super-admin; boleh juga pada pesanan dibatalkan). */
    public function bisaRefund(): bool
    {
        return ! $this->gratis() && $this->totalDibayar > 0;
    }

    /** Pesanan yang sudah menerima pembayaran dan masih punya sisa boleh ditutup sebagai potongan (super-admin). */
    public function bisaAnggapLunas(): bool
    {
        return $this->bisaMencatat() && $this->totalDibayar > 0;
    }

    /**
     * Apakah modal formulir `$form` (catat | anggap_lunas | refund) dirender di halaman detail untuk pengguna ini? Satu
     * definisi untuk tombol, modal, dan keputusan di mana pesan penolakan tampil (di dalam modal yang dibuka ulang, atau
     * di blok halaman bila modalnya tidak ada).
     */
    public function adaModal(string $form, bool $superAdmin): bool
    {
        return match ($form) {
            'catat' => $this->bisaMencatat(),
            'anggap_lunas' => $superAdmin && $this->bisaAnggapLunas(),
            'refund' => $superAdmin && $this->bisaRefund(),
            default => false,
        };
    }

    /** Paid Full pada pesanan yang belum menerima pembayaran = penuh; yang sudah menerima (DP) = pelunasan. */
    public function jenisPaidFull(): string
    {
        return $this->adaPembayaran ? PembayaranPesanan::JENIS_PELUNASAN : PembayaranPesanan::JENIS_PENUH;
    }

    /**
     * Nominal bawaan form Paid DP: nominal DP pesanan bila pesanan ini memang DP (harga = nominal transaksi pertama,
     * lebih kecil dari tagihan), selain itu harga DP program. Null bila tidak ada angka yang masuk akal (admin mengisi
     * sendiri). Tidak pernah melebihi sisa tagihan.
     */
    public function nominalBawaanDp(): ?int
    {
        $sisa = $this->sisa();
        $hargaPesanan = (int) round((float) $this->pesanan->harga);

        $kandidat = $hargaPesanan > 0 && $hargaPesanan < $this->totalTagihan ? $hargaPesanan : $this->hargaDpProgram;

        return $kandidat !== null && $kandidat > 0 && $kandidat <= $sisa ? $kandidat : null;
    }

    /**
     * Pesanan bertipe DP yang belum menerima pembayaran: statusnya process_dp, atau harga transaksi pertamanya (nominal DP)
     * di bawah tagihan. Pesanan penuh memakai harga = tagihan. Dasar jenis dan nominal bawaan dialog "Catat Pembayaran".
     */
    public function bertipeDp(): bool
    {
        if ($this->adaPembayaran) {
            return false;
        }

        $hargaPesanan = (int) round((float) $this->pesanan->harga);

        return $this->pesanan->status === MidtransPaymentService::STATUS_PROCESS_DP
            || ($hargaPesanan > 0 && $hargaPesanan < $this->totalTagihan);
    }

    /**
     * Jenis yang terpilih saat dialog "Catat Pembayaran" dibuka: pelunasan bila sudah ada pembayaran, DP untuk pesanan
     * bertipe DP, selain itu pembayaran penuh. Tanpa ini DP yang langsung disimpan tercatat sebagai "Pembayaran Penuh".
     */
    public function jenisBawaanCatat(): string
    {
        return match (true) {
            $this->adaPembayaran => PembayaranPesanan::JENIS_PELUNASAN,
            $this->bertipeDp() => PembayaranPesanan::JENIS_DP,
            default => PembayaranPesanan::JENIS_PENUH,
        };
    }

    /**
     * Nominal bawaan dialog "Catat Pembayaran" untuk jenis bawaannya: nominal DP untuk pesanan DP (kosong bila tidak ada angka
     * yang masuk akal; tidak pernah diisi tagihan penuh, supaya DP tidak tercatat sebesar seluruh tagihan), selain itu sisa.
     */
    public function nominalBawaanCatat(): ?int
    {
        return $this->jenisBawaanCatat() === PembayaranPesanan::JENIS_DP ? $this->nominalBawaanDp() : $this->nominalBawaanPaidFull();
    }

    /** Nominal bawaan form Paid Full: sisa tagihan (untuk pesanan tanpa pembayaran, sisa = total tagihan). */
    public function nominalBawaanPaidFull(): int
    {
        return $this->sisa();
    }

    /**
     * Peringatan saat pesanan yang sudah menerima uang dibatalkan: pembayaran TIDAK dihapus dan uang hanya kembali lewat
     * refund yang dicatat super-admin. Null bila belum ada uang masuk.
     */
    public function peringatanBatal(): ?string
    {
        return self::teksPeringatanBatal($this->totalDibayar);
    }

    /** Teks peringatan yang sama untuk pemanggil yang hanya punya angka total dibayar (pesan sesudah pembatalan). */
    public static function teksPeringatanBatal(int $totalDibayar): ?string
    {
        if ($totalDibayar <= 0) {
            return null;
        }

        return 'Pesanan ini sudah menerima '.Rupiah::format($totalDibayar).'. Bila uang dikembalikan, super-admin mencatat refund.';
    }

    /**
     * Peringatan sebelum pesanan yang sudah menerima uang dihapus (soft delete). Omzet basis kas menghitung baris
     * pembayaran yang berlaku apa pun status pesanannya, jadi menghapus pesanan TIDAK mengeluarkan uangnya dari omzet; dan
     * sesudah dihapus, pembayaran baru (termasuk refund) ditolak. Refund harus dicatat lebih dulu.
     */
    public static function teksPeringatanHapus(int $totalDibayar): ?string
    {
        if ($totalDibayar <= 0) {
            return null;
        }

        return 'Pesanan ini sudah menerima '.Rupiah::format($totalDibayar).'. Uang itu tetap terhitung di omzet walau pesanannya '
            .'dihapus, dan sesudah dihapus refund tidak bisa dicatat lagi. Bila uangnya akan dikembalikan, catat refund '
            .'(super-admin) sebelum menghapus.';
    }
}
