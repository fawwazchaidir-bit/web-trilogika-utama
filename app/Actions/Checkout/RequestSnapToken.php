<?php

namespace App\Actions\Checkout;

use App\Services\Payment\MidtransPaymentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Midtrans\Snap;

/**
 * Meminta Snap token ke Midtrans untuk pesanan yang baru dibuat.
 *
 * Panggilan Snap sengaja di LUAR transaksi/kunci baris (jaringan lambat
 * tidak boleh menahan kunci). Jika gagal, pesanan dibatalkan supaya
 * tidak menggantung sebagai pesanan yatim yang menahan kuota promo.
 */
class RequestSnapToken
{
    /** Batas panjang billing_address.address di Snap Midtrans. */
    private const MIDTRANS_ADDRESS_MAX = 200;

    /**
     * @param  array<string, mixed>  $data  hasil validasi StoreRegistrationRequest
     * @return string|null token Snap, atau null bila Midtrans gagal (pesanan sudah dibatalkan)
     */
    public function handle(Registration $registration, array $data): ?string
    {
        $order = $registration->order;

        try {
            $snapToken = Snap::getSnapToken($this->params($registration, $data));
        } catch (\Throwable $e) {
            $order->forceFill(['status' => MidtransPaymentService::STATUS_CANCELED])->save();

            Log::error('Snap token gagal dibuat; pesanan dibatalkan', [
                'order_id' => $order->order_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $order->forceFill(['snap_token' => $snapToken])->save();

        return $snapToken;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function params(Registration $registration, array $data): array
    {
        $order = $registration->order;
        $quote = $registration->quote;
        $schedule = $registration->schedule;
        $channelConfig = config("payment.channels.{$data['payment_method']}");

        return [
            'transaction_details' => [
                'order_id' => $order->uuid,
                // Total memakai harga setelah diskon (jika ada)
                'gross_amount' => $quote->total(),
            ],
            'customer_details' => [
                'first_name' => $data['nama'],
                'phone' => $data['no_hp'],
                'email' => $data['email'],
                'billing_address' => [
                    'first_name' => $data['nama'],
                    'phone' => $data['no_hp'],
                    // Midtrans menolak alamat > 200 karakter (form mengizinkan 255); hanya yang dikirim
                    // dipotong, alamat di database tetap utuh.
                    'address' => Str::limit($data['alamat_ktp'], self::MIDTRANS_ADDRESS_MAX, ''),
                ],
            ],
            'item_details' => [
                [
                    'id' => $data['id_program'],
                    'price' => $quote->harga,
                    'quantity' => 1,
                    'name' => substr($registration->program->title.' - '.($schedule->start_time ? Carbon::parse($schedule->start_time)->format('d M Y') : 'Jadwal'), 0, 50),
                ],
                [
                    'id' => 'ADMIN_FEE',
                    'price' => $quote->adminFee,
                    'quantity' => 1,
                    'name' => 'Biaya Layanan',
                ],
            ],
            // Lock payment method to user's selection
            'enabled_payments' => $channelConfig['enabled_payments'],
            // Jendela bayar sama dengan masa reservasi kuota promo/referral (ReservesUsageQuota):
            // VA yang dibayar setelah slot kuota dilepas tidak boleh lagi diterima Midtrans.
            'expiry' => [
                'unit' => 'hour',
                'duration' => $this->paymentWindowHours(),
            ],
        ];
    }

    /** Masa berlaku pembayaran (jam). Nilai config <= 0 berarti reservasi dimatikan: pakai bawaan Midtrans 24 jam. */
    private function paymentWindowHours(): int
    {
        $hours = (int) config('payment.promo_reservation_hours', 24);

        return $hours > 0 ? $hours : 24;
    }
}
