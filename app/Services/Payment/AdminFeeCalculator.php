<?php

namespace App\Services\Payment;

use InvalidArgumentException;

/**
 * Satu-satunya tempat menghitung biaya layanan per metode bayar.
 * Controller, form, test, dan export wajib lewat sini.
 */
final class AdminFeeCalculator
{
    /**
     * Biaya layanan untuk harga (SETELAH diskon) dan channel tertentu.
     *
     * @param  string  $channel  kunci di config('payment.channels')
     */
    public function calculate(int $harga, string $channel): int
    {
        $cfg = config("payment.channels.{$channel}");

        if (! is_array($cfg)) {
            throw new InvalidArgumentException("Metode bayar tidak dikenal: {$channel}");
        }

        return match ($cfg['type']) {
            'flat' => (int) $cfg['fee'],
            // biaya = ceil(harga x r / (1 - r)), r = MDR x (1 + PPN), supaya
            // biaya >= r x (harga + biaya) = potongan Midtrans dari total bayar.
            'percent_gross' => (int) ceil($harga * $this->rate($cfg) / (1 - $this->rate($cfg))),
            default => throw new InvalidArgumentException("Tipe fee tidak dikenal: {$cfg['type']}"),
        };
    }

    /** Potongan efektif Midtrans per rupiah total bayar: MDR x (1 + PPN). */
    public function rate(array $cfg): float
    {
        return $cfg['mdr'] * (1 + $cfg['vat']);
    }
}
