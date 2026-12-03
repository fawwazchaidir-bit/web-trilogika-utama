<?php

namespace App\Services\Checkout;

use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Services\Payment\MidtransPaymentService;

/**
 * Satu-satunya tempat menghitung harga pendaftaran: harga penuh atau DP,
 * biaya admin per metode bayar, diskon promo, dan cashback referral.
 *
 * Urutan yang berlaku (jangan diubah tanpa keputusan bisnis):
 *  1. Harga dasar: FULL = harga program; DP = harga_dp bila > 100, selain itu harga penuh.
 *  2. Biaya admin dihitung dari harga dasar SEBELUM diskon.
 *  3. Promo mengurangi harga; referral hanya mencatat cashback untuk pemilik kode.
 *  4. Total = harga setelah diskon + biaya admin.
 */
class PricingService
{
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
        if ($paymentType === 'DP' && $program->harga_dp > self::MIN_DP) {
            $harga = $program->harga_dp;
            $status = MidtransPaymentService::STATUS_PROCESS_DP;
        } else {
            $harga = $program->harga;
            $status = MidtransPaymentService::STATUS_PROCESS_FULL;
        }

        return new PriceQuote($harga, $this->adminFee($harga, $paymentMethod), $status);
    }

    /**
     * Biaya admin: nominal tetap (flat) atau persentase dari harga, dibulatkan ke atas.
     */
    public function adminFee(mixed $harga, string $paymentMethod): mixed
    {
        $channel = config("payment.channels.{$paymentMethod}");

        if ($channel['type'] === 'percent') {
            return ceil($harga * $channel['fee']);
        }

        return $channel['fee'];
    }

    /** Terapkan kode promo: harga turun, diskon tercatat. */
    public function applyPromo(PriceQuote $quote, PromoCode $promo): PriceQuote
    {
        $discount = ceil($promo->calculateDiscount($quote->harga));

        return $quote->withDiscount($discount, ceil(max(0, $quote->harga - $discount)));
    }

    /** Terapkan kode referral: harga tetap, cashback untuk pemilik kode tercatat. */
    public function applyReferral(PriceQuote $quote, ReferralCode $referral): PriceQuote
    {
        return $quote->withCashback(ceil($referral->calculateDiscount($quote->harga)));
    }
}
