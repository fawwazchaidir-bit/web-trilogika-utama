<?php

namespace App\Actions\Checkout;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Services\Checkout\PriceQuote;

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
}
