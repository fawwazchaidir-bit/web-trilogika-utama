<?php

namespace App\Http\Controllers;

use App\Actions\Alumni\PromoteToAlumni;
use App\Actions\Checkout\CreateManualRegistration;
use App\DataTables\PesanProgramDataTable;
use App\Exceptions\PembayaranDitolak;
use App\Exports\PesanProgramExport;
use App\Http\Controllers\Concerns\MenanganiPembayaranDitolak;
use App\Http\Requests\Pembayaran\UbahStatusPesananRequest;
use App\Http\Requests\StoreManualRegistrationRequest;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Services\Checkout\PricingService;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PanelPembayaran;
use App\Services\Payment\PembayaranService;
use App\Support\Rupiah;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use App\Support\AuditLog;
use Throwable;

class PesanProgramController extends Controller
{
    use MenanganiPembayaranDitolak;

    /**
     * Category ID for Webinar programs.
     * Used to filter PBK vs Webinar registrations.
     */
    const WEBINAR_CATEGORY_ID = PesanProgramDataTable::WEBINAR_CATEGORY_ID;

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
     * Form "Tambah Pendaftar Manual": peserta yang membayar langsung di kantor atau lokasi (admin dan super-admin).
     *
     * Admin hanya mendapat jadwal yang terbuka (Program::isScheduleOpenForRegistration); super-admin mendapat semua jadwal
     * program aktif, dengan penanda `tertutup` untuk input susulan. ?jenis=webinar menyaring ke kategori Webinar supaya
     * tombol di halaman Webinar langsung relevan. Harga khusus (nego) hanya tampil untuk super-admin.
     */
    public function create(Request $request)
    {
        $superAdmin = (bool) $request->user()->hasRole('super-admin');
        $webinar = $request->query('jenis') === 'webinar';

        $programs = Program::query()
            ->where('status', 'active')
            ->when($webinar, fn ($q) => $q->where('category_id', self::WEBINAR_CATEGORY_ID))
            ->with('schedules')
            ->orderBy('title')
            ->get()
            ->map(function (Program $program) use ($superAdmin) {
                $jadwal = $program->schedules
                    ->sortByDesc('start_time')
                    ->map(fn ($j) => [
                        'id' => $j->id,
                        'label' => $j->start_time?->format('d M Y H:i').' - '.$j->end_time?->format('d M Y H:i'),
                        'tertutup' => ! $program->isScheduleOpenForRegistration($j),
                    ])
                    // Admin biasa hanya jadwal terbuka; super-admin semuanya (yang tertutup diberi penanda di dropdown).
                    ->filter(fn (array $j) => $superAdmin || ! $j['tertutup'])
                    ->values()
                    ->all();

                return [
                    'id' => $program->id,
                    'title' => $program->title,
                    'harga' => (int) round((float) $program->harga),
                    'harga_dp' => (int) round((float) $program->harga_dp),
                    // Aturan yang sama dengan PricingService::quote: DP hanya untuk program berbayar dengan harga_dp > MIN_DP
                    'dp_tersedia' => $program->harga > 0 && $program->harga_dp > PricingService::MIN_DP,
                    'jadwal' => $jadwal,
                ];
            })
            ->values();

        return view('pesan_program.create', [
            'programs' => $programs,
            'superAdmin' => $superAdmin,
            'webinar' => $webinar,
        ]);
    }

    /**
     * Simpan pendaftar manual. Seluruh aturan (jadwal, harga, promo, harga khusus, duplikat, pencatatan pembayaran, log)
     * ada di CreateManualRegistration; di sini hanya memetakan hasilnya ke respons web. ValidationException (kode promo,
     * jadwal ditutup, duplikat, dan sejenisnya) otomatis kembali ke form dengan isian lama; penolakan bisnis pencatatan
     * pembayaran dipetakan ke field form dengan cara yang sama (tidak ada pesanan yang tersisa).
     */
    public function store(StoreManualRegistrationRequest $request, CreateManualRegistration $buat)
    {
        try {
            $registration = $buat->handle($request->validated(), $request->codeSelection(), $request->user());
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, url()->previous(), [
                'nominal' => 'jenis_bayar',
                'jenis' => 'jenis_bayar',
                'dibayar_at' => 'tanggal_bayar',
                'metode' => 'metode_bayar_manual',
                'catatan' => 'catatan_admin',
                'pesanan' => 'jenis_bayar',
                'pembayaran' => 'jenis_bayar',
                'sumber' => 'jenis_bayar',
            ]);
        }

        return redirect()
            ->route('admin.pesan-program.show', $registration->order)
            ->with('success', 'Pendaftar manual berhasil ditambahkan. Status: '.CreateManualRegistration::labelStatus($registration->order).'.');
    }

    /**
     * Display the specified resource.
     */
    public function show(PesanProgram $pesanProgram)
    {
        // Eager load schedule relationship (pembuat: admin yang menginput pendaftar manual)
        $pesanProgram->load('schedule', 'program', 'pembuat');

        // Sinkronkan status ke Midtrans setiap kali detail dibuka, sehingga
        // admin tidak perlu verifikasi manual bila webhook terlambat.
        // Cek ke Midtrans hanya selama pembayaran belum final; pesanan yang
        // sudah lunas/batal tidak perlu memanggil API eksternal tiap dibuka.
        // Pesanan manual (dan gratis) tidak punya transaksi di Midtrans: tidak pernah dicek ke sana.
        if (in_array($pesanProgram->status, \App\Services\Payment\MidtransPaymentService::PENDING_STATUSES, true)
            && ! MidtransPaymentService::tanpaMidtrans($pesanProgram)) {
            app(\App\Services\Payment\MidtransPaymentService::class)->sync($pesanProgram);
        }
        $midtransStatus = $pesanProgram->midtrans_status ?? 'empty';

        // Relasi program memuat program yang sudah dihapus (withTrashed); null hanya bila barisnya hilang.
        $program = $pesanProgram->program;

        // Panel Pembayaran dibangun SETELAH sinkron Midtrans di atas: sinkron bisa baru saja mencatat pembayaran.
        $panel = PanelPembayaran::untuk($pesanProgram);

        return view('pesan_program.show', compact(['pesanProgram', 'program', 'midtransStatus', 'panel']));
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
        } elseif ($pesanProgram->isManual()) {
            // Pesanan manual (dibuat admin) juga tidak punya transaksi di Midtrans: API tidak dipanggil
            $status = 'Manual (tanpa Midtrans)';
        } else {
            try {
                // fetchStatus: null bila transaksi belum ada di Midtrans (404); error jaringan/otentikasi dilempar.
                $transaction = app(MidtransPaymentService::class)->fetchStatus((string) $pesanProgram->order_id);
                $status = $transaction->transaction_status ?? 'not found';
            } catch (Throwable $e) {
                $status = 'not found';
            }
        }

        $panel = PanelPembayaran::untuk($pesanProgram);

        return view('pesan_program.edit', compact(['pesanProgram', 'status', 'panel']));
    }

    /**
     * Tombol status di halaman edit: Paid DP, Paid Full, Canceled.
     *
     * Status pesanan TIDAK lagi diketik bebas. Paid DP dan Paid Full MENCATAT PEMBAYARAN (nominal, tanggal, metode wajib;
     * kwitansi, bukti, catatan opsional) lewat PembayaranService, dan status paid_dp/paid_full lalu diturunkan dari total
     * yang sudah dibayar (nominal sebagian = tetap paid_dp). Paid Full pada pesanan yang sudah menerima DP dicatat sebagai
     * pelunasan. Canceled hanya membatalkan pesanan; pembayaran yang sudah masuk TIDAK dihapus (uang dikembalikan lewat
     * refund oleh super-admin). Kuota promo/referral tetap dihitung sekali oleh PesanProgramObserver saat pesanan lunas.
     */
    public function update(UbahStatusPesananRequest $request, PesanProgram $pesanProgram, PembayaranService $pembayaran)
    {
        $halamanEdit = route('admin.pesan-program.edit', $pesanProgram);

        try {
            if ($request->aksi() === UbahStatusPesananRequest::AKSI_CANCELED) {
                $pembayaran->tandaiBatal($pesanProgram, $request->user());

                return $this->redirectSetelahBatal($pesanProgram);
            }

            $pesan = $this->catatDariTombol($request, $pesanProgram, $pembayaran);
        } catch (PembayaranDitolak $e) {
            return $this->tanggapiPenolakan($e, $halamanEdit, ['alasan' => 'alasan_anggap_lunas']);
        }

        return redirect()->route('admin.pesan-program.index')->with('success', $pesan);
    }

    /**
     * Paid DP / Paid Full: catat pembayaran (dan, bila super-admin memintanya, tutup sisa sebagai potongan) dalam SATU
     * transaksi, supaya gagal di tengah tidak meninggalkan pembayaran tercatat tanpa penutupan yang diminta. Berkas bukti
     * yang sudah tersimpan dihapus bila transaksinya gagal.
     */
    private function catatDariTombol(UbahStatusPesananRequest $request, PesanProgram $pesanProgram, PembayaranService $pembayaran): string
    {
        $panel = PanelPembayaran::untuk($pesanProgram);
        $jenis = $request->aksi() === UbahStatusPesananRequest::AKSI_PAID_DP
            ? PembayaranPesanan::JENIS_DP
            : $panel->jenisPaidFull();
        $data = $request->dataPembayaran($jenis);
        $anggapLunas = $request->anggapLunas();
        $baris = null;

        try {
            DB::transaction(function () use ($pembayaran, $pesanProgram, $request, $data, $anggapLunas, &$baris) {
                // Nominal boleh kosong hanya bila admin hanya menutup sisa sebagai potongan (validasi memastikan hal ini).
                if ($data['nominal'] !== null) {
                    $baris = $pembayaran->catat($pesanProgram, $data, $request->user());
                }

                if ($anggapLunas) {
                    $pembayaran->anggapLunas($pesanProgram, $request->alasanAnggapLunas(), $request->user());
                }
            });
        } catch (Throwable $e) {
            if ($baris?->bukti_bayar !== null) {
                Storage::disk('local')->delete($baris->bukti_bayar);
            }

            throw $e;
        }

        $pesan = $baris !== null
            ? $baris->frasaPembayaran().' '.Rupiah::format($baris->nominal).' berhasil dicatat.'
            : 'Sisa tagihan dijadikan potongan.';

        if ($baris !== null && $anggapLunas) {
            $pesan .= ' Sisa tagihan dijadikan potongan.';
        }

        return $pesan.' Status pesanan: '.$pesanProgram->status.'. Sisa tagihan: '.Rupiah::format($pesanProgram->sisaTagihan()).'.';
    }

    /** Pesanan dibatalkan; bila sudah menerima uang, peringatan refund ikut tampil sebagai pesan sesudah aksi. */
    private function redirectSetelahBatal(PesanProgram $pesanProgram)
    {
        $redirect = redirect()->route('admin.pesan-program.index')->with('success', 'Program berhasil diperbarui');
        $peringatan = PanelPembayaran::teksPeringatanBatal((int) $pesanProgram->total_dibayar);

        return $peringatan === null ? $redirect : $redirect->with('peringatan', $peringatan);
    }

    public function destroy(PesanProgram $pesanProgram)
    {
        // Hanya super-admin yang boleh menghapus data pendaftaran
        if (!auth()->user()->hasRole('super-admin')) {
            return redirect()->route('admin.pesan-program.index')
                ->with('error', 'Anda tidak memiliki izin untuk menghapus data pendaftaran.');
        }

        $peringatan = PanelPembayaran::teksPeringatanHapus((int) $pesanProgram->total_dibayar);

        $pesanProgram->delete();
        $redirect = redirect()->route('admin.pesan-program.index')->with('success', 'Program berhasil di hapus');

        return $peringatan === null ? $redirect : $redirect->with('peringatan', $peringatan);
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

        AuditLog::record('export_data', null, [
            'jenis' => 'pendaftar-program',
            'dari' => $startDate,
            'sampai' => $endDate,
            // Berkas kini berisi riwayat pembayaran per transaksi (data keuangan), jadi log mencatat sheet yang diunduh
            'sheet' => ['pendaftar', 'pembayaran'],
        ]);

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
