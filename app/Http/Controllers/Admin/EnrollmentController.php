<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PesanProgram;
use App\Services\LmsService;
use App\Support\AuditLog;
use Illuminate\Http\Request;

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

        // Alamat login LMS untuk peserta (kartu info dan tombol "Copy Pesan untuk Peserta"); menunjuk ke LMS,
        // bukan ke web utama. Halaman ini tidak pernah memuat password LMS.
        $lmsLoginUrl = (new LmsService)->loginUrl();

        return view('enrollment.index', compact('payments', 'lmsLoginUrl'));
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

        if (! $payment->program || ! $payment->program->lms_course_id) {
            return back()->with('error', 'Program tidak terhubung ke LMS.');
        }

        $lmsService = new LmsService;

        $result = $lmsService->enrollUser([
            'name' => $payment->nama,
            'email' => $payment->email,
            'lms_course_id' => $payment->program->lms_course_id,
            'payment_ref' => $payment->uuid,
        ]);

        $berhasil = (bool) ($result['success'] ?? false);
        $baru = $berhasil ? $this->akunBaru($result['data'] ?? null) : null;

        // Dicatat untuk berhasil DAN gagal. Tanpa password dan tanpa isi respons LMS.
        AuditLog::record('enroll_lms', $payment, [
            'email' => $payment->email,
            'lms_course_id' => $payment->program->lms_course_id,
            'berhasil' => $berhasil,
            'akun_baru' => $baru,
        ]);

        if ($berhasil) {
            // Mark as enrolled (optional: add a column 'lms_enrolled_at' to pesan_programs)
            $payment->forceFill(['lms_enrolled_at' => now()])->save();

            return back()->with('success', match ($baru) {
                true => 'Akun LMS baru dibuat untuk '.$payment->nama.'. Tautan atur password dikirim ke email peserta (bisa butuh beberapa menit).',
                false => $payment->nama.' sudah punya akun LMS dan sudah didaftarkan ke kursus.',
                null => $payment->nama.' berhasil didaftarkan ke LMS.',
            });
        }

        return back()->with('error', 'Gagal enroll ke LMS: '.($result['message'] ?? 'Unknown error'));
    }

    /**
     * Minta LMS mengirim tautan atur password ke email peserta. LMS hanya menjadwalkan email; password tidak
     * pernah dikirim balik, jadi pesan sukses tidak boleh terdengar seperti password sudah diganti.
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $lmsService = new LmsService;

        $result = $lmsService->resetPassword($request->email);

        $berhasil = (bool) ($result['success'] ?? false);

        AuditLog::record('reset_password_lms', null, [
            'email' => $request->email,
            'berhasil' => $berhasil,
        ]);

        if ($berhasil) {
            return back()->with('success', 'Permintaan berhasil. Tautan atur password dikirim ke email '.$request->email.' (bisa butuh beberapa menit).');
        }

        return back()->with('error', 'Gagal reset password: '.($result['message'] ?? 'Unknown error'));
    }

    /**
     * Apakah LMS membuat akun baru? Dibaca dari data.is_new_user (kontrak L-3), lalu is_new_user; hanya boolean
     * sungguhan yang dianggap jawaban (nilai lain, termasuk "true" teks, berarti LMS belum memberi tahu: null).
     */
    private function akunBaru(mixed $data): ?bool
    {
        $nilai = data_get($data, 'data.is_new_user', data_get($data, 'is_new_user'));

        return is_bool($nilai) ? $nilai : null;
    }
}
