<?php

namespace App\Console\Commands;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Console\Command;

/**
 * Jaring pengaman: cek ulang ke Midtrans semua pesanan yang masih menunggu
 * pembayaran. Menangkap kasus webhook gagal terkirim / user menutup tab
 * sebelum callback browser jalan. Dijadwalkan tiap 10 menit (Console\Kernel).
 */
class SyncPendingPayments extends Command
{
    protected $signature = 'payments:sync-pending
                            {--hours= : Hanya pesanan yang dibuat dalam N jam terakhir (default config midtrans.reconcile_lookback_hours)}
                            {--limit=200 : Maksimal pesanan per eksekusi}';

    protected $description = 'Sinkronkan status pesanan yang belum lunas dengan API Midtrans';

    public function handle(MidtransPaymentService $payments): int
    {
        $hours = (int) ($this->option('hours') ?: config('midtrans.reconcile_lookback_hours', 72));
        $limit = max(1, (int) $this->option('limit'));

        $orders = PesanProgram::query()
            ->whereIn('status', MidtransPaymentService::PENDING_STATUSES)
            ->whereNotNull('order_id')
            // Pesanan gratis (Rp0) dan manual (dibuat admin) tidak punya transaksi di Midtrans
            ->where(fn ($q) => $q->whereNull('payment_type')->orWhereNotIn('payment_type', MidtransPaymentService::PAYMENT_TYPE_TANPA_MIDTRANS))
            ->where('created_at', '>=', now()->subHours($hours))
            // Pesanan menunggu bayar yang uang Midtrans-nya SUDAH dibukukan (di-refund penuh atau di-void) tidak akan berubah
            // oleh sinkron; menanyakannya terus hanya membuang panggilan API dan memenuhi log. Menunggu keputusan admin.
            ->whereDoesntHave('pembayaran', fn ($q) => $q->where('sumber', PembayaranPesanan::SUMBER_MIDTRANS))
            // Yang paling lama belum dicek didahulukan
            ->orderByRaw('payment_synced_at IS NOT NULL, payment_synced_at ASC')
            ->limit($limit)
            ->get();

        $summary = [];

        foreach ($orders as $order) {
            $result = $payments->sync($order);
            $summary[$result] = ($summary[$result] ?? 0) + 1;
        }

        $this->info(sprintf('Dicek: %d pesanan. %s', $orders->count(), json_encode($summary)));

        return self::SUCCESS;
    }
}
