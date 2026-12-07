<?php

namespace App\Support\Seo;

use App\Models\Article;
use App\Models\Category;
use App\Models\Portofolio;
use App\Models\Program;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * Perakit meta SEO satu halaman: title, description, canonical, robots, Open Graph,
 * Twitter Card, dan JSON-LD. Satu instance per request (lihat helper seo()).
 *
 * Alur: controller memanggil forProgram()/forArticle()/dst. (atau halaman statis
 * memakai config/seo.php 'pages'), lalu layouts.front.seo membaca data() dan
 * mencetak tag-nya. Nilai yang tidak diisi jatuh ke bawaan di config/seo.php.
 */
class SeoManager
{
    /** Parameter query yang hanya menyaring/mengurutkan daftar: URL kanonik membuangnya. */
    public const FILTER_PARAMS = ['q', 'sort', 'price_min', 'price_max', 'tag'];

    private ?string $title = null;

    private bool $suffix = true;

    private ?string $description = null;

    private ?string $keywords = null;

    private ?string $canonical = null;

    /** @var array{url: string, width: ?int, height: ?int, alt: ?string}|null */
    private ?array $image = null;

    private string $type = 'website';

    private bool $noindex = false;

    private int $page = 1;

    /** @var array<int, array{name: string, url: string}> */
    private array $breadcrumbs = [];

    /** @var array<int, array<string, mixed>> */
    private array $schemas = [];

    /** @var array{published?: string, modified?: string} */
    private array $article = [];

    // ---- pengaturan manual ---------------------------------------------------

    public function title(string $title, bool $suffix = true): static
    {
        $this->title = trim($title);
        $this->suffix = $suffix;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description === null ? null : $this->excerpt($description, (int) config('seo.description_max', 160));

        return $this;
    }

    public function keywords(?string $keywords): static
    {
        $this->keywords = filled($keywords) ? trim($keywords) : null;

        return $this;
    }

    /** Path ("/programs") atau URL penuh. Tanpa pemanggilan ini, kanonik diturunkan dari request. */
    public function canonical(?string $pathOrUrl): static
    {
        $this->canonical = $pathOrUrl === null ? null : $this->absolute($pathOrUrl);

        return $this;
    }

    /** Path relatif terhadap public/ ("image/article/x.jpg") atau URL penuh. */
    public function image(?string $pathOrUrl, ?string $alt = null): static
    {
        if (blank($pathOrUrl)) {
            return $this;
        }

        $width = $height = null;
        if (! preg_match('#^https?://#i', $pathOrUrl)) {
            $file = public_path(ltrim($pathOrUrl, '/'));
            if (! is_file($file)) {
                return $this; // berkas hilang: biarkan bawaan situs yang dipakai
            }
            $size = @getimagesize($file);
            if (is_array($size)) {
                [$width, $height] = $size;
            }
        }

        $this->image = [
            'url' => $this->absolute($pathOrUrl),
            'width' => $width,
            'height' => $height,
            'alt' => $alt,
        ];

        return $this;
    }

    public function type(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function noindex(bool $noindex = true): static
    {
        $this->noindex = $noindex;

        return $this;
    }

    /**
     * Halaman ke-N dari daftar: judul diberi "Halaman N" dan kanonik membawa ?page=N.
     *
     * Bila diberi paginator, nomor halaman di luar jangkauan (?page=999 padahal hanya 2 halaman)
     * dijawab 404: tanpa ini halaman kosong itu 200 + index (soft-404) dan paginator terus menautkan
     * ke halaman sebelumnya, sehingga crawler punya ruang URL tak terbatas. Total 0 dengan page=1
     * tetap 200 (lastPage() minimal 1); ?page=abc/0/-1 sudah dipetakan Laravel ke halaman 1.
     */
    public function paginate(LengthAwarePaginator|int $page): static
    {
        if ($page instanceof LengthAwarePaginator) {
            abort_if($page->currentPage() > $page->lastPage(), 404);
            $page = $page->currentPage();
        }

        $this->page = max(1, $page);

        return $this;
    }

    /**
     * @param  array<int, array{name: string, url: string}>  $items  tanpa "Beranda" (ditambah otomatis)
     */
    public function breadcrumbs(array $items): static
    {
        $this->breadcrumbs = array_merge(
            [['name' => 'Beranda', 'url' => $this->absolute('/')]],
            array_map(fn (array $i) => ['name' => $i['name'], 'url' => $this->absolute($i['url'])], $items),
        );

        return $this;
    }

    /** @param array<string, mixed> $node simpul schema.org tanpa @context */
    public function schema(array $node): static
    {
        $this->schemas[] = $node;

        return $this;
    }

    /**
     * FAQPage dari pasangan tanya-jawab yang SAMA dengan teks yang tampil di halaman.
     *
     * @param  array<int, array{q: string, a: string}>  $items
     */
    public function faq(array $items): static
    {
        $items = array_values(array_filter($items, fn ($i) => filled($i['q'] ?? null) && filled($i['a'] ?? null)));
        if ($items === []) {
            return $this;
        }

        return $this->schema([
            '@type' => 'FAQPage',
            'mainEntity' => array_map(fn (array $i) => [
                '@type' => 'Question',
                'name' => $this->plain($i['q']),
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $this->plain($i['a'])],
            ], $items),
        ]);
    }

    // ---- per jenis konten ----------------------------------------------------

    /** Meta program; judul/deskripsi kosong dibuat otomatis dari judul + ringkasan isi (BL-9). */
    public function forProgram(Program $program): static
    {
        $url = '/program/'.$program->slug;

        $this->title(filled($program->meta_title) ? $program->meta_title : (string) $program->title, ! filled($program->meta_title))
            ->description(filled($program->meta_description)
                ? $program->meta_description
                : $this->fallbackDescription($program->content, 'Program '.$program->title.' dari Trilogika Edutama: pelatihan dan sertifikasi kompetensi. Lihat jadwal, kurikulum, dan daftar online.'))
            ->keywords($program->meta_keywords)
            ->canonical($url)
            ->type('website')
            ->image($program->image ? 'image/program/'.$program->image : null, $this->altOf($program))
            ->breadcrumbs([
                ['name' => 'Program', 'url' => '/programs'],
                ['name' => (string) $program->title, 'url' => $url],
            ]);

        // Program nonaktif tetap bisa dibuka (tautan pendaftar lama) tetapi tidak boleh diindeks dan tidak
        // diumumkan sebagai Course yang bisa diikuti; sitemap pun hanya memuat program aktif.
        if ($program->status === 'active') {
            $this->schema(SchemaBuilder::course($program, $this));
        } else {
            $this->noindex();
        }

        return $this;
    }

    public function forArticle(Article $article): static
    {
        $url = '/article/'.$article->slug;

        $this->title(filled($article->meta_title) ? $article->meta_title : (string) $article->title, ! filled($article->meta_title))
            ->description(filled($article->meta_description)
                ? $article->meta_description
                : $this->fallbackDescription($article->content, 'Artikel dari Trilogika Edutama: '.$article->title.'.'))
            ->canonical($url)
            ->type('article')
            ->image($article->image ? 'image/article/'.$article->image : null, $this->altOf($article))
            ->breadcrumbs([
                ['name' => 'Artikel', 'url' => '/articles'],
                ['name' => (string) $article->title, 'url' => $url],
            ]);

        $this->article = array_filter([
            'published' => $article->created_at?->toIso8601String(),
            'modified' => $article->updated_at?->toIso8601String(),
        ]);

        $this->schema(SchemaBuilder::article($article, $this));

        return $this;
    }

    public function forPortofolio(Portofolio $portofolio): static
    {
        $url = '/portofolio/'.$portofolio->slug;

        $this->title(filled($portofolio->meta_title) ? $portofolio->meta_title : (string) $portofolio->title, ! filled($portofolio->meta_title))
            ->description(filled($portofolio->meta_description)
                ? $portofolio->meta_description
                : $this->fallbackDescription($portofolio->content, 'Portofolio kegiatan Trilogika Edutama: '.$portofolio->title.'.'))
            ->canonical($url)
            ->type('article')
            ->image($portofolio->image ? 'image/portofolio/'.$portofolio->image : null, $this->altOf($portofolio))
            ->breadcrumbs([
                ['name' => 'Portofolio', 'url' => '/gallery'],
                ['name' => (string) $portofolio->title, 'url' => $url],
            ]);

        $this->article = array_filter([
            'published' => $portofolio->created_at?->toIso8601String(),
            'modified' => $portofolio->updated_at?->toIso8601String(),
        ]);

        return $this;
    }

    /** Halaman kategori program (induk atau subkategori). */
    public function forCategory(Category $category, ?Category $parent = null): static
    {
        $url = '/category-program/'.$category->slug;
        $crumbs = [['name' => 'Program', 'url' => '/programs']];
        if ($parent && $parent->isNot($category)) {
            $crumbs[] = ['name' => (string) $parent->name, 'url' => '/category-program/'.$parent->slug];
        }
        $crumbs[] = ['name' => (string) $category->name, 'url' => $url];

        $this->title(filled($category->meta_title) ? $category->meta_title : 'Program '.$category->name, ! filled($category->meta_title))
            ->description(filled($category->meta_description)
                ? $category->meta_description
                : 'Program '.$category->name.' dari Trilogika Edutama lengkap dengan harga dan jadwal terbaru. Pilih program dan daftar online.')
            ->canonical($url)
            ->breadcrumbs($crumbs);

        return $this;
    }

    // ---- hasil akhir ---------------------------------------------------------

    /**
     * Nilai final yang dicetak layouts.front.seo.
     *
     * @return array<string, mixed>
     */
    public function data(Request $request): array
    {
        // Kunci nama route berisi titik ("page.home"): jangan dicari lewat notasi titik config().
        $pages = (array) config('seo.pages', []);
        $page = (array) ($pages[$request->route()?->getName() ?? ''] ?? []);
        $site = (string) config('seo.site_name');

        // Varian hasil pencarian/filter/urutan memakai kanonik halaman dasar (tanpa query dan tanpa nomor halaman).
        $filtered = collect(self::FILTER_PARAMS)->contains(fn (string $key) => $request->filled($key));
        $pageNumber = $filtered ? 1 : $this->page;

        $title = $this->title ?? ($page['title'] ?? (string) config('seo.default_title'));
        $suffix = $this->title !== null ? $this->suffix : (bool) ($page['suffix'] ?? true);
        if ($pageNumber > 1) {
            $title .= ' - Halaman '.$pageNumber;
        }
        if ($suffix) {
            $full = $title.config('seo.title_separator').$site;
            $title = mb_strlen($full) <= (int) config('seo.title_max_with_suffix', 70) ? $full : $title;
        }

        $description = $this->description
            ?? (isset($page['description']) ? $this->excerpt($page['description'], (int) config('seo.description_max', 160)) : null)
            ?? $this->excerpt((string) config('seo.default_description'), (int) config('seo.description_max', 160));

        $canonical = $this->canonical ?? $this->canonicalFromRequest($request);
        if ($pageNumber > 1) {
            $canonical .= (str_contains($canonical, '?') ? '&' : '?').'page='.$pageNumber;
        }

        $noindex = $this->noindex || ! config('seo.allow_indexing');

        $image = $this->image ?? [
            'url' => $this->absolute((string) config('seo.default_image')),
            'width' => (int) config('seo.default_image_width'),
            'height' => (int) config('seo.default_image_height'),
            'alt' => $site,
        ];
        $image['alt'] = $image['alt'] ?: $title;

        return [
            'title' => $title,
            'description' => $description,
            'keywords' => $this->keywords,
            'canonical' => $canonical,
            'robots' => $noindex
                ? 'noindex, nofollow'
                : 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1',
            'noindex' => $noindex,
            'og_type' => $this->type,
            'image' => $image,
            'site_name' => $site,
            'article' => $this->article,
            'twitter_site' => config('seo.twitter_site') ? '@'.ltrim((string) config('seo.twitter_site'), '@') : null,
            'schemas' => $this->graph($request),
        ];
    }

    /**
     * Simpul JSON-LD halaman ini (kosong bila tidak ada data terstruktur).
     *
     * @return array<int, array<string, mixed>>
     */
    private function graph(Request $request): array
    {
        $nodes = $this->schemas;

        if ($request->route()?->getName() === 'page.home') {
            array_unshift($nodes, SchemaBuilder::organization($this, full: true));
        }

        if (count($this->breadcrumbs) > 1) {
            $nodes[] = SchemaBuilder::breadcrumbs($this->breadcrumbs);
        }

        return $nodes;
    }

    // ---- util ----------------------------------------------------------------

    /** Domain kanonik tanpa garis miring akhir. */
    public function baseUrl(): string
    {
        $configured = (string) config('seo.base_url');
        if ($configured === '') {
            $configured = (string) config('app.url');
        }

        $isLocal = $configured === '' || (bool) preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#i', rtrim($configured, '/'));

        return rtrim($isLocal ? request()->getSchemeAndHttpHost() : $configured, '/');
    }

    /** Ubah path relatif menjadi URL penuh di domain kanonik. */
    public function absolute(string $pathOrUrl): string
    {
        if (preg_match('#^https?://#i', $pathOrUrl)) {
            return $pathOrUrl;
        }

        return $this->baseUrl().'/'.ltrim($pathOrUrl, '/');
    }

    /** Teks polos dari HTML: tag dibuang, entitas didekode, spasi dirapatkan. */
    public function plain(?string $html): string
    {
        $text = preg_replace('#</(p|div|li|ul|ol|h[1-6]|tr|td|th|blockquote|section|article)>|<br\s*/?>#i', ' ', (string) $html);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Potong di batas kata dengan elipsis. */
    public function excerpt(?string $html, int $max): string
    {
        $text = $this->plain($html);
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > $max * 0.6) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " ,.;:-\u{2013}\u{2014}").'…';
    }

    private function fallbackDescription(?string $html, string $default): string
    {
        $text = $this->excerpt($html, (int) config('seo.description_max', 160));

        return $text !== '' ? $text : $default;
    }

    private function altOf(object $model): string
    {
        return filled($model->image_alt ?? null) ? (string) $model->image_alt : (string) ($model->title ?? '');
    }

    /** Kanonik bawaan: path tanpa query; hanya ?page tidak dipakai di sini (lihat paginate()). */
    private function canonicalFromRequest(Request $request): string
    {
        $path = '/'.ltrim($request->getPathInfo(), '/');

        return $this->absolute(Str::startsWith($path, '//') ? '/' : $path);
    }
}
