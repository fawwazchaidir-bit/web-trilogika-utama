<?php

namespace App\Observers;

use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;

class PesanProgramObserver
{
    public function __construct(private MidtransPaymentService $payments) {}

    /**
     * Kuota kode promo/referral dihitung tepat satu kali ketika pesanan
     * berstatus lunas, dari jalur mana pun (webhook, sinkronisasi otomatis,
     * maupun admin yang mengubah status secara manual).
     */
    public function saved(PesanProgram $pesanProgram): void
    {
        $this->payments->countCodeUsage($pesanProgram);
    }
}
