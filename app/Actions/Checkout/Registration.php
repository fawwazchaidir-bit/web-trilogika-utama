<?php

namespace App\Actions\Checkout;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Services\Checkout\PriceQuote;
use App\Services\Payment\MidtransPaymentService;

/**
 * Hasil CreateRegistration: pesanan yang sudah tersimpan beserta rinciannya.
 */
final class Registration
{
    public function __construct(
        public readonly PesanProgram $order,
        public readonly Program $program,
        public readonly ProgramSchedule $schedule,
        public readonly PriceQuote $quote,
    ) {}

    /** Pesanan total Rp0 yang sudah langsung lunas (tidak perlu Snap). */
    public function isFree(): bool
    {
        return $this->order->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE;
    }
}
