<?php

namespace App\Services\Payment;

use InvalidArgumentException;

/**
 * Satu-satunya tempat menghitung biaya layanan per metode bayar.
 * Controller, form, test, dan export wajib lewat sini.
 */
final class AdminFeeCalculator
{
    /** Batas atas tarif efektif yang masih masuk akal (10% dari total bayar). */
    public const MAX_RATE = 0.1;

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
            'percent_gross' => $this->percentGross($harga, $this->rate($cfg)),
            default => throw new InvalidArgumentException("Tipe fee tidak dikenal: {$cfg['type']}"),
        };
    }

    private function percentGross(int $harga, float $rate): int
    {
        return (int) ceil($harga * $rate / (1 - $rate));
    }

    /** Potongan efektif Midtrans per rupiah total bayar: MDR x (1 + PPN). */
    public function rate(array $cfg): float
    {
        $rate = $cfg['mdr'] * (1 + $cfg['vat']);

        // Tarif berupa pecahan (0,007 = 0,7%). Salah isi seperti PAYMENT_QRIS_MDR=0.7 (70%)
        // harus gagal keras, bukan menagih biaya layanan puluhan persen ke peserta.
        if ($rate < 0 || $rate >= self::MAX_RATE) {
            throw new InvalidArgumentException(
                'Tarif QRIS tidak masuk akal (MDR x (1 + PPN) harus antara 0 dan di bawah '.self::MAX_RATE.'). '
                .'Periksa PAYMENT_QRIS_MDR dan PAYMENT_VAT_RATE; tulis sebagai pecahan, mis. 0.007 untuk 0,7%.'
            );
        }

        return $rate;
    }
}
