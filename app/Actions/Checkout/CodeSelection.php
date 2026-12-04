<?php

namespace App\Actions\Checkout;

/**
 * Kode promo atau referral yang dipilih peserta di form (ID + teks yang diketik).
 */
final class CodeSelection
{
    public function __construct(
        public readonly bool $isPromo,
        public readonly mixed $id,
        public readonly string $text,
    ) {}

    /** @return class-string<\App\Models\PromoCode|\App\Models\ReferralCode> */
    public function modelClass(): string
    {
        return $this->isPromo ? \App\Models\PromoCode::class : \App\Models\ReferralCode::class;
    }
}
