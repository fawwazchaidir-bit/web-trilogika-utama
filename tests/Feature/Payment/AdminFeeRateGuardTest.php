<?php

namespace Tests\Feature\Payment;

use App\Services\Payment\AdminFeeCalculator;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Salah isi env (mis. PAYMENT_QRIS_MDR=0.7 untuk 0,7%) harus langsung gagal,
 * bukan diam-diam menagih biaya layanan puluhan persen.
 */
class AdminFeeRateGuardTest extends TestCase
{
    private function calc(): AdminFeeCalculator
    {
        return new AdminFeeCalculator;
    }

    public function test_mdr_salah_isi_0_7_ditolak(): void
    {
        config(['payment.channels.qris.mdr' => 0.7]);

        $this->expectException(InvalidArgumentException::class);
        $this->calc()->calculate(1000000, 'qris');
    }

    public function test_rate_negatif_ditolak(): void
    {
        config(['payment.channels.qris.mdr' => -0.007]);

        $this->expectException(InvalidArgumentException::class);
        $this->calc()->calculate(1000000, 'qris');
    }

    public function test_rate_tepat_0_1_ditolak(): void
    {
        config(['payment.channels.qris.mdr' => 0.1, 'payment.channels.qris.vat' => 0.0]);

        $this->expectException(InvalidArgumentException::class);
        $this->calc()->calculate(1000000, 'qris');
    }

    public function test_rate_langsung_dari_rate_juga_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->calc()->rate(['mdr' => 0.7, 'vat' => 0.11]);
    }

    public function test_nilai_sah_tetap_diterima(): void
    {
        // vat = 0 (tidak dikenai PPN), mdr = 0 (gratis), dan mendekati batas atas
        config(['payment.channels.qris.vat' => 0.0]);
        $this->assertSame(7050, $this->calc()->calculate(1000000, 'qris'));

        config(['payment.channels.qris.mdr' => 0.0, 'payment.channels.qris.vat' => 0.11]);
        $this->assertSame(0, $this->calc()->calculate(1000000, 'qris'));

        config(['payment.channels.qris.mdr' => 0.09, 'payment.channels.qris.vat' => 0.0]);
        $this->assertGreaterThan(0, $this->calc()->calculate(1000000, 'qris'));
    }

    public function test_transfer_bank_flat_tidak_terpengaruh(): void
    {
        config(['payment.channels.qris.mdr' => 0.7]);

        $this->assertSame(4440, $this->calc()->calculate(1000000, 'bank_transfer'));
    }
}
