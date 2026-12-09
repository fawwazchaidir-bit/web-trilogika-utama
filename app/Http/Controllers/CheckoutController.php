<?php

namespace App\Http\Controllers;

use App\Actions\Checkout\CreateRegistration;
use App\Actions\Checkout\RequestSnapToken;
use App\Helpers\MetaPixelHelper;
use App\Http\Requests\StoreRegistrationRequest;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PanelPembayaran;

class CheckoutController extends Controller
{
    /** Halaman form pendaftaran program (/daftar/{link}). */
    public function form($link)
    {
        $program = Program::where('link', $link)->first();

        if (! $program) {
            abort(404);
        }

        // Hanya jadwal yang masih terbuka (status open, end_time belum lewat) yang ditawarkan.
        $schedules = $program->registrationSchedules();

        // Tutup bila program nonaktif atau tidak ada jadwal tersisa (aturan sama dengan server).
        $programClosed = $program->status !== 'active' || $schedules->isEmpty();

        return view('guest.form_daftar_program', compact('program', 'schedules', 'programClosed'));
    }

    /** Simpan pendaftaran lalu minta Snap token ke Midtrans. */
    public function store(StoreRegistrationRequest $request, CreateRegistration $register, RequestSnapToken $snap)
    {
        $registration = $register->handle($request->validated(), $request->codeSelection());
        $order = $registration->order;

        // Event Meta Pixel untuk browser (null bila pixel tidak aktif). Tidak memuat uuid pesanan.
        $meta = MetaPixelHelper::forRegistration($registration);

        // Total Rp0: sudah lunas di CreateRegistration, tidak ada pembayaran Midtrans.
        if ($registration->isFree()) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'free' => true,
                    'redirect_url' => route('pay.program', $order->uuid),
                    'meta' => $meta,
                ]);
            }

            return redirect()->route('pay.program', $order->uuid)->with([
                'status' => 'success',
            ]);
        }

        if ($snap->handle($registration, $request->validated()) === null) {
            $message = 'Pembayaran belum bisa diproses saat ini. Silakan coba lagi beberapa saat lagi.';

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $message], 502);
            }

            return back()->withInput()->withErrors(['payment' => $message]);
        }

        // Jika AJAX request, return JSON untuk direct popup Midtrans
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'snap_token' => $order->snap_token,
                'redirect_url' => route('pay.program', $order->uuid),
                'order_id' => $order->uuid,
                'meta' => $meta,
            ]);
        }

        return redirect()->route('pay.program', $order->uuid)->with([
            'status' => 'success',
        ]);
    }

    public function pay($uuid)
    {
        $pesanProgram = PesanProgram::with('program')->where('uuid', $uuid)->first();

        if (! $pesanProgram) {
            abort(404, 'Data pembayaran tidak ditemukan.');
        }

        // Relasi program memuat program yang sudah dihapus (withTrashed): pendaftar yang sudah
        // bayar tetap bisa membuka halamannya walau program kemudian dihapus admin. Pesanan yang
        // belum lunas tetap 404 untuk program terhapus (program itu sudah tidak dijual).
        $program = $pesanProgram->program;

        if (! $program || ($program->trashed() && ! in_array($pesanProgram->status, MidtransPaymentService::PAID_STATUSES, true))) {
            abort(404, 'Program tidak ditemukan.');
        }

        // Payload event Meta untuk halaman bayar (null bila pixel mati, pesanan gratis/lunas/batal/kedaluwarsa).
        $metaCheckout = MetaPixelHelper::initiateCheckout($pesanProgram, $program);
        $metaPurchase = MetaPixelHelper::purchase($pesanProgram, $program);

        // Pesanan yang baru membayar DP: halaman menampilkan DP yang diterima dan sisa pelunasan. Hanya angka pesanan INI
        // yang dikirim ke view (tanpa riwayat, kwitansi, atau nama pencatat).
        $ringkasDp = in_array($pesanProgram->status, [MidtransPaymentService::STATUS_PAID_DP, 'dp'], true)
            ? PanelPembayaran::untuk($pesanProgram)
            : null;

        return view('guest.payment', compact(['pesanProgram', 'program', 'metaCheckout', 'metaPurchase', 'ringkasDp']));
    }

    /**
     * Dipanggil browser setelah popup Midtrans selesai (onSuccess/onPending).
     * Status TIDAK diambil dari browser; server mengecek langsung ke API
     * Midtrans, sehingga status langsung ter-update tanpa verifikasi manual
     * walaupun webhook Midtrans terlambat/gagal terkirim.
     */
    public function success(PesanProgram $pesanProgram, MidtransPaymentService $payments)
    {
        $result = $payments->sync($pesanProgram);

        return response()->json([
            'result' => $result,
            'status' => $pesanProgram->status,
            'paid' => in_array($pesanProgram->status, MidtransPaymentService::PAID_STATUSES, true),
        ]);
    }
}
