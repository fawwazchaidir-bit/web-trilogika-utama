<?php

namespace App\Http\Controllers;

use App\Helpers\MetaPixelHelper;
use Illuminate\Http\Request;
use App\Models\Card;
use App\Models\Program;
use App\Models\Article;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\Portofolio;
use Illuminate\Support\Facades\View;
use App\Models\Notification;
use App\Models\Testimonial;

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

        // Meta Pixel: ViewContent untuk detail program (dirender oleh layouts.front.header)
        $metaPixelEvent = 'ViewContent';
        $metaPixelData = MetaPixelHelper::programViewContent($program);

        return view('guest.show_program', compact('program', 'nextSchedule', 'metaPixelEvent', 'metaPixelData'));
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
