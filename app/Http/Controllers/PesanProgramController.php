<?php

namespace App\Http\Controllers;

use App\Exports\PesanProgramExport;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\Tag;
use App\Models\Peserta;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DataTableOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Midtrans\Transaction;
use Midtrans\CoreApi as MidtransCoreApi;

class PesanProgramController extends Controller
{
    /**
     * Category ID for Webinar programs.
     * Used to filter PBK vs Webinar registrations.
     */
    const WEBINAR_CATEGORY_ID = 13;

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
            return $this->buildDatatable(isWebinar: false);
        }
        return view('pesan_program.index');
    }

    /**
     * Display Webinar registrations.
     */
    public function webinarIndex()
    {
        if (request()->ajax()) {
            return $this->buildDatatable(isWebinar: true);
        }
        return view('pesan_program.webinar_index');
    }

    /**
     * Build the DataTable response, scoped by webinar/PBK filter.
     */
    private function buildDatatable(bool $isWebinar)
    {
        $query = PesanProgram::with(['program.schedules', 'schedule'])->select('pesan_programs.*');

        // Scope by Webinar or PBK category
        $webinarCategoryId = self::WEBINAR_CATEGORY_ID;
        if ($isWebinar) {
            $query->whereHas('program', function ($q) use ($webinarCategoryId) {
                $q->where('category_id', $webinarCategoryId);
            });
        } else {
            // PBK = semua yang BUKAN webinar: program berkategori lain, tanpa kategori,
            // atau programnya sudah tidak ada. (Setara dengan "tidak punya program
            // berkategori webinar", tetapi hanya satu subquery sehingga ringan di tabel besar.)
            $query->whereDoesntHave('program', function ($q) use ($webinarCategoryId) {
                $q->where('category_id', $webinarCategoryId);
            });
        }

        // Filter by LMS type
        if (request()->filled('lms_type')) {
            $lmsType = request()->input('lms_type');
            if ($lmsType === 'lms') {
                $query->whereHas('program', function ($q) {
                    $q->whereNotNull('lms_course_id');
                });
            } elseif ($lmsType === 'non_lms') {
                $query->whereHas('program', function ($q) {
                    $q->whereNull('lms_course_id');
                });
            }
        }

        // Paging, pencarian, dan sorting dikerjakan di SQL (LIMIT/OFFSET), bukan di PHP.
        return datatables()->eloquent($query)
            ->addIndexColumn()
            // No. bukan kolom tabel: jangan ikut dicari di SQL
            ->blacklist(['DT_RowIndex'])
            // Pencarian program.title lewat relasi (termasuk program yang sudah dihapus/soft delete)
            ->filterColumn('program.title', function ($q, $keyword) {
                $q->whereHas('program', function ($p) use ($keyword) {
                    $p->where('title', 'like', '%' . $keyword . '%');
                });
            })
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'nama' => 'pesan_programs.nama $1',
                    'created_at' => 'pesan_programs.created_at $1',
                    'status' => 'pesan_programs.status $1',
                    // Subquery (bukan join) agar program yang di-soft-delete tetap bisa diurutkan
                    'program.title' => function ($q, $dir) {
                        $q->orderBy(
                            Program::withTrashed()->select('title')->whereColumn('programs.id', 'pesan_programs.id_program')->limit(1),
                            $dir
                        );
                    },
                ], 'pesan_programs.created_at desc, pesan_programs.id desc'); // terbaru di atas
            })
            ->editColumn('program.title', function ($data) {
                return $data->program ? $data->program->title : '<span class="text-muted">(Program terhapus)</span>';
            })
            ->addColumn('jadwal', function ($data) {
                if ($data->schedule) {
                    $start = \Carbon\Carbon::parse($data->schedule->start_time)->translatedFormat('d M Y');
                    $end = \Carbon\Carbon::parse($data->schedule->end_time)->translatedFormat('d M Y');
                    return '<span class="badge bg-info text-dark">' . $start . ' - ' . $end . '</span>';
                }
                return '<span class="text-muted">-</span>';
            })
            ->addColumn('tipe_lms', function ($data) {
                if ($data->program && $data->program->lms_course_id) {
                    return '<span class="badge bg-primary">LMS</span>';
                }
                return '<span class="badge bg-secondary">Non-LMS</span>';
            })
            ->rawColumns(['created_at', 'status', 'program.title', 'jadwal', 'tipe_lms'])
            ->editColumn('created_at', function ($data) {
                return date('d-m-Y', strtotime($data->created_at));
            })
            ->editColumn('status', function ($data) {
                $dataCreatedAt = $data->created_at;
                if ($data->status == 'canceled') {
                    return '<span class="badge bg-danger">canceled</span>';
                } elseif (($dataCreatedAt->diffInDays(Carbon::now()) >= 1 && $data->status == 'process_dp') || ($dataCreatedAt->diffInDays(Carbon::now()) >= 1 && $data->status == 'process_full')) {
                    return '<span class="badge text-bg-warning">need action</span>';
                } elseif ($data->status == 'paid_dp' || $data->status == 'dp') {
                    return '<span class="badge bg-primary">paid dp</span>';
                } elseif ($data->status == 'paid_full' || $data->status == 'full') {
                    return '<span class="badge bg-success">paid full</span>';
                } else {
                    return '<span class="badge text-bg-warning">pending</span>';
                }
            })
            ->addColumn('action', function ($row) {
                $button = '
                <div class="btn-group" role="group" aria-label="Actions">
                    <a href="' . route('admin.pesan-program.show', $row->id) . '" class="btn icon btn-primary"><i class="bi bi-eye"></i></a>
                    <a href="' . route('admin.pesan-program.edit', $row->id) . '" class="btn icon btn-warning"><i class="bi bi-pencil"></i></a>';

                // Tombol delete hanya untuk super-admin
                if (auth()->user()->hasRole('super-admin')) {
                    $button .= '<a href="#" class="btn icon btn-danger" onclick="deletePost(' . $row->id . ')"><i class="bi bi-trash"></i></a>';
                }

                $button .= '<a href="#" class="btn icon btn-info export-to-peserta" data-id="' . $row->id . '" title="Export to Peserta"><i class="bi bi-person-plus"></i></a>';

                // Alumni promotion button
                if ($row->is_alumni) {
                    $button .= '<span class="btn icon btn-success" title="Sudah Alumni"><i class="bi bi-mortarboard-fill"></i></span>';
                } else {
                    // Only show for paid users
                    if (in_array($row->status, ['paid_full', 'paid_dp'])) {
                        $button .= '<a href="#" class="btn icon btn-outline-success promote-to-alumni" data-id="' . $row->id . '" title="Jadikan Alumni"><i class="bi bi-mortarboard"></i></a>';
                    }
                }

                $button .= '</div>';
                return new HtmlString($button);
            })
            ->make(true);
    }


    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('pesan_program.add_program');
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
        $pesanProgram->load('schedule');

        // Sinkronkan status ke Midtrans setiap kali detail dibuka, sehingga
        // admin tidak perlu verifikasi manual bila webhook terlambat.
        // Cek ke Midtrans hanya selama pembayaran belum final; pesanan yang
        // sudah lunas/batal tidak perlu memanggil API eksternal tiap dibuka.
        if (in_array($pesanProgram->status, \App\Services\Payment\MidtransPaymentService::PENDING_STATUSES, true)) {
            app(\App\Services\Payment\MidtransPaymentService::class)->sync($pesanProgram);
        }
        $midtransStatus = $pesanProgram->midtrans_status ?? 'empty';

        $program = Program::where('id', $pesanProgram->id_program)->first();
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
        $pesanProgram->forceFill($validatedData)->save();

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
            return response()->json(["success" => false, "message" => "Gagal export: " . $e->getMessage()], 500);
        }
    }



    /**
     * Promote a PesanProgram participant to Alumni (create User account)
     */
    public function promoteToAlumni(PesanProgram $pesanProgram)
    {
        try {
            // Check if already promoted
            if ($pesanProgram->is_alumni && $pesanProgram->alumni_user_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Peserta ini sudah menjadi alumni.'
                ], 409);
            }

            // Check if User with this email already exists
            $existingUser = \App\Models\User::where('email', $pesanProgram->email)->first();

            $password = null;

            if ($existingUser) {
                // User exists, just assign alumni role
                if (!$existingUser->hasRole('alumni')) {
                    $existingUser->assignRole('alumni');
                }
                $user = $existingUser;
            } else {
                // Create new user
                $password = \Illuminate\Support\Str::random(8);
                $user = \App\Models\User::create([
                    'name' => $pesanProgram->nama,
                    'email' => $pesanProgram->email,
                    'password' => \Illuminate\Support\Facades\Hash::make($password),
                    'email_verified_at' => now(),
                ]);
                $user->assignRole('alumni');
            }

            // Update PesanProgram
            $pesanProgram->forceFill([
                'is_alumni' => true,
                'alumni_user_id' => $user->id,
            ])->save();

            return response()->json([
                'success' => true,
                'message' => $password
                    ? "Alumni berhasil dibuat!"
                    : "Berhasil ditandai sebagai alumni (user sudah ada).",
                'email' => $pesanProgram->email,
                'password' => $password,
                'user_id' => $user->id,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal: ' . $e->getMessage()
            ], 500);
        }
    }
}

