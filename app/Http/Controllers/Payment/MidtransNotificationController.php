<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Endpoint HTTP Notification (webhook) Midtrans.
 *
 * Set di Dashboard Midtrans > Settings > Payment > Notification URL:
 *   https://<domain>/api/payments/midtrans/notification
 *
 * Notification URL di dashboard Production DIPAKAI BERSAMA LMS (dua alamat dipisah koma), sehingga notifikasi pembayaran LMS
 * juga sampai ke sini. Kode pesanan LMS selalu berawalan "TRX-" atau "BDL-" (AWALAN_PESANAN_LMS), sedangkan kode pesanan website
 * adalah UUID dan tidak mungkin berawalan itu. Urutan keputusan:
 *  1. tanda tangan salah: 403 (berlaku untuk semua kode pesanan);
 *  2. kode pesanan LMS: 200 "ignored: not a web order" tanpa query database, tanpa mengubah data, dan tanpa memanggil API Midtrans.
 *     Wajib 200: balasan 404 atau 5xx membuat Midtrans mengirim ulang berkali-kali ke website;
 *  3. kode pesanan tidak dikenal lainnya: 200 "Order not found, ignored";
 *  4. pesanan website: status diambil ulang dari API Midtrans (sync).
 */
class MidtransNotificationController extends Controller
{
    /** Awalan kode pesanan LMS yang ikut masuk lewat Notification URL bersama; bukan pesanan website. */
    public const AWALAN_PESANAN_LMS = ['TRX-', 'BDL-'];

    public const PESAN_BUKAN_PESANAN_WEB = 'ignored: not a web order';

    public function __invoke(Request $request, MidtransPaymentService $payments): JsonResponse
    {
        $payload = $request->only(['order_id', 'status_code', 'gross_amount', 'signature_key', 'transaction_status']);

        if (! $payments->isValidSignature($payload)) {
            Log::warning('Midtrans notification: signature tidak valid', [
                'order_id' => $payload['order_id'] ?? null,
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $orderId = $payload['order_id'] ?? null;

        if (is_string($orderId) && Str::startsWith($orderId, self::AWALAN_PESANAN_LMS)) {
            // Setelah tanda tangan terbukti sah (mis. akun Midtrans yang sama dengan LMS) tetapi sebelum menyentuh database
            // atau API Midtrans. Balas 200 supaya Midtrans tidak mengirim ulang notifikasi pesanan LMS ke website ini.
            Log::info('Midtrans notification: bukan pesanan website (kode pesanan LMS), diabaikan', ['order_id' => $orderId]);

            return response()->json(['message' => self::PESAN_BUKAN_PESANAN_WEB]);
        }

        $order = PesanProgram::query()->where('order_id', $payload['order_id'])->first();

        if (! $order) {
            // Balas 200 agar Midtrans tidak retry terus untuk order yang bukan milik aplikasi ini
            // (mis. notifikasi tes dari dashboard atau order dari sistem lain di akun yang sama).
            Log::info('Midtrans notification: order tidak dikenal', ['order_id' => $payload['order_id']]);

            return response()->json(['message' => 'Order not found, ignored']);
        }

        // Payload webhook hanya dipakai sebagai pemicu. Status sebenarnya
        // diambil ulang dari API Midtrans di dalam sync().
        $result = $payments->sync($order);

        if ($result === MidtransPaymentService::RESULT_ERROR) {
            // Non-2xx membuat Midtrans mengirim ulang notifikasi nanti
            return response()->json(['message' => 'Temporary error, please retry'], 503);
        }

        Log::info('Midtrans notification diproses', ['order_id' => $order->order_id, 'result' => $result]);

        return response()->json(['message' => 'OK', 'result' => $result]);
    }
}
