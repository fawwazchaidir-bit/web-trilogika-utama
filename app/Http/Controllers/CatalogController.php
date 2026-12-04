<?php

namespace App\Http\Controllers;

use App\Helpers\MetaPixelHelper;
use App\Models\Category;
use App\Models\Program;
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

        return view('guest.category_program', array_merge($this->viewData($request, $sort), [
            'programs' => $programs,
        ]));
    }

    /** /category-program/{category}: slug induk, subkategori, atau tidak dikenal (semua program). */
    public function category(Request $request, $slug)
    {
        // Normalize route segment: accept underscores and spaces, convert to hyphen slug
        $normalized = str($slug)->replace('_', '-')->slug();

        $sort = $request->input('sort', 'newest');
        $query = $this->query($request, $sort);
        $viewData = $this->viewData($request, $sort);

        // Determine if slug refers to a parent category or a subcategory
        $parent = Category::whereNull('parent_id')->where('slug', $normalized)->first();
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

        $child = Category::whereNotNull('parent_id')->where('slug', $normalized)->first();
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
            abort(404);
        }
        $nextSchedule = $program->activeSchedules->first();

        // Meta Pixel: ViewContent untuk detail program (dirender oleh layouts.front.header)
        $metaPixelEvent = 'ViewContent';
        $metaPixelData = MetaPixelHelper::programViewContent($program);

        return view('guest.show_program', compact('program', 'nextSchedule', 'metaPixelEvent', 'metaPixelData'));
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

        // Sorting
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
