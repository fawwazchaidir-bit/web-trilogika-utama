<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PesanProgram;
use App\Services\LmsService;
use Illuminate\Http\Request;
use App\Support\AuditLog;

class EnrollmentController extends Controller
{
    /**
     * Display list of successful payments for LMS courses that need enrollment action.
     */
    public function index()
    {
        // Get successful payments for programs that have an LMS course linked
        $payments = PesanProgram::with(['program'])
            ->whereHas('program', function ($query) {
                $query->whereNotNull('lms_course_id');
            })
            ->whereIn('status', ['paid_full', 'paid_dp'])
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        // Teks "Copy Semua" kredensial harus menunjuk ke LMS (bukan ke web utama).
        $lmsLoginUrl = (new LmsService())->loginUrl();

        $response = response()->view('enrollment.index', compact('payments', 'lmsLoginUrl'));

        // Halaman yang baru saja memuat kredensial (password LMS, tersamar di layar) tidak boleh disimpan
        // cache atau dipulihkan dari riwayat peramban lewat tombol kembali. Flash sesi sendiri hilang
        // setelah permintaan ini, jadi muat ulang biasa sudah tidak menampilkan kredensial.
        if (session()->has('credentials')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * Enroll a user to LMS based on a successful payment.
     */
    public function store(Request $request)
    {
        $request->validate([
            'payment_id' => 'required|exists:pesan_programs,id',
        ]);

        $payment = PesanProgram::with('program')->findOrFail($request->payment_id);

        if (!$payment->program || !$payment->program->lms_course_id) {
            return back()->with('error', 'Program tidak terhubung ke LMS.');
        }

        $lmsService = new LmsService();
        
        $result = $lmsService->enrollUser([
            'name' => $payment->nama,
            'email' => $payment->email,
            'lms_course_id' => $payment->program->lms_course_id,
            'payment_ref' => $payment->uuid,
        ]);

        if ($result['success']) {
            // Mark as enrolled (optional: add a column 'lms_enrolled_at' to pesan_programs)
            $payment->forceFill(['lms_enrolled_at' => now()])->save();
            
            // Check if credentials were returned (for new users)
            $credentials = $result['data']['credentials'] ?? null;
            
            if ($credentials) {
                return back()
                    ->with('success', 'Berhasil mendaftarkan ' . $payment->nama . ' ke LMS!')
                    ->with('credentials', $credentials);
            }
            
            return back()->with('success', 'Berhasil mendaftarkan ' . $payment->nama . ' ke LMS! (User sudah ada)');
        }

        return back()->with('error', 'Gagal enroll ke LMS: ' . ($result['message'] ?? 'Unknown error'));
    }

    /**
     * Reset user password via LMS API
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $lmsService = new LmsService();
        
        $result = $lmsService->resetPassword($request->email);

        AuditLog::record('reset_password_lms', null, [
            'email' => $request->email,
            'berhasil' => (bool) ($result['success'] ?? false),
        ]);

        if ($result['success']) {
            $credentials = $result['data']['credentials'] ?? null;
            
            if ($credentials) {
                return back()
                    ->with('success', 'Password berhasil direset untuk ' . $request->email)
                    ->with('credentials', $credentials);
            }
            
            return back()->with('success', 'Password berhasil direset untuk ' . $request->email);
        }

        return back()->with('error', 'Gagal reset password: ' . ($result['message'] ?? 'Unknown error'));
    }
}
