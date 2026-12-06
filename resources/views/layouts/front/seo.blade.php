{{--
    Meta SEO halaman publik: title, description, canonical, robots, Open Graph, Twitter Card, JSON-LD.
    Semua nilai dirakit App\Support\Seo\SeoManager (helper seo()); controller/view mengisinya,
    halaman statis memakai config/seo.php 'pages'. Jangan menulis <title> atau meta description
    di tempat lain.
--}}
@php($meta = seo()->data(request()))
<title>{{ $meta['title'] }}</title>
<meta name="description" content="{{ $meta['description'] }}">
@if (filled($meta['keywords']))
    <meta name="keywords" content="{{ $meta['keywords'] }}">
@endif
<meta name="robots" content="{{ $meta['robots'] }}">
<link rel="canonical" href="{{ $meta['canonical'] }}">

{{-- Open Graph (WhatsApp, Facebook, LinkedIn) --}}
<meta property="og:locale" content="id_ID">
<meta property="og:site_name" content="{{ $meta['site_name'] }}">
<meta property="og:type" content="{{ $meta['og_type'] }}">
<meta property="og:title" content="{{ $meta['title'] }}">
<meta property="og:description" content="{{ $meta['description'] }}">
<meta property="og:url" content="{{ $meta['canonical'] }}">
<meta property="og:image" content="{{ $meta['image']['url'] }}">
@if ($meta['image']['width'] && $meta['image']['height'])
    <meta property="og:image:width" content="{{ $meta['image']['width'] }}">
    <meta property="og:image:height" content="{{ $meta['image']['height'] }}">
@endif
<meta property="og:image:alt" content="{{ $meta['image']['alt'] }}">
@if ($meta['og_type'] === 'article')
    @isset($meta['article']['published'])
        <meta property="article:published_time" content="{{ $meta['article']['published'] }}">
    @endisset
    @isset($meta['article']['modified'])
        <meta property="article:modified_time" content="{{ $meta['article']['modified'] }}">
    @endisset
@endif

{{-- Twitter / X Card --}}
<meta name="twitter:card" content="summary_large_image">
@if ($meta['twitter_site'])
    <meta name="twitter:site" content="{{ $meta['twitter_site'] }}">
@endif
<meta name="twitter:title" content="{{ $meta['title'] }}">
<meta name="twitter:description" content="{{ $meta['description'] }}">
<meta name="twitter:image" content="{{ $meta['image']['url'] }}">
<meta name="twitter:image:alt" content="{{ $meta['image']['alt'] }}">

{{-- Data terstruktur (JSON-LD); tidak dicetak di halaman noindex --}}
@if (! $meta['noindex'] && $meta['schemas'] !== [])
    <script type="application/ld+json">{!! \App\Support\Seo\SchemaBuilder::toJson($meta['schemas']) !!}</script>
@endif
