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
     * @param  int|float|string  $adminFee  biaya layanan; dihitung dari harga SETELAH diskon
     * @param  string  $status  process_dp atau process_full
     * @param  string|null  $paymentMethod  kunci config('payment.channels'); dipakai menghitung ulang biaya setelah diskon
     */
    public function __construct(
        public readonly mixed $harga,
        public readonly mixed $adminFee,
        public readonly string $status,
        public readonly mixed $discountAmount = 0,
        public readonly mixed $cashbackAmount = 0,
        public readonly ?string $paymentMethod = null,
    ) {}

    /** Total yang dibayar peserta: harga setelah diskon + biaya admin. */
    public function total(): mixed
    {
        return $this->harga + $this->adminFee;
    }

    /**
     * Total Rp0: pesanan langsung lunas tanpa Midtrans (payment_type 'free').
     * Harga NULL (belum ditetapkan) bukan gratis; gratis harus eksplisit Rp0.
     */
    public function isFree(): bool
    {
        return $this->harga !== null && (float) $this->total() <= 0;
    }

    /** Kode promo/referral hanya berlaku untuk pembayaran penuh. */
    public function acceptsCode(): bool
    {
        return $this->status === MidtransPaymentService::STATUS_PROCESS_FULL;
    }

    /** Harga turun karena diskon; biaya layanan ikut dihitung ulang dari harga baru bila diberikan. */
    public function withDiscount(mixed $discountAmount, mixed $harga, mixed $adminFee = null): self
    {
        return new self($harga, $adminFee ?? $this->adminFee, $this->status, $discountAmount, $this->cashbackAmount, $this->paymentMethod);
    }

    /**
     * Harga diganti nilai lain (harga khusus super-admin pada pendaftar manual). Biaya admin, diskon, dan cashback tetap
     * seperti semula; pemanggil menentukan sendiri apakah biaya ikut berubah.
     */
    public function withHarga(mixed $harga): self
    {
        return new self($harga, $this->adminFee, $this->status, $this->discountAmount, $this->cashbackAmount, $this->paymentMethod);
    }

    public function withCashback(mixed $cashbackAmount): self
    {
        return new self($this->harga, $this->adminFee, $this->status, $this->discountAmount, $cashbackAmount, $this->paymentMethod);
    }
}
