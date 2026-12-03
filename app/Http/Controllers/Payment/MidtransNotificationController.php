<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Endpoint HTTP Notification (webhook) Midtrans.
 *
 * Set di Dashboard Midtrans > Settings > Payment > Notification URL:
 *   https://<domain>/api/payments/midtrans/notification
 */
class MidtransNotificationController extends Controller
{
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
