<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Portofolio;
use App\Models\SlugRedirect;
use App\Models\Tag;
use Illuminate\Http\Request;

/**
 * Halaman publik konten: artikel, portofolio, dan galeri.
 */
class ArticlePageController extends Controller
{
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

        seo()->paginate($articles->currentPage());

        $tags = Tag::has('articles')->orderBy('name')->get();

        return view('guest.article-list', [
            'articles' => $articles,
            'tags' => $tags,
            'activeTag' => $request->input('tag'),
            'search' => $request->input('q'),
            'sort' => $sort,
        ]);
    }

    public function article($slug)
    {
        $article = Article::where('slug', $slug)->first();
        if (! $article) {
            // Slug lama (judul artikel pernah diubah) -> 301 ke URL sekarang; slug tak dikenal -> 404.
            $moved = SlugRedirect::resolve(Article::class, $slug);
            abort_if(! $moved, 404);

            return redirect()->route('article.slug', $moved->slug, 301);
        }
        if ($article->slug !== $slug) {
            return redirect()->route('article.slug', $article->slug, 301);
        }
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

        seo()->forArticle($article);

        return view('guest.article-show', compact(['article', 'related']));
    }

    public function portofolios()
    {
        $portofolios = Portofolio::orderBy('created_at', 'desc')->paginate(12);

        seo()->paginate($portofolios->currentPage());

        return view('list_portofolio', compact('portofolios'));
    }

    public function portofolio($slug)
    {
        $portofolio = Portofolio::where('slug', $slug)->first();
        if (! $portofolio) {
            $moved = SlugRedirect::resolve(Portofolio::class, $slug);
            abort_if(! $moved, 404);

            return redirect()->route('portofolio.slug', $moved->slug, 301);
        }
        if ($portofolio->slug !== $slug) {
            return redirect()->route('portofolio.slug', $portofolio->slug, 301);
        }

        seo()->forPortofolio($portofolio);

        return view('show_portofolio', compact('portofolio'));
    }

    public function gallery()
    {
        $gallery = Portofolio::orderBy('created_at', 'desc')->paginate(12);

        seo()->paginate($gallery->currentPage());

        return view('guest.gallery', compact('gallery'));
    }
}
