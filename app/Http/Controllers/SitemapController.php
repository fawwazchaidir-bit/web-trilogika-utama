<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Category;
use App\Models\Portofolio;
use App\Models\Program;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/**
 * /sitemap.xml dinamis: halaman statis + program aktif + kategori yang punya program
 * + artikel + portofolio. Hanya URL kanonik yang boleh diindeks (tanpa query, tanpa halaman
 * transaksional). Di-cache singkat agar crawler tidak membebani database.
 */
class SitemapController extends Controller
{
    /** Cache singkat: konten baru muncul di sitemap paling lambat sekian detik. */
    public const CACHE_SECONDS = 600;

    /**
     * Halaman statis publik yang boleh diindeks (nama route). Setiap rute GET publik tanpa parameter
     * dan tanpa middleware noindex/auth wajib ada di sini; dijaga tests/Feature/Seo/SitemapCoverageTest.
     * Halaman yang belum ditautkan dari menu (mis. /visi-misi) tetap perlu masuk agar crawler menemukannya.
     */
    private const STATIC_ROUTES = [
        'page.home',
        'page.programs',
        'page.articles',
        'page.gallery',
        'page.list.portofolio',
        'page.kelas-alumni',
        'page.kerja-sama',
        'page.profil-lembaga',
        'page.history',
        'page.profil-pimpinan',
        'page.visi-misi',
        'page.contact',
        'page.how.to.register',
        'page.how.to.pay',
        'page.privacy_policy',
    ];

    public function index()
    {
        if (! config('seo.allow_indexing')) {
            abort(404);
        }

        $xml = Cache::remember('seo.sitemap.'.seo()->baseUrl(), self::CACHE_SECONDS, fn () => $this->build());

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function build(): string
    {
        $urls = [];

        foreach (self::STATIC_ROUTES as $name) {
            $urls[] = ['loc' => seo()->absolute(route($name, [], false))];
        }

        // Kategori hanya bila ada program aktif di dalamnya (induk: lewat anak-anaknya).
        $activeCategoryIds = Program::where('status', 'active')->whereNotNull('category_id')->distinct()->pluck('category_id');
        $categories = Category::whereIn('id', $activeCategoryIds)->orWhereIn('id', function ($q) use ($activeCategoryIds) {
            $q->select('parent_id')->from('categories')->whereIn('id', $activeCategoryIds)->whereNotNull('parent_id');
        })->orderBy('id')->get(['slug', 'updated_at']);
        foreach ($categories as $category) {
            $urls[] = ['loc' => seo()->absolute(route('page.category.program', $category->slug, false)), 'lastmod' => $category->updated_at];
        }

        foreach (Program::where('status', 'active')->orderBy('id')->get(['slug', 'updated_at']) as $program) {
            $urls[] = ['loc' => seo()->absolute(route('program.slug', $program->slug, false)), 'lastmod' => $program->updated_at];
        }

        foreach (Article::orderBy('id')->get(['slug', 'updated_at']) as $article) {
            $urls[] = ['loc' => seo()->absolute(route('article.slug', $article->slug, false)), 'lastmod' => $article->updated_at];
        }

        foreach (Portofolio::orderBy('id')->get(['slug', 'updated_at']) as $portofolio) {
            $urls[] = ['loc' => seo()->absolute(route('portofolio.slug', $portofolio->slug, false)), 'lastmod' => $portofolio->updated_at];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($urls as $url) {
            $xml .= '  <url><loc>'.htmlspecialchars($url['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>';
            if (! empty($url['lastmod'])) {
                $xml .= '<lastmod>'.$url['lastmod']->toIso8601String().'</lastmod>';
            }
            $xml .= "</url>\n";
        }

        return $xml.'</urlset>'."\n";
    }
}
