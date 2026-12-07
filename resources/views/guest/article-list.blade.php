@extends('layouts.front.main')
@php
    // Meta Pixel: Search event untuk browsing artikel
    $metaPixelEvent = 'Search';
    $metaPixelData = [
        'page_type' => 'article_list',
        'search_string' => $search ?? 'Articles',
        'content_category' => $activeTag ?? 'All Articles',
    ];
@endphp
@section('content')
    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">
                <!-- <h1 class="mb-2 mb-lg-0">Starter Page</h1> -->
                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li class="current">Articles</li>
                    </ol>
                </nav>
            </div>
        </div>
        <!-- End Page Title -->

        <!-- Starter Section Section -->
        <section id="starter-section" class="starter-section section">

            <!-- Section Title -->
            <div class="container section-title" data-aos="fade-up">
                <h1>Artikel</h1>
                <form class="row g-2 align-items-center mt-3" method="get" action="{{ route('page.articles') }}">
                    <div class="col-md-4">
                        <input type="text" name="q" value="{{ $search }}" placeholder="Cari judul atau isi..." class="form-control">
                    </div>
                    <div class="col-md-3">
                        <select name="sort" class="form-select" onchange="this.form.submit()">
                            <option value="newest" @selected($sort==='newest')>Terbaru</option>
                            <option value="oldest" @selected($sort==='oldest')>Terlama</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <select name="tag" class="form-select" onchange="this.form.submit()">
                            <option value="">Semua Tag</option>
                            @foreach($tags as $tag)
                                <option value="{{ $tag->name }}" @selected($activeTag===$tag->name)>{{ $tag->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2 d-flex gap-2">
                        <button class="btn btn-primary w-100" type="submit">Filter</button>
                        <a href="{{ route('page.articles') }}" class="btn btn-outline-secondary" title="Reset">Reset</a>
                    </div>
                </form>
                @if($search || $activeTag)
                    <div class="mt-2 small text-muted">Menampilkan hasil @if($search) pencarian "{{ $search }}" @endif @if($activeTag) dengan tag "{{ $activeTag }}" @endif.</div>
                @endif
            </div>
            <!-- End Section Title -->

            <div class="container" data-aos="fade-up">

                <div class="row">
                    @forelse ($articles as $article)
                        <div class="col-12 col-md-6 col-lg-4 mb-5">
                            <div class="d-flex flex-column gap-2 justify-content-between position-relative h-100">
                                  <img src="{{ $article->image_url }}"
                                      alt="{{ $article->title }}"
                                      class="img-fluid rounded object-fit-cover"
                                      style="max-height:220px"
                                      loading="lazy"
                                      onerror="this.onerror=null;this.src='https://via.placeholder.com/600x400?text=Artikel';">
                                <small class="text-secondary mt-2">{{ $article->created_at?->translatedFormat('d F Y') }}</small>
                                <h4 class="h5 mb-1">{{ $article->title }}</h4>
                                <div class="small text-muted" style="min-height:60px">{!! \Illuminate\Support\Str::limit(strip_tags($article->content), 120) !!}</div>
                                <div class="d-flex flex-wrap gap-1 mt-2">
                                    @foreach($article->tags as $t)
                                        <a href="{{ route('page.articles', array_merge(request()->except('page'), ['tag'=>$t->name])) }}" class="badge text-bg-dark text-decoration-none">#{{ $t->name }}</a>
                                    @endforeach
                                </div>
                                <a href="{{ route('article.slug', $article->slug) }}" class="stretched-link" aria-label="Baca {{ $article->title }}"></a>
                            </div>
                        </div>
                    @empty
                        <div class="col-12">
                            <div class="alert alert-warning">Tidak ada artikel ditemukan.</div>
                        </div>
                    @endforelse
                </div>
                <!-- paginate -->
                {{ $articles->links('pagination::bootstrap-5') }}
            </div>

        </section>
        <!-- /Starter Section Section -->

    </main>
@endsection
