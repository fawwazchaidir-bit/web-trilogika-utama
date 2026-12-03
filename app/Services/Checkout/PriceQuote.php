<?php

namespace App\Services\Checkout;

use App\Services\Payment\MidtransPaymentService;

/**
 * Hasil perhitungan harga satu pendaftaran. Tidak bisa diubah; tiap langkah
 * (diskon, cashback) menghasilkan salinan baru.
 *
 * Angka sengaja tidak di-cast: tipenya (int/float/string dari kolom) harus
 * sama persis dengan yang sebelumnya disimpan ke pesanan dan dikirim ke Midtrans.
 */
final class PriceQuote
{
    /**
     * @param  int|float|string  $harga  harga yang ditagihkan (setelah diskon bila ada)
     * @param  int|float|string  $adminFee  biaya layanan; dihitung dari harga SEBELUM diskon
     * @param  string  $status  process_dp atau process_full
     */
    public function __construct(
        public readonly mixed $harga,
        public readonly mixed $adminFee,
        public readonly string $status,
        public readonly mixed $discountAmount = 0,
        public readonly mixed $cashbackAmount = 0,
    ) {}

    /** Total yang dibayar peserta: harga setelah diskon + biaya admin. */
    public function total(): mixed
    {
        return $this->harga + $this->adminFee;
    }

    /** Kode promo/referral hanya berlaku untuk pembayaran penuh. */
    public function acceptsCode(): bool
    {
        return $this->status === MidtransPaymentService::STATUS_PROCESS_FULL;
    }

    public function withDiscount(mixed $discountAmount, mixed $harga): self
    {
        return new self($harga, $this->adminFee, $this->status, $discountAmount, $this->cashbackAmount);
    }

    public function withCashback(mixed $cashbackAmount): self
    {
        return new self($this->harga, $this->adminFee, $this->status, $this->discountAmount, $cashbackAmount);
    }
}
