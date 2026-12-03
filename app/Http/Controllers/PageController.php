<?php

namespace App\Http\Controllers;

use App\Models\PesanProgram;
use Illuminate\Http\Request;
use App\Models\Card;
use App\Models\Program;
use App\Models\Article;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\Portofolio;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\DB;
use Midtrans\Snap;
use App\Models\Notification;
use App\Models\Testimonial;
use App\Services\Payment\MidtransPaymentService;

class PageController extends Controller
{
    //

    public function __construct()
    {
    }
    public function home()
    {
        // $cards = Card::all();
        $programs = Program::orderBy('created_at', 'desc')->take(3)->get();
        $partners = \App\Models\Partner::orderBy('created_at', 'desc')->get();
        // $articles = Article::orderBy('created_at', 'desc')->take(6)->get();
        // $portofolios = Portofolio::orderBy('created_at', 'desc')->take(3)->get();

        return view('guest.home', compact(['programs', 'partners']));
    }

    public function contact()
    {
        return view('guest.contact');
    }

    public function list_portofolio()
    {
        $portofolios = Portofolio::orderBy('created_at', 'desc')->paginate(12);
        return view('list_portofolio', compact('portofolios'));
    }
    public function show_portofolio($id)
    {
        $portofolio = Portofolio::find($id);
        return view('show_portofolio', compact('portofolio'));
    }

    public function portofolioSlug($slug)
    {
        $portofolio = Portofolio::where('slug', $slug)->first();
        if (!$portofolio) {
            abort(404);
        }
        return view('show_portofolio', compact('portofolio'));
    }
    public function programs(Request $request)
    {
        $query = Program::where('status', 'active');

        // Search by title
        if ($request->filled('q')) {
            $search = $request->input('q');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('content', 'like', "%{$search}%");
            });
        }

        // Filter by price range
        if ($request->filled('price_min')) {
            $query->where('harga', '>=', $request->input('price_min'));
        }
        if ($request->filled('price_max')) {
            $query->where('harga', '<=', $request->input('price_max'));
        }

        // Sorting
        $sort = $request->input('sort', 'newest');
        switch ($sort) {
            case 'oldest':
                $query->orderBy('created_at', 'asc');
                break;
            case 'price_low':
                $query->orderBy('harga', 'asc');
                break;
            case 'price_high':
                $query->orderBy('harga', 'desc');
                break;
            case 'title_az':
                $query->orderBy('title', 'asc');
                break;
            case 'title_za':
                $query->orderBy('title', 'desc');
                break;
            default:
                $query->orderBy('created_at', 'desc');
        }

        $programs = $query->paginate(9)->appends($request->query());
        $parents = \App\Models\Category::with('children')->whereNull('parent_id')->orderBy('name')->get();

        return view('guest.category_program', [
            'programs' => $programs,
            'parents' => $parents,
            'search' => $request->input('q'),
            'sort' => $sort,
            'priceMin' => $request->input('price_min'),
            'priceMax' => $request->input('price_max'),
        ]);
    }

    public function categoryProgram(Request $request, $slug)
    {
        // Normalize route segment: accept underscores and spaces, convert to hyphen slug
        $normalized = str($slug)->replace('_', '-')->slug();

        // Base query builder
        $query = Program::where('status', 'active');

        // Search by title
        if ($request->filled('q')) {
            $search = $request->input('q');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('content', 'like', "%{$search}%");
            });
        }

        // Filter by price range
        if ($request->filled('price_min')) {
            $query->where('harga', '>=', $request->input('price_min'));
        }
        if ($request->filled('price_max')) {
            $query->where('harga', '<=', $request->input('price_max'));
        }

        // Sorting
        $sort = $request->input('sort', 'newest');
        switch ($sort) {
            case 'oldest':
                $query->orderBy('created_at', 'asc');
                break;
            case 'price_low':
                $query->orderBy('harga', 'asc');
                break;
            case 'price_high':
                $query->orderBy('harga', 'desc');
                break;
            case 'title_az':
                $query->orderBy('title', 'asc');
                break;
            case 'title_za':
                $query->orderBy('title', 'desc');
                break;
            default:
                $query->orderBy('created_at', 'desc');
        }

        $parents = \App\Models\Category::with('children')->whereNull('parent_id')->orderBy('name')->get();
        $viewData = [
            'parents' => $parents,
            'search' => $request->input('q'),
            'sort' => $sort,
            'priceMin' => $request->input('price_min'),
            'priceMax' => $request->input('price_max'),
        ];

        // Determine if slug refers to a parent category or a subcategory
        $parent = \App\Models\Category::whereNull('parent_id')->where('slug', $normalized)->first();
        if ($parent) {
            $childIds = $parent->children()->pluck('id');
            $programs = (clone $query)->whereIn('category_id', $childIds)->paginate(9)->appends($request->query());
            $subcategories = $parent->children()->orderBy('name')->get();
            return view('guest.category_program', array_merge($viewData, [
                'programs' => $programs,
                'subcategories' => $subcategories,
                'parent' => $parent,
            ]));
        }

        $child = \App\Models\Category::whereNotNull('parent_id')->where('slug', $normalized)->first();
        if ($child) {
            $programs = (clone $query)->where('category_id', $child->id)->paginate(9)->appends($request->query());
            $parent = $child->parent;
            $subcategories = $parent ? $parent->children()->orderBy('name')->get() : collect();
            return view('guest.category_program', array_merge($viewData, [
                'programs' => $programs,
                'subcategories' => $subcategories,
                'parent' => $parent,
                'child' => $child,
            ]));
        }

        // Fallback: no category match, show latest programs
        $programs = $query->paginate(9)->appends($request->query());
        return view('guest.category_program', array_merge($viewData, [
            'programs' => $programs,
        ]));
    }
    public function programSlug($slug)
    {
        $program = Program::where('slug', $slug)
            ->with([
                'activeSchedules' => function ($q) {
                    $q->orderBy('start_time');
                },
                'schema.unitKompetensis'
            ])
            ->first();
        if (!$program) {
            abort(404);
        }
        $nextSchedule = $program->activeSchedules->first();

        return view('guest.show_program', compact('program', 'nextSchedule'));
    }

    public function articles(Request $request)
    {
        $query = Article::with('tags');

        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('title', 'like', "%$q%")->orWhere('content', 'like', "%$q%");
            });
        }

        if ($request->filled('tag')) {
            $tag = $request->input('tag');
            $query->whereHas('tags', function ($tagQuery) use ($tag) {
                $tagQuery->where('name', $tag);
            });
        }

        $sort = $request->input('sort', 'newest');
        if ($sort === 'oldest') {
            $query->orderBy('created_at', 'asc');
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $articles = $query->paginate(9)->appends($request->query());

        $tags = \App\Models\Tag::has('articles')->orderBy('name')->get();

        return view('guest.article-list', [
            'articles' => $articles,
            'tags' => $tags,
            'activeTag' => $request->input('tag'),
            'search' => $request->input('q'),
            'sort' => $sort,
        ]);
    }

    public function articleSlug($slug)
    {
        // firstOrFail: slug yang salah -> 404, bukan 500 (akses properti pada null)
        $article = Article::where('slug', $slug)->firstOrFail();
        $related = Article::whereDate('created_at', '<=', $article->created_at)
            ->where('id', '!=', $article->id)
            ->orderBy('created_at', 'desc')
            ->take(3)->get();
        if ($related->count() === 0) {
            $related = Article::whereDate('created_at', '>=', $article->created_at)
                ->where('id', '!=', $article->id)
                ->orderBy('created_at', 'desc')
                ->take(3)->get();
        }

        return view('guest.article-show', compact(['article', 'related']));
    }
    public function visiMisi()
    {
        return view('guest.visi-misi');
    }

    public function mendaftarProgram($link)
    {
        $program = Program::where('link', $link)->first();

        if (!$program) {
            abort(404);
        }

        // Check if program is inactive
        $programClosed = $program->status !== 'active';

        $schedules = $program->schedules()->where('status', 'open')->orderBy('start_time')->get();

        return view('guest.form_daftar_program', compact('program', 'schedules', 'programClosed'));
    }

    public function pesanProgram($slug)
    {
        return 404;
    }

    public function pesanProgramStore(Request $request)
    {
        $validate = $request->validate([
            'nama' => 'required',
            'email' => 'required|email:rfc,dns',
            'no_hp' => 'required',
            'tempat_lahir' => 'required',
            'tgl_lahir' => 'required',
            'jenis_kelamin' => 'required',
            'profesi' => 'required',
            'instansi' => 'required',
            'alamat_ktp' => 'required',
            'alamat_domisili' => 'required',
            'pendidikan' => 'required',
            'nama_sekolah' => 'required',
            'id_program' => 'required|exists:programs,id',
            'program_schedule_id' => 'required|exists:program_schedules,id',
            'harga' => 'required|in:DP,FULL',
            'payment_method' => 'required|in:bank_transfer,qris',
        ]);

        $program = Program::with('schedules')->find($validate['id_program']);
        $schedule = $program?->schedules->firstWhere('id', $validate['program_schedule_id']);

        if (!$program || !$schedule || $schedule->status !== 'open') {
            abort(404);
        }

        $harga = 0;
        $status = '';
        if ($request->input('harga') === 'DP') {
            if ($program->harga_dp > 100) {
                $harga = $program->harga_dp;
                $status = 'process_dp';
            } else {
                $harga = $program->harga;
                $status = 'process_full';
            }
        } else {
            $harga = $program->harga;
            $status = 'process_full';
        }

        // Get payment channel config
        $paymentMethod = $validate['payment_method'];
        $channelConfig = config("payment.channels.{$paymentMethod}");

        // Calculate admin fee based on type (flat or percent)
        if ($channelConfig['type'] === 'percent') {
            $adminFee = ceil($harga * $channelConfig['fee']); // Round up
        } else {
            $adminFee = $channelConfig['fee'];
        }

        $totalBayar = $harga + $adminFee;

        // Konfigurasi Midtrans di-set sekali di AppServiceProvider (config/midtrans.php)

        // Promo/Referral code only applies to FULL payment, not DP.
        // Kuota kode TIDAK dihitung di sini; dihitung saat pembayaran lunas
        // (MidtransPaymentService::countCodeUsage). Selama belum dibayar,
        // pesanan hanya "memesan" slot kuota (lihat ReservesUsageQuota).
        //
        // Cek kuota + simpan pesanan dilakukan dalam SATU transaksi, dan baris
        // kode dikunci (lockForUpdate) bila punya max_usage. Pesanan juga
        // langsung disimpan dengan status process_*, supaya langsung menahan
        // slot kuota sebelum request berikutnya mengecek. Tanpa ini, dua
        // pendaftar bersamaan sama-sama melihat "sisa 1" lalu keduanya lolos.
        $useCode = $status === 'process_full'
            && ($request->filled('promo_code_id') || $request->filled('referral_code_id'));

        // Apakah kode ini ber-kuota? Dicek DI LUAR transaksi (autocommit), karena
        // di InnoDB (REPEATABLE READ) SELECT biasa pertama di dalam transaksi
        // membentuk snapshot. Jika SELECT itu terjadi sebelum kunci diperoleh,
        // count() reservasi setelah kunci tetap memakai snapshot lama dan tidak
        // melihat pesanan yang baru di-commit pendaftar lain, sehingga kuota
        // tetap bisa jebol. Karena itu, di dalam transaksi query PERTAMA harus
        // langsung lockForUpdate (locking read tidak membentuk snapshot) dan
        // JANGAN menaruh SELECT biasa di atasnya.
        $isPromo = $request->filled('promo_code_id');
        $codeModelClass = $isPromo ? \App\Models\PromoCode::class : \App\Models\ReferralCode::class;
        $codeId = $request->input($isPromo ? 'promo_code_id' : 'referral_code_id');
        $codeText = strtoupper(trim((string) $request->input('promo_code')));

        $findCode = fn (bool $lock) => $codeModelClass::query()
            ->whereKey($codeId)
            ->where('code', $codeText)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();

        $needsLock = $useCode && (bool) optional($findCode(false))->max_usage;

        $pesanProgram = DB::transaction(function () use ($validate, $program, $schedule, $paymentMethod, $status, $useCode, $needsLock, $isPromo, $findCode, $adminFee, &$harga) {
            $promoCodeId = null;
            $referralCodeId = null;
            $discountAmount = 0;
            $cashbackAmount = 0;

            if ($useCode) {
                // Kode (teks) wajib dikirim dan harus cocok dengan ID hasil validasi,
                // supaya ID promo tidak bisa ditebak-tebak tanpa mengetahui kodenya.
                // Kode ber-kuota: pendaftar lain yang memakai kode sama menunggu
                // transaksi ini selesai, lalu menghitung kuota dari data terbaru.
                $codeModel = $findCode($needsLock);

                $error = $codeModel
                    ? $codeModel->getValidationError($program->id)
                    : ($isPromo ? 'Kode promo tidak valid, silakan terapkan ulang.' : 'Kode referral tidak valid, silakan terapkan ulang.');
                if ($error) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['promo_code' => $error]);
                }

                if ($isPromo) {
                    $promoCodeId = $codeModel->id;
                    $discountAmount = ceil($codeModel->calculateDiscount($harga));
                    $harga = ceil(max(0, $harga - $discountAmount));
                } else {
                    $referralCodeId = $codeModel->id;
                    // Cashback dihitung untuk pemilik kode, bukan user yang mendaftar
                    $cashbackAmount = ceil($codeModel->calculateDiscount($harga));
                }
            }

            $pesanProgram = new PesanProgram([
                'nama' => $validate['nama'],
                'email' => $validate['email'],
                'no_hp' => $validate['no_hp'],
                'tempat_lahir' => $validate['tempat_lahir'],
                'tgl_lahir' => $validate['tgl_lahir'],
                'jenis_kelamin' => $validate['jenis_kelamin'],
                'profesi' => $validate['profesi'],
                'instansi' => $validate['instansi'],
                'alamat_ktp' => $validate['alamat_ktp'],
                'alamat_domisili' => $validate['alamat_domisili'],
                'pendidikan' => $validate['pendidikan'],
                'nama_sekolah' => $validate['nama_sekolah'],
                'id_program' => $validate['id_program'],
                'program_schedule_id' => $schedule->id,
                'payment_method' => $paymentMethod,
            ]);

            // Kolom sensitif (harga, biaya, status, promo/referral) dihitung server dan
            // sengaja bukan $fillable, jadi di-set eksplisit dengan forceFill.
            $pesanProgram->forceFill([
                'harga' => $harga,
                'admin_fee' => $adminFee,
                'status' => $status,
                // Promo and Referral code data
                'promo_code_id' => $promoCodeId,
                'referral_code_id' => $referralCodeId,
                'discount_amount' => $discountAmount,
                'cashback_amount' => $cashbackAmount,
            ])->save();

            // uuid dibuat di event creating; order_id Midtrans = uuid
            $pesanProgram->forceFill(['order_id' => $pesanProgram->uuid])->save();

            return $pesanProgram;
        });

        // Total bayar memakai harga setelah diskon (jika ada)
        $totalBayar = $harga + $adminFee;

        $params = [
            'transaction_details' => [
                'order_id' => $pesanProgram->uuid,
                'gross_amount' => $totalBayar,
            ],
            'customer_details' => [
                'first_name' => $validate['nama'],
                'phone' => $validate['no_hp'],
                'email' => $validate['email'],
                'billing_address' => [
                    'first_name' => $validate['nama'],
                    'phone' => $validate['no_hp'],
                    'address' => $validate['alamat_ktp'],
                ],
            ],
            'item_details' => [
                [
                    'id' => $validate['id_program'],
                    'price' => $harga,
                    'quantity' => 1,
                    'name' => substr($program->title . ' - ' . ($schedule->start_time ? \Carbon\Carbon::parse($schedule->start_time)->format('d M Y') : 'Jadwal'), 0, 50),
                ],
                [
                    'id' => 'ADMIN_FEE',
                    'price' => $adminFee,
                    'quantity' => 1,
                    'name' => 'Biaya Layanan',
                ],
            ],
            // Lock payment method to user's selection
            'enabled_payments' => $channelConfig['enabled_payments'],
        ];

        // Panggilan Snap sengaja di LUAR transaksi/kunci baris (jaringan lambat
        // tidak boleh menahan kunci). Jika gagal, pesanan dibatalkan supaya
        // tidak menggantung sebagai pesanan yatim yang menahan kuota promo.
        try {
            $snapToken = Snap::getSnapToken($params);
        } catch (\Throwable $e) {
            $pesanProgram->forceFill(['status' => MidtransPaymentService::STATUS_CANCELED])->save();

            \Illuminate\Support\Facades\Log::error('Snap token gagal dibuat; pesanan dibatalkan', [
                'order_id' => $pesanProgram->order_id,
                'error' => $e->getMessage(),
            ]);

            $message = 'Pembayaran belum bisa diproses saat ini. Silakan coba lagi beberapa saat lagi.';

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $message], 502);
            }

            return back()->withInput()->withErrors(['payment' => $message]);
        }

        $pesanProgram->forceFill(['snap_token' => $snapToken])->save();

        // Jika AJAX request, return JSON untuk direct popup Midtrans
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'snap_token' => $snapToken,
                'redirect_url' => route('pay.program', $pesanProgram->uuid),
                'order_id' => $pesanProgram->uuid,
            ]);
        }

        return redirect()->route('pay.program', $pesanProgram->uuid)->with([
            'status' => 'success',
        ]);
    }

    public function payProgram($uuid)
    {
        $pesanProgram = PesanProgram::where('uuid', $uuid)->first();

        if (!$pesanProgram) {
            abort(404, 'Data pembayaran tidak ditemukan.');
        }

        $program = Program::where('id', $pesanProgram->id_program)->first();

        if (!$program) {
            abort(404, 'Program tidak ditemukan.');
        }

        return view('guest.payment', compact(['pesanProgram', 'program']));
    }

    /**
     * Dipanggil browser setelah popup Midtrans selesai (onSuccess/onPending).
     * Status TIDAK diambil dari browser; server mengecek langsung ke API
     * Midtrans, sehingga status langsung ter-update tanpa verifikasi manual
     * walaupun webhook Midtrans terlambat/gagal terkirim.
     */
    public function paySuccess(PesanProgram $pesanProgram, MidtransPaymentService $payments)
    {
        $result = $payments->sync($pesanProgram);

        return response()->json([
            'result' => $result,
            'status' => $pesanProgram->status,
            'paid' => in_array($pesanProgram->status, MidtransPaymentService::PAID_STATUSES, true),
        ]);
    }

    public function paymentMethod()
    {
        return view('guest.payment_method');
    }
    public function gallery()
    {
        $gallery = Portofolio::orderBy('created_at', 'desc')->paginate(12);
        // dd($images);
        return view('guest.gallery', compact('gallery'));
    }



    public function history()
    {
        return view('guest.history');
    }

    public function profilPimpinan()
    {
        return view('guest.profil-pimpinan');
    }

    public function profilLembaga()
    {
        return view('guest.profil-lembaga');
    }

    public function kerjaSama()
    {
        return view('guest.kerja-sama');
    }

    public function howToRegister()
    {
        return view('guest.how-to-register');
    }

    public function howToPay()
    {
        return view('guest.how-to-pay');
    }

    public function kelasAlumni()
    {
        $highlightTestimonials = Testimonial::where('is_active', 1)
            ->where('is_highlight', 1)
            ->latest()
            ->limit(4)
            ->get();

        $testimonials = Testimonial::where('is_active', 1)
            ->latest()
            ->get();

        return view('guest.kelas-alumni', compact(
            'highlightTestimonials',
            'testimonials'
        ));

        // $testimonials = Testimonial::where('is_active', true)
        //     ->latest()
        //     ->get();

        // return view('guest.kelas-alumni', compact('testimonials'));
    }

    // SAMPLE CERTIFICATE PREVIEW (A4 dummy template)
    public function sampleCertificate()
    {
        return view('certificates.sample');
    }

    public function sertifDummy()
    {
        // View ini membutuhkan data sertifikat; sebelumnya tidak ada data yang dikirim
        // sehingga selalu "Undefined variable $esertif" (500). Pakai data contoh in-memory
        // (tanpa database) berstatus draft.
        $esertif = (object) [
            'status' => 'draft',
            'no_sertifikat' => '000/TRI/CONTOH',
            'tanggal_terbit' => now(),
            'qr_code_path' => null,
            'peserta' => (object) ['nama' => 'Nama Peserta Contoh'],
            'program' => (object) ['title' => 'Nama Program Contoh'],
        ];

        return view('certificates.sertif-dummy', [
            'esertif' => $esertif,
            'schedule' => (object) ['start_time' => now(), 'end_time' => now()],
            'unit_kompetensis' => collect([
                (object) ['kode' => 'X.000000.001.01', 'judul' => 'Unit Kompetensi Contoh'],
            ]),
            'lembaga' => 'TRILOGIKA EDUTAMA',
            'hasil' => 'KOMPETEN',
            'hasil_en' => 'COMPETENT',
            'gelar_non_akademik' => null,
            'acuan_skkni' => 'SKKNI Contoh',
            'total_jpl' => 8,
        ]);
    }

    public function privacy_policy()
    {
        return view('guest.privacy-policy');
    }

    public function delivery_policy()
    {
        return view('delivery-policy');
    }

    public function refund_policy()
    {
        return view('refund-policy');
    }

    // controller metas
    public function meta($link)
    {
        $data = FbAds::where('link', $link)->firstOrFail();

        // Kirim data ke view
        return view('layouts.meta.fb_ads', compact('data'));

    }

    public function metaStore(Request $request)
    {
        // Validasi input
        $request->validate([
            'phone' => ['required', 'regex:/^\+?[0-9]{6,20}$/'],
            'fbads_id' => 'required|integer',
            'name' => 'required|string',
            'institution' => 'nullable|string',
        ]);

        // Ambil data dari form
        $phone = $request->input('phone'); // Nomor telepon lengkap (dengan kode negara)


        // Simpan data ke database jika belum ada
        FbMessage::create([
            'fbads_id' => $request->input('fbads_id'),
            'name' => $request->input('name'),
            'no_tlp' => $phone, // Menyimpan nomor telepon lengkap dengan kode negara
            'instansi' => $request->input('institution'),
        ]);

        // Kembalikan tampilan sukses
        return response()->json([
            'message' => 'Data berhasil disimpan!',
            'success' => true
        ]);
    }
}
