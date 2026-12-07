<?php

namespace App\Http\Controllers;

use App\Models\PromoCode;
use App\Models\ReferralCode;
use Illuminate\Http\Request;

/**
 * API publik validasi kode promo/referral di form pendaftaran.
 * Memeriksa tabel promo_codes (diskon) lebih dulu, lalu referral_codes (cashback).
 */
class PromoCodeValidationController extends Controller
{
    public function __invoke(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'price' => 'required|numeric|min:0',
            'program_id' => 'required|integer|exists:programs,id',
        ]);

        $code = strtoupper($request->code);
        $price = $request->price;
        $programId = $request->program_id;

        // First, check promo_codes table (discount)
        $promo = PromoCode::where('code', $code)->first();
        if ($promo) {
            if ($error = $promo->getValidationError($programId)) {
                return $this->invalidCodeResponse($error);
            }

            $discountAmount = (float) ceil($promo->calculateDiscount($price));

            return response()->json([
                'valid' => true,
                'type' => 'promo',
                'promo' => [
                    'id' => $promo->id,
                    'code' => $promo->code,
                    'name' => $promo->name,
                    'value' => $promo->value,
                    'is_percentage' => $promo->is_percentage,
                ],
                'discount_amount' => $discountAmount,
                'final_price' => $price - $discountAmount,
                'cashback_amount' => 0,
                'message' => 'Potongan Rp '.number_format($discountAmount, 0, ',', '.'),
            ]);
        }

        // Then, check referral_codes table (cashback)
        $referral = ReferralCode::where('code', $code)->first();

        if (! $referral) {
            return $this->invalidCodeResponse();
        }

        if ($error = $referral->getValidationError($programId)) {
            return $this->invalidCodeResponse($error);
        }

        $cashbackAmount = (float) ceil($referral->calculateDiscount($price));

        return response()->json([
            'valid' => true,
            'type' => 'referral',
            'referral' => [
                'id' => $referral->id,
                'code' => $referral->code,
                'name' => $referral->name,
                'value' => $referral->value,
                'is_percentage' => $referral->is_percentage,
            ],
            'discount_amount' => 0,
            'final_price' => $price, // Referral tidak potong harga
            'cashback_amount' => $cashbackAmount,
            'message' => 'Kode referral valid!',
        ]);
    }

    /**
     * Respons penolakan kode (status 422).
     *
     * Kode yang TIDAK DITEMUKAN selalu dijawab generik ("Kode tidak valid").
     * Kode yang ditemukan tetapi tidak bisa dipakai dijawab dengan alasan
     * spesifik (kuota penuh / kedaluwarsa / tidak berlaku untuk program),
     * supaya peserta tahu harus berbuat apa. Brute force tebak-tebakan kode
     * ditahan throttle `promo-check` (10/menit per IP).
     */
    private function invalidCodeResponse(string $message = 'Kode tidak valid')
    {
        return response()->json([
            'valid' => false,
            'message' => $message,
        ], 422);
    }
}
