<?php

use App\Http\Middleware\NoIndex;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Penjaga drift: setiap halaman publik yang boleh diindeks harus ada di sitemap, dan sebaliknya
 * sitemap tidak boleh memuat halaman yang noindex/error. Rute publik baru yang lupa didaftarkan
 * (seperti /visi-misi dulu) membuat tes ini merah.
 */
beforeEach(function () {
    Cache::flush();
    config(['seo.base_url' => 'https://trilogikaedutama.id', 'seo.allow_indexing' => true]);
});

/** Rute GET publik: tanpa auth/role dan tanpa middleware noindex, di luar infrastruktur. */
function ruteGetPublik(): array
{
    $router = app('router');
    $hasil = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }

        $uri = ltrim($route->uri(), '/');
        if (preg_match('#^(api/|admin|alumni|_debugbar|_ignition|sanctum/|storage/|up$)#', $uri)) {
            continue;
        }

        $mw = array_map(fn ($m) => is_string($m) ? Str::before($m, ':') : '', $router->gatherRouteMiddleware($route));
        $privat = in_array(NoIndex::class, $mw, true)
            || (bool) array_filter($mw, fn ($m) => $m !== '' && class_exists($m) && is_subclass_of($m, AuthenticatesRequests::class))
            || (bool) array_filter($mw, fn ($m) => str_contains($m, 'RoleMiddleware') || str_contains($m, 'EnsureEmailIsVerified'));
        if ($privat) {
            continue;
        }

        $hasil[$uri] = $route->getName();
    }

    ksort($hasil);

    return $hasil;
}

test('setiap rute GET publik tanpa parameter ada di sitemap', function () {
    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();
    preg_match_all('#<loc>(.*?)</loc>#', $xml, $m);
    $lokasi = array_map(fn ($u) => parse_url($u, PHP_URL_PATH) ?: '/', $m[1]);

    // Bukan halaman untuk diindeks: berkas infrastruktur SEO itu sendiri.
    $dikecualikan = ['sitemap.xml', 'robots.txt'];

    $hilang = [];
    foreach (ruteGetPublik() as $uri => $nama) {
        if (str_contains($uri, '{') || in_array($uri, $dikecualikan, true)) {
            continue;
        }
        if (! in_array('/'.ltrim($uri, '/'), $lokasi, true)) {
            $hilang[] = '/'.ltrim($uri, '/').' ['.$nama.']';
        }
    }

    expect($hilang)->toBe([], 'rute publik belum ada di SitemapController::STATIC_ROUTES');
});

test('rute publik ber-parameter hanya jenis konten yang dikenal sitemap', function () {
    // Menambah rute publik berslug baru harus sekaligus memutuskan: masuk sitemap (SitemapController::build) atau noindex.
    $berparameter = collect(ruteGetPublik())->keys()->filter(fn ($u) => str_contains($u, '{'))->values()->all();

    expect($berparameter)->toBe([
        'article/{slug}',
        'category-program/{category}',
        'portofolio/{slug}',
        'program/{slug}',
    ]);
});

test('semua URL di sitemap menjawab 200 tanpa noindex', function () {
    Schema::disableForeignKeyConstraints();
    \App\Models\Program::create(['title' => 'Prog Aktif', 'content' => 'x', 'image' => 'x.jpg', 'status' => 'active', 'slug' => 'prog-aktif', 'link' => 'prog-aktif', 'harga' => 1]);
    \App\Models\Article::create(['title' => 'Art', 'content' => 'x', 'image' => 'a.jpg']);
    \App\Models\Portofolio::create(['title' => 'Por', 'content' => 'x', 'image' => 'p.jpg']);

    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();
    preg_match_all('#<loc>(.*?)</loc>#', $xml, $m);

    expect(count($m[1]))->toBeGreaterThan(14);
    foreach ($m[1] as $url) {
        $res = $this->get(parse_url($url, PHP_URL_PATH) ?: '/')->assertOk();
        expect($res->headers->has('X-Robots-Tag'))->toBeFalse($url);
        expect(str_contains($res->getContent(), 'content="noindex'))->toBeFalse($url);
    }
});

test('/visi-misi ada di sitemap', function () {
    $this->get('/sitemap.xml')->assertOk()->assertSee('<loc>https://trilogikaedutama.id/visi-misi</loc>', false);
});
