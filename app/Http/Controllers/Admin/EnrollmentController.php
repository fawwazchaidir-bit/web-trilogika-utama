<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PesanProgram;
use App\Services\LmsService;
use App\Support\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EnrollmentController extends Controller
{
    /** Batas panjang pesan dari LMS yang diteruskan ke admin. */
    private const BATAS_PESAN_LMS = 200;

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
            'status_lms' => $berhasil ? null : ($result['status'] ?? null),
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

        return back()->with('error', $this->pesanGagal($result, 'Gagal enroll ke LMS: '));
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
            'status_lms' => $berhasil ? null : ($result['status'] ?? null),
        ]);

        if ($berhasil) {
            return back()->with('success', 'Permintaan berhasil. Tautan atur password dikirim ke email '.$request->email.' (bisa butuh beberapa menit).');
        }

        if (($result['status'] ?? null) === 429) {
            $menit = $this->menitTunggu($result['retry_after'] ?? null);

            return back()->with('error', 'Terlalu sering meminta reset untuk peserta ini. Coba lagi '.$menit.' menit lagi.');
        }

        return back()->with('error', $this->pesanGagal($result, 'Gagal reset password: '));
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

    /** Menit tunggu dari retry_after (detik): dibulatkan ke atas; tanpa angka yang sah, "beberapa". */
    private function menitTunggu(mixed $retryAfter): string
    {
        return is_int($retryAfter) && $retryAfter > 0 ? (string) ceil($retryAfter / 60) : 'beberapa';
    }

    /**
     * Pesan error untuk admin menurut kode status LMS. Teks dari LMS (422) dibatasi 200 karakter dan HANYA boleh
     * dirender lewat {{ }}. Kode lain (5xx, timeout, konfigurasi, dst.) memakai pesan umum dari LmsService.
     */
    private function pesanGagal(array $result, string $awalanUmum): string
    {
        switch ($result['status'] ?? null) {
            case 401:
                return 'Koneksi ke LMS ditolak (API key tidak cocok). Hubungi developer.';

            case 422:
                $pesanLms = $result['lms_message'] ?? null;

                return is_string($pesanLms) && trim($pesanLms) !== ''
                    ? Str::limit(trim($pesanLms), self::BATAS_PESAN_LMS)
                    : 'Data ditolak LMS. Periksa email peserta.';

            default:
                return $awalanUmum.($result['message'] ?? 'Unknown error');
        }
    }
}
