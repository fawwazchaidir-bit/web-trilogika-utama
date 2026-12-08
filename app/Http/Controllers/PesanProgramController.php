<?php

namespace App\Http\Controllers;

use App\Actions\Alumni\PromoteToAlumni;
use App\DataTables\PesanProgramDataTable;
use App\Exports\PesanProgramExport;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Midtrans\Transaction;
use App\Support\AuditLog;

class PesanProgramController extends Controller
{
    /**
     * Category ID for Webinar programs.
     * Used to filter PBK vs Webinar registrations.
     */
    const WEBINAR_CATEGORY_ID = PesanProgramDataTable::WEBINAR_CATEGORY_ID;

    /**
     * Status pesanan yang boleh diset admin lewat form edit. Sama dengan status yang
     * dikenal MidtransPaymentService: menunggu bayar (process_*), lunas (paid_*), dibatalkan.
     */
    const STATUS_VALID = [
        MidtransPaymentService::STATUS_PROCESS_DP,
        MidtransPaymentService::STATUS_PROCESS_FULL,
        MidtransPaymentService::STATUS_PAID_DP,
        MidtransPaymentService::STATUS_PAID_FULL,
        MidtransPaymentService::STATUS_CANCELED,
    ];

    // Konfigurasi Midtrans di-set sekali di AppServiceProvider (config/midtrans.php)

    /**
     * Display a listing of the resource.
     */
    /**
     * Display PBK (non-webinar) registrations.
     */
    public function index()
    {
        if (request()->ajax()) {
            return (new PesanProgramDataTable)->response(isWebinar: false);
        }
        return view('pesan_program.index');
    }

    /**
     * Display Webinar registrations.
     */
    public function webinarIndex()
    {
        if (request()->ajax()) {
            return (new PesanProgramDataTable)->response(isWebinar: true);
        }
        return view('pesan_program.webinar_index');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
    }

    /**
     * Display the specified resource.
     */
    public function show(PesanProgram $pesanProgram)
    {
        // Eager load schedule relationship
        $pesanProgram->load('schedule', 'program');

        // Sinkronkan status ke Midtrans setiap kali detail dibuka, sehingga
        // admin tidak perlu verifikasi manual bila webhook terlambat.
        // Cek ke Midtrans hanya selama pembayaran belum final; pesanan yang
        // sudah lunas/batal tidak perlu memanggil API eksternal tiap dibuka.
        if (in_array($pesanProgram->status, \App\Services\Payment\MidtransPaymentService::PENDING_STATUSES, true)) {
            app(\App\Services\Payment\MidtransPaymentService::class)->sync($pesanProgram);
        }
        $midtransStatus = $pesanProgram->midtrans_status ?? 'empty';

        // Relasi program memuat program yang sudah dihapus (withTrashed); null hanya bila barisnya hilang.
        $program = $pesanProgram->program;
        return view('pesan_program.show', compact(['pesanProgram', 'program', 'midtransStatus']));
        // return json_encode($pesanProgram);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(PesanProgram $pesanProgram)
    {
        // Check if tags relationship is not null
        // $tags = $pesanProgram->tags ? $pesanProgram->tags->pluck('name')->toArray() : [];
        // $tags = implode(',', $tags);

        if ($pesanProgram->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            // Pesanan gratis (Rp0) tidak punya transaksi di Midtrans
            $status = MidtransPaymentService::PAYMENT_TYPE_FREE;
        } else {
            try {
                $transaction = Transaction::status($pesanProgram->order_id);
                $status = $transaction->transaction_status;
                // dd($transaction);
            } catch (\Exception $e) {
                $status = 'not found';
            }
        }

        // dd($transaction->transaction_status);

        return view('pesan_program.edit', compact(['pesanProgram', 'status']));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PesanProgram $pesanProgram)
    {
        // Validasi data: hanya status nyata yang dikenal sistem pembayaran
        // (lihat MidtransPaymentService). Perubahan manual ke status lunas tetap
        // memicu PesanProgramObserver (kuota promo/referral dihitung sekali).
        $validatedData = $request->validate([
            'status' => ['required', Rule::in(self::STATUS_VALID)],
        ]);

        // Update status pendaftaran (status bukan $fillable, jadi forceFill)
        $pesanProgram->forceFill($validatedData);

        // Ditandai lunas manual: isi tanggal lunas bila masih kosong (laporan/ekspor memakai paid_at).
        // Tanggal dari Midtrans yang sudah ada tidak ditimpa.
        if (in_array($validatedData['status'], MidtransPaymentService::PAID_STATUSES, true) && empty($pesanProgram->paid_at)) {
            $pesanProgram->paid_at = now();
        }

        $pesanProgram->save();

        // Sinkronisasi tags jika ada
        // if ($request->tags) {
        //     $tags = explode(',', $request->tags);
        //     $tags = collect($tags)->unique()->values()->all();
        //     $tagIds = [];
        //     foreach ($tags as $tag) {
        //         $tag = Tag::firstOrCreate(['name' => $tag]);
        //         $tagIds[] = $tag->id;
        //     }
        //     $pesanProgram->tags()->sync($tagIds);
        // }

        return redirect()->route('admin.pesan-program.index')->with('success', 'Program berhasil diperbarui');
    }
    public function destroy(PesanProgram $pesanProgram)
    {
        // Hanya super-admin yang boleh menghapus data pendaftaran
        if (!auth()->user()->hasRole('super-admin')) {
            return redirect()->route('admin.pesan-program.index')
                ->with('error', 'Anda tidak memiliki izin untuk menghapus data pendaftaran.');
        }

        $pesanProgram->delete();
        return redirect()->route('admin.pesan-program.index')->with('success', 'Program berhasil di hapus');
    }

    public function export(Request $request)
    {
        // Tanggal wajib valid; nilai yang sudah tervalidasi juga dipakai untuk nama file
        $validated = $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $startDate = $validated['start_date'];
        $endDate = $validated['end_date'];
        $date = $startDate . '_' . $endDate;

        AuditLog::record('export_data', null, ['jenis' => 'pendaftar-program', 'dari' => $startDate, 'sampai' => $endDate]);

        return Excel::download(new PesanProgramExport($startDate, $endDate), 'pesan_program' . $date . '.xlsx');
    }

    /**
     * Export a single pendaftar (PesanProgram) to Peserta table.
     */
    public function exportToPeserta(PesanProgram $pesanProgram)
    {
        try {
            // Map jenis_kelamin to enum values 'L' or 'P'
            $jkRaw = strtolower(trim((string) $pesanProgram->jenis_kelamin));
            $jk = null;
            if (in_array($jkRaw, ['l', 'laki', 'laki-laki', 'male', 'm'])) {
                $jk = 'L';
            } elseif (in_array($jkRaw, ['p', 'perempuan', 'perempuan', 'female', 'f'])) {
                $jk = 'P';
            }

            // Normalize tanggal_lahir to Y-m-d or null
            $tanggal = null;
            if (!empty($pesanProgram->tgl_lahir)) {
                try {
                    $tanggal = \Carbon\Carbon::parse($pesanProgram->tgl_lahir)->toDateString();
                } catch (\Exception $e) {
                    $tanggal = null;
                }
            }

            $data = [
                'nama' => $pesanProgram->nama,
                'email' => $pesanProgram->email,
                'telepon' => $pesanProgram->no_hp,
                'tanggal_lahir' => $tanggal,
                'tempat_lahir' => $pesanProgram->tempat_lahir,
                'jenis_kelamin' => $jk,
                'pendidikan' => $pesanProgram->pendidikan,
                'nama_sekolah' => $pesanProgram->nama_sekolah,
                'alamat' => $pesanProgram->alamat_domisili ?? $pesanProgram->alamat_ktp ?? '',
                'status' => 'active', // Default status untuk peserta yang diexport dari pendaftaran
                'program_id' => $pesanProgram->id_program, // Menyimpan ID program dari pendaftaran
            ];

            // Prevent duplicate peserta by email or telepon
            $existsQuery = Peserta::query();
            if (!empty($data['email'])) {
                $existsQuery->orWhere('email', $data['email']);
            }
            if (!empty($data['telepon'])) {
                $existsQuery->orWhere('telepon', $data['telepon']);
            }

            $existing = $existsQuery->first();
            if ($existing) {
                return response()->json(["success" => false, "message" => "Peserta sudah ada dengan email/telepon yang sama.", "peserta" => $existing], 409);
            }

            $peserta = Peserta::create($data);

            return response()->json(["success" => true, "message" => "Data berhasil diexport ke peserta", "peserta" => $peserta]);
        } catch (\Exception $e) {
            // Detail hanya di log server; pesan ke admin sengaja umum.
            \Log::error('Ekspor pendaftar ke peserta gagal', [
                'pesan_program_id' => $pesanProgram->getKey(),
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);

            return response()->json(["success" => false, "message" => "Gagal mengekspor data ke peserta. Silakan coba lagi."], 500);
        }
    }



    /**
     * Promote a PesanProgram participant to Alumni (create User account)
     *
     * Akun baru dibuat dengan password acak yang tidak pernah ditampilkan. Pemilik akun diundang
     * lewat email untuk mengatur passwordnya sendiri; bila email gagal, link atur password (bukan
     * password) dikembalikan sekali untuk disalin admin. Respons TIDAK PERNAH memuat password.
     */
    public function promoteToAlumni(PesanProgram $pesanProgram, PromoteToAlumni $promoteToAlumni)
    {
        try {
            // Seluruh langkah satu transaksi: akun, role, dan penanda pesanan berhasil bersama
            // atau dibatalkan bersama. Baris pesanan dikunci agar dua klik bersamaan tidak
            // sama-sama lolos pengecekan "sudah alumni".
            $hasil = DB::transaction(function () use ($pesanProgram, $promoteToAlumni) {
                // Query pertama di dalam transaksi: ambil ulang baris terkini sambil mengunci.
                // Model dari route binding bisa basi bila proses lain selesai lebih dulu.
                $pesanan = PesanProgram::whereKey($pesanProgram->getKey())->lockForUpdate()->firstOrFail();

                // Check if already promoted
                if ($pesanan->is_alumni && $pesanan->alumni_user_id) {
                    return ['sudah_alumni' => true];
                }

                // Akun dipakai ulang bila emailnya sudah terdaftar; hanya akun baru yang perlu diundang
                [$user, $akunBaru] = $promoteToAlumni->forEmail($pesanan->nama, $pesanan->email);

                // Update PesanProgram
                $pesanan->forceFill([
                    'is_alumni' => true,
                    'alumni_user_id' => $user->id,
                ])->save();

                return ['user' => $user, 'akun_baru' => $akunBaru, 'email' => $pesanan->email];
            });

            if (isset($hasil['sudah_alumni'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Peserta ini sudah menjadi alumni.',
                ], 409);
            }

            $user = $hasil['user'];

            if (! $hasil['akun_baru']) {
                return response()->json([
                    'success' => true,
                    'message' => 'Berhasil ditandai sebagai alumni (user sudah ada).',
                    'email' => $hasil['email'],
                    'user_id' => $user->id,
                    'akun_baru' => false,
                ]);
            }

            // Email dikirim setelah transaksi selesai: kegagalan SMTP tidak boleh membatalkan akun.
            $undangan = $promoteToAlumni->undang($user, auth()->user());

            return response()->json([
                'success' => true,
                'message' => $undangan['terkirim']
                    ? 'Alumni berhasil dibuat!'
                    : 'Alumni berhasil dibuat, tetapi email undangan gagal terkirim.',
                'email' => $hasil['email'],
                'user_id' => $user->id,
                'akun_baru' => true,
                'undangan_terkirim' => $undangan['terkirim'],
                'link_undangan' => $undangan['link'],
                'link_berlaku_menit' => $undangan['link'] ? $undangan['berlaku_menit'] : null,
            ]);
        } catch (\Exception $e) {
            // Detail hanya di log server; pesan ke admin sengaja umum.
            \Log::error('Promosi alumni gagal', [
                'pesan_program_id' => $pesanProgram->getKey(),
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal menjadikan peserta sebagai alumni. Silakan coba lagi.',
            ], 500);
        }
    }
}
