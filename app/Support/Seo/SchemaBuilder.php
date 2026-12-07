<?php

namespace App\Support\Seo;

use App\Models\Article;
use App\Models\Program;

/**
 * Simpul JSON-LD (schema.org) untuk SeoManager. Semua nilai berasal dari data yang
 * juga tampil di halaman; tidak ada klaim yang dikarang (rating, ulasan, dsb. tidak dibuat).
 */
class SchemaBuilder
{
    /**
     * Organization lembaga. $full = true (beranda) memuat kontak & alamat lengkap;
     * versi ringkas dipakai sebagai provider/publisher di simpul lain.
     *
     * @return array<string, mixed>
     */
    public static function organization(SeoManager $seo, bool $full = false): array
    {
        $org = config('seo.organization');

        $node = [
            '@type' => ['Organization', 'EducationalOrganization'],
            '@id' => $seo->absolute('/').'#organization',
            'name' => $org['name'],
            'url' => $seo->absolute('/'),
            'logo' => [
                '@type' => 'ImageObject',
                'url' => $seo->absolute($org['logo']),
            ],
            'sameAs' => array_values($org['same_as'] ?? []),
        ];

        if ($full) {
            $address = $org['address'] ?? [];
            $node['email'] = $org['email'];
            $node['telephone'] = '+'.ltrim((string) config('contact.phone'), '+');
            $node['address'] = [
                '@type' => 'PostalAddress',
                'streetAddress' => $address['street'] ?? null,
                'addressLocality' => $address['locality'] ?? null,
                'addressRegion' => $address['region'] ?? null,
                'postalCode' => $address['postal_code'] ?? null,
                'addressCountry' => $address['country'] ?? 'ID',
            ];
            $node['contactPoint'] = [[
                '@type' => 'ContactPoint',
                'contactType' => 'customer service',
                'telephone' => '+'.ltrim((string) config('contact.whatsapp'), '+'),
                'availableLanguage' => ['id'],
            ]];
        }

        return $node;
    }

    /**
     * Course per program: nama, deskripsi, penyelenggara, harga, dan jadwal yang masih terbuka.
     *
     * @return array<string, mixed>
     */
    public static function course(Program $program, SeoManager $seo): array
    {
        $url = $seo->absolute('/program/'.$program->slug);
        $description = $seo->excerpt(
            filled($program->meta_description) ? $program->meta_description : $program->content,
            300,
        );

        $node = [
            '@type' => 'Course',
            '@id' => $url.'#course',
            'name' => (string) $program->title,
            'description' => $description !== '' ? $description : 'Program '.$program->title.' dari Trilogika Edutama.',
            'url' => $url,
            'inLanguage' => 'id',
            'provider' => self::organization($seo),
        ];

        if ($program->image && is_file(public_path('image/program/'.$program->image))) {
            $node['image'] = $seo->absolute('image/program/'.$program->image);
        }

        if (! $program->hasUnsetPrice()) {
            $node['offers'] = [
                '@type' => 'Offer',
                'price' => (float) $program->harga,
                'priceCurrency' => 'IDR',
                'category' => $program->isFree() ? 'Free' : 'Paid',
                'availability' => $program->status === 'active'
                    ? 'https://schema.org/InStock'
                    : 'https://schema.org/Discontinued',
                'url' => $url,
            ];
        }

        // Hanya jadwal yang sudah dimuat controller (activeSchedules): tidak memicu query tambahan.
        if ($program->relationLoaded('activeSchedules')) {
            $mode = [
                'online' => 'Online',
                'offline' => 'Onsite',
                'hybrid' => 'Blended',
            ][$program->tipe_pelaksanaan ?? 'online'] ?? 'Online';

            $instances = $program->activeSchedules
                ->filter(fn ($s) => $s->start_time !== null && $s->isOpenForRegistration())
                ->sortBy('start_time')
                ->map(fn ($s) => array_filter([
                    '@type' => 'CourseInstance',
                    'courseMode' => $mode,
                    'startDate' => $s->start_time->toIso8601String(),
                    'endDate' => $s->end_time?->toIso8601String(),
                ]))
                ->values()
                ->all();

            if ($instances !== []) {
                $node['hasCourseInstance'] = $instances;
            }
        }

        return $node;
    }

    /** @return array<string, mixed> */
    public static function article(Article $article, SeoManager $seo): array
    {
        $url = $seo->absolute('/article/'.$article->slug);
        $description = $seo->excerpt(filled($article->meta_description) ? $article->meta_description : $article->content, 300);

        $node = [
            '@type' => 'Article',
            '@id' => $url.'#article',
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
            'headline' => mb_substr((string) $article->title, 0, 110),
            'inLanguage' => 'id',
            'datePublished' => $article->created_at?->toIso8601String(),
            'dateModified' => ($article->updated_at ?? $article->created_at)?->toIso8601String(),
            'author' => self::organization($seo),
            'publisher' => self::organization($seo),
        ];

        if ($description !== '') {
            $node['description'] = $description;
        }

        if ($article->image && is_file(public_path('image/article/'.$article->image))) {
            $node['image'] = [$seo->absolute('image/article/'.$article->image)];
        }

        return array_filter($node, fn ($v) => $v !== null);
    }

    /**
     * @param  array<int, array{name: string, url: string}>  $items  sudah termasuk "Beranda"
     * @return array<string, mixed>
     */
    public static function breadcrumbs(array $items): array
    {
        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn (array $item, int $i) => [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $item['name'],
                'item' => $item['url'],
            ], $items, array_keys($items)),
        ];
    }

    /** Cetak @graph JSON-LD yang aman ditanam di <script> (tanda < > & di-escape). */
    public static function toJson(array $nodes): string
    {
        return (string) json_encode(
            ['@context' => 'https://schema.org', '@graph' => array_values($nodes)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP,
        );
    }
}
