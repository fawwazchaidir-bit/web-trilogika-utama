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
        $article = Article::where('slug', $slug)->first();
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

        // dd($related);
        if (!$article) {
            abort(404);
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

        // Handle promo code (discount) or referral code (cashback) - ONLY for FULL payment
        $promoCodeId = null;
        $referralCodeId = null;
        $discountAmount = 0;
        $cashbackAmount = 0;

        // Promo/Referral code only applies to FULL payment, not DP.
        // Kuota kode TIDAK dihitung di sini; dihitung saat pembayaran lunas
        // (MidtransPaymentService::countCodeUsage). Selama belum dibayar,
        // pesanan hanya "memesan" slot kuota (lihat ReservesUsageQuota).
        if ($status === 'process_full' && ($request->filled('promo_code_id') || $request->filled('referral_code_id'))) {
            // Kode (teks) wajib dikirim dan harus cocok dengan ID hasil validasi,
            // supaya ID promo tidak bisa ditebak-tebak tanpa mengetahui kodenya.
            $code = strtoupper(trim((string) $request->input('promo_code')));

            if ($request->filled('promo_code_id')) {
                $promo = \App\Models\PromoCode::query()
                    ->whereKey($request->input('promo_code_id'))
                    ->where('code', $code)
                    ->first();

                $error = $promo ? $promo->getValidationError($program->id) : 'Kode promo tidak valid, silakan terapkan ulang.';
                if ($error) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['promo_code' => $error]);
                }

                $promoCodeId = $promo->id;
                $discountAmount = ceil($promo->calculateDiscount($harga));
                $harga = ceil(max(0, $harga - $discountAmount));
            } else {
                $referral = \App\Models\ReferralCode::query()
                    ->whereKey($request->input('referral_code_id'))
                    ->where('code', $code)
                    ->first();

                $error = $referral ? $referral->getValidationError($program->id) : 'Kode referral tidak valid, silakan terapkan ulang.';
                if ($error) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['promo_code' => $error]);
                }

                $referralCodeId = $referral->id;
                // Cashback dihitung untuk pemilik kode, bukan user yang mendaftar
                $cashbackAmount = ceil($referral->calculateDiscount($harga));
            }
        }

        // Recalculate total with discount (jika ada)
        $totalBayar = $harga + $adminFee;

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

        // Kolom sensitif (harga, biaya, promo/referral) dihitung server dan
        // sengaja bukan $fillable, jadi di-set eksplisit dengan forceFill.
        $pesanProgram->forceFill([
            'harga' => $harga,
            'admin_fee' => $adminFee,
            // Promo and Referral code data
            'promo_code_id' => $promoCodeId,
            'referral_code_id' => $referralCodeId,
            'discount_amount' => $discountAmount,
            'cashback_amount' => $cashbackAmount,
        ])->save();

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

        $snapToken = Snap::getSnapToken($params);
        $pesanProgram->harga = $harga;
        $pesanProgram->snap_token = $snapToken;
        $pesanProgram->status = $status;
        $pesanProgram->order_id = $params['transaction_details']['order_id'];
        $pesanProgram->save();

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
        return view('certificates.sertif-dummy');
    }

    public function edit($id)
    {
        $data = PesanProgram::find($id);

        return response()->json([
            'data' => $data
        ]);
    }

    public function update(Request $request, $id)
    {
        $data = PesanProgram::find($id);

        $data->nama = $request->input('nama');
        $data->email = $request->input('email');
        $data->tempat_lahir = $request->input('tempat_lahir');
        $data->tgl_lahir = $request->input('tgl_lahir');
        $data->no_hp = $request->input('no_hp');
        $data->alamat = $request->input('alamat');
        $data->pendidikan = $request->input('pendidikan');
        $data->nama_sekolah = $request->input('nama_sekolah');
        $data->program = $request->input('program');
        $data->harga = $request->input('harga');
        $data->status = $request->input('status');

        $data->save();

        return redirect()->route('pesan-program.index')->with('success', 'Data berhasil diperbarui!');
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
            'phone' => 'required|string',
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
