<?php

namespace App\Http\Controllers;

use App\Helpers\MetaPixelHelper;
use App\Models\Category;
use App\Models\Program;
use App\Models\SlugRedirect;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Katalog program publik: daftar, per kategori, dan detail.
 */
class CatalogController extends Controller
{
    /** /programs */
    public function index(Request $request)
    {
        $sort = $request->input('sort', 'newest');
        $query = $this->query($request, $sort);

        $programs = $query->paginate(9)->appends($request->query());

        seo()->paginate($programs);

        return view('guest.category_program', array_merge($this->viewData($request, $sort), [
            'programs' => $programs,
        ]));
    }

    /**
     * /category-program/{category}: slug induk atau subkategori.
     *
     * Slug yang tidak dikenal 404 (dulu menampilkan semua program di URL apa pun, sehingga
     * satu halaman punya ratusan URL kembar). Varian penulisan (underscore, huruf besar) dan
     * slug lama dialihkan 301 ke slug kategori yang sekarang.
     */
    public function category(Request $request, $slug)
    {
        $normalized = str($slug)->replace('_', '-')->slug()->toString();

        $category = Category::with('parent')->where('slug', $normalized)->first();

        if (! $category) {
            $moved = SlugRedirect::resolve(Category::class, $normalized);
            abort_if(! $moved, 404);

            return $this->redirectToCategory($request, $moved);
        }

        if ($slug !== $category->slug) {
            return $this->redirectToCategory($request, $category);
        }

        $sort = $request->input('sort', 'newest');
        $query = $this->query($request, $sort);
        $viewData = $this->viewData($request, $sort);

        if ($category->parent_id === null) {
            // Kategori induk: program semua subkategorinya + program yang langsung ditaruh di induk
            // (mis. "webinar" tanpa subkategori; sebelumnya halamannya kosong walau programnya ada).
            $categoryIds = $category->children()->pluck('id')->push($category->id);
            $programs = (clone $query)->whereIn('category_id', $categoryIds)->paginate(9)->appends($request->query());
            $subcategories = $category->children()->orderBy('name')->get();

            seo()->forCategory($category)->paginate($programs);

            return view('guest.category_program', array_merge($viewData, [
                'programs' => $programs,
                'subcategories' => $subcategories,
                'parent' => $category,
            ]));
        }

        $programs = (clone $query)->where('category_id', $category->id)->paginate(9)->appends($request->query());
        $parent = $category->parent;
        $subcategories = $parent ? $parent->children()->orderBy('name')->get() : collect();

        seo()->forCategory($category, $parent)->paginate($programs);

        return view('guest.category_program', array_merge($viewData, [
            'programs' => $programs,
            'subcategories' => $subcategories,
            'parent' => $parent,
            'child' => $category,
        ]));
    }

    /** /program/{slug}: detail program. */
    public function show($slug)
    {
        $program = Program::where('slug', $slug)
            ->with([
                'activeSchedules' => function ($q) {
                    $q->orderBy('start_time');
                },
                'schema.unitKompetensis',
                'category.parent',
            ])
            ->first();
        if (! $program) {
            // Slug lama (judul/slug pernah diubah) -> 301 ke URL sekarang, bukan 404.
            $moved = SlugRedirect::resolve(Program::class, $slug);
            abort_if(! $moved, 404);

            return redirect()->route('program.slug', $moved->slug, 301);
        }
        // Huruf besar/kecil beda (MySQL tidak membedakan): satukan ke slug asli.
        if ($program->slug !== $slug) {
            return redirect()->route('program.slug', $program->slug, 301);
        }
        $nextSchedule = $program->activeSchedules->first();

        // Meta Pixel: ViewContent untuk detail program (dirender oleh layouts.front.header)
        $metaPixelEvent = 'ViewContent';
        $metaPixelData = MetaPixelHelper::programViewContent($program);

        seo()->forProgram($program);

        return view('guest.show_program', compact('program', 'nextSchedule', 'metaPixelEvent', 'metaPixelData'));
    }

    private function redirectToCategory(Request $request, Category $category)
    {
        return redirect()->route(
            'page.category.program',
            array_merge(['category' => $category->slug], $request->query()),
            301,
        );
    }

    /** Program aktif, difilter (q, price_min, price_max) dan diurutkan (sort). */
    private function query(Request $request, string $sort): Builder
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

        // Sorting. `id` sebagai tiebreaker: harga/tanggal/judul yang sama membuat urutan antar-halaman
        // tidak pasti, sehingga program bisa muncul dobel atau hilang saat pindah halaman.
        switch ($sort) {
            case 'oldest':
                $query->orderBy('created_at', 'asc')->orderBy('id', 'asc');
                break;
            case 'price_low':
                $query->orderBy('harga', 'asc')->orderBy('id', 'asc');
                break;
            case 'price_high':
                $query->orderBy('harga', 'desc')->orderBy('id', 'desc');
                break;
            case 'title_az':
                $query->orderBy('title', 'asc')->orderBy('id', 'asc');
                break;
            case 'title_za':
                $query->orderBy('title', 'desc')->orderBy('id', 'desc');
                break;
            default:
                $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
        }

        return $query;
    }

    /** Data umum view katalog: kategori induk + nilai filter yang sedang aktif. */
    private function viewData(Request $request, string $sort): array
    {
        return [
            'parents' => Category::with('children')->whereNull('parent_id')->orderBy('name')->get(),
            'search' => $request->input('q'),
            'sort' => $sort,
            'priceMin' => $request->input('price_min'),
            'priceMax' => $request->input('price_max'),
        ];
    }
}
