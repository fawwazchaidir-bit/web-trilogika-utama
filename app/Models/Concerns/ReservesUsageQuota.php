<?php

namespace App\Models\Concerns;

use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;

/**
 * Kuota kode promo/referral.
 *
 * - used_count  : jumlah pesanan yang SUDAH LUNAS memakai kode ini
 *                 (dinaikkan oleh MidtransPaymentService::countCodeUsage).
 * - reserved    : pesanan yang belum dibayar, masih dalam masa berlaku
 *                 pembayaran (config payment.promo_reservation_hours).
 *
 * Kuota dianggap habis jika used_count + reserved >= max_usage. Dengan begitu
 * kuota tidak berkurang oleh pendaftar yang tidak jadi bayar, tetapi juga
 * tidak "jebol" saat banyak orang mendaftar bersamaan.
 */
trait ReservesUsageQuota
{
    abstract protected function usageForeignKey(): string;

    public function reservedUsageCount(): int
    {
        $hours = (int) config('payment.promo_reservation_hours', 24);

        if ($hours <= 0 || ! $this->getKey()) {
            return 0;
        }

        return PesanProgram::query()
            ->where($this->usageForeignKey(), $this->getKey())
            ->whereIn('status', MidtransPaymentService::PENDING_STATUSES)
            ->whereNull('code_usage_counted_at')
            ->where('created_at', '>=', now()->subHours($hours))
            ->count();
    }

    public function isUsageLimitReached(): bool
    {
        if (! $this->max_usage) {
            return false; // Tanpa batas
        }

        return ((int) $this->used_count + $this->reservedUsageCount()) >= (int) $this->max_usage;
    }
}
