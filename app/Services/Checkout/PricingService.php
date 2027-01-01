<?php

namespace App\Services\Checkout;

use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Services\Payment\AdminFeeCalculator;
use App\Services\Payment\MidtransPaymentService;

/**
 * Satu-satunya tempat menghitung harga pendaftaran: harga penuh atau DP,
 * biaya admin per metode bayar, diskon promo, dan cashback referral.
 *
 * Urutan yang berlaku (jangan diubah tanpa keputusan bisnis):
 *  1. Harga dasar: FULL = harga program; DP = harga_dp bila > 100 DAN program berbayar (harga > 0),
 *     selain itu harga penuh. Program gratis tidak pernah menagih DP walau harga_dp masih berisi
 *     nilai bawaan (500000).
 *  2. Promo mengurangi harga; referral hanya mencatat cashback untuk pemilik kode.
 *  3. Biaya admin dihitung dari harga SETELAH diskon (AdminFeeCalculator), sama dengan
 *     yang ditampilkan form dan yang dipotong Midtrans dari total bayar.
 *  4. Total = harga setelah diskon + biaya admin. Harga Rp0 tidak dikenai biaya admin, dan
 *     total Rp0 berarti pesanan langsung lunas tanpa Midtrans (PriceQuote::isFree).
 */
class PricingService
{
    public function __construct(private AdminFeeCalculator $fees = new AdminFeeCalculator) {}

    /** harga_dp sama dengan atau di bawah nilai ini dianggap tidak diisi. */
    public const MIN_DP = 100;

    /**
     * Harga dasar + biaya admin, tanpa kode.
     *
     * @param  string  $paymentType  'DP' atau 'FULL'
     * @param  string  $paymentMethod  kunci di config('payment.channels')
     */
    public function quote(Program $program, string $paymentType, string $paymentMethod): PriceQuote
    {
        [$harga, $status] = $this->hargaDasar($program, $paymentType);

        return new PriceQuote($harga, $this->adminFee($harga, $paymentMethod), $status, paymentMethod: $paymentMethod);
    }

    /**
     * Harga dasar untuk pendaftar MANUAL (dibuat admin, bayar langsung di kantor/lokasi): harga dasar yang sama dengan
     * quote() (FULL atau DP), tetapi biaya admin SELALU 0 karena tidak ada channel Midtrans. paymentMethod sengaja null
     * sehingga applyPromo() tidak menghitung ulang biaya setelah diskon (biayanya tetap 0). AdminFeeCalculator tidak berubah.
     *
     * @param  string  $paymentType  'DP' atau 'FULL'
     */
    public function quoteManual(Program $program, string $paymentType): PriceQuote
    {
        [$harga, $status] = $this->hargaDasar($program, $paymentType);

        return new PriceQuote($harga, 0, $status);
    }

    /**
     * Aturan harga dasar (butir 1 docblock kelas), dipakai quote() dan quoteManual() supaya tidak ada dua salinan.
     *
     * @return array{0: mixed, 1: string} [harga, status awal]
     */
    private function hargaDasar(Program $program, string $paymentType): array
    {
        if ($paymentType === 'DP' && $program->harga > 0 && $program->harga_dp > self::MIN_DP) {
            return [$program->harga_dp, MidtransPaymentService::STATUS_PROCESS_DP];
        }

        return [$program->harga, MidtransPaymentService::STATUS_PROCESS_FULL];
    }

    /** Biaya admin untuk harga (setelah diskon) dan metode bayar; lihat AdminFeeCalculator. */
    public function adminFee(mixed $harga, string $paymentMethod): int
    {
        // Harga Rp0 (promo 100%, program gratis) tidak ditagih sama sekali: tanpa ini
        // biaya flat transfer bank membuat total tidak pernah Rp0. Form JS mengikuti aturan ini.
        if ((int) $harga <= 0) {
            return 0;
        }

        return $this->fees->calculate((int) $harga, $paymentMethod);
    }

    /** Terapkan kode promo: harga turun, diskon tercatat. */
    public function applyPromo(PriceQuote $quote, PromoCode $promo): PriceQuote
    {
        $discount = ceil($promo->calculateDiscount($quote->harga));

        $harga = ceil(max(0, $quote->harga - $discount));

        // Biaya layanan mengikuti harga setelah diskon
        $fee = $quote->paymentMethod !== null ? $this->adminFee($harga, $quote->paymentMethod) : null;

        return $quote->withDiscount($discount, $harga, $fee);
    }

    /** Terapkan kode referral: harga tetap, cashback untuk pemilik kode tercatat. */
    public function applyReferral(PriceQuote $quote, ReferralCode $referral): PriceQuote
    {
        return $quote->withCashback(ceil($referral->calculateDiscount($quote->harga)));
    }
}
