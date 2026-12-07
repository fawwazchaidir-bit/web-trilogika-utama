@extends('layouts.front.main')
@php
    // Meta Pixel: Search event untuk halaman kategori/browsing program
    $metaPixelEvent = 'Search';
    $metaPixelData = [
        'page_type' => 'category',
        'content_category' => $parent->name ?? ($child->name ?? 'All Programs'),
        'search_string' => $parent->name ?? ($child->name ?? 'All Programs'),
    ];
@endphp
@section('content')

<style>
/* Card Image Wrapper */
.card-img-wrapper {
    /* aspect-ratio: 16 / 9; */
    aspect-ratio: 1 / 1;
    height: auto;
    overflow: hidden;
}

.card-img-wrapper img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    transition: transform 0.3s ease;
}

.card:hover .card-img-wrapper img {
    transform: scale(1.05);
}

/* Judul max 2 baris */
.card-title,
.card-body h6 {
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    min-height: 2.8em;
}

/* Dorong tombol ke bawah */
.card-body {
    display: flex;
    flex-direction: column;
}

.card-body a.btn {
    margin-top: auto;
}

/* Search & Filter Styles - Compact Inline */
.search-filter-bar {
    background: #fff;
    border: 1px solid #e9ecef;
    border-radius: 8px;
    padding: 0.75rem 1rem;
    margin-bottom: 1.25rem;
    box-shadow: 0 1px 4px rgba(0,0,0,0.04);
}

.search-filter-bar .form-control,
.search-filter-bar .form-select {
    border-radius: 6px;
    border: 1px solid #dee2e6;
    padding: 0.5rem 0.75rem;
    font-size: 0.9rem;
    height: 38px;
}

.search-filter-bar .form-control:focus,
.search-filter-bar .form-select:focus {
    border-color: var(--accent-color, #8C1007);
    box-shadow: 0 0 0 2px rgba(140, 16, 7, 0.1);
}

.search-filter-bar .input-group-text {
    background: #fff;
    border-color: #dee2e6;
    color: #6c757d;
}

.search-filter-bar .btn-filter {
    background: var(--accent-color, #8C1007);
    border: none;
    border-radius: 6px;
    padding: 0.5rem 1rem;
    color: #fff;
    font-weight: 500;
    font-size: 0.9rem;
    height: 38px;
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
}

.search-filter-bar .btn-filter:hover {
    background: var(--accent-color-2, #430602);
}

.search-filter-bar .btn-reset {
    background: #6c757d;
    border: none;
    border-radius: 6px;
    padding: 0.5rem 0.75rem;
    color: #fff;
    height: 38px;
    display: inline-flex;
    align-items: center;
}

.search-filter-bar .btn-reset:hover {
    background: #5a6268;
}

/* Results Info - Compact */
.results-info {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 1rem;
    font-size: 0.9rem;
    color: #6c757d;
}

.results-info strong {
    color: var(--accent-color, #8C1007);
}

/* Program Card Enhancement */
.program-card {
    border: none;
    border-radius: 10px;
    overflow: hidden;
    transition: all 0.3s ease;
    box-shadow: 0 2px 10px rgba(0,0,0,0.06);
    cursor: pointer;
}

.program-card .card-title {
    font-size: 0.8rem;
    line-height: 1.4;
    display: -webkit-box;
    -webkit-line-clamp: 3; /* tampil max 2 baris */
    -webkit-box-orient: vertical;
    overflow: hidden;

    min-height: calc(1.4em * 3); /* paksa tinggi sama */
}

.program-card-link {
    text-decoration: none;
    color: inherit;
    display: block;
}

.program-card-link:hover {
    text-decoration: none;
    color: inherit;
}

.program-card-link:focus-visible .program-card {
    outline: 2px solid #8C1007;
    outline-offset: 4px;
}

.program-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 6px 20px rgba(0,0,0,0.12);
}

.program-card .card-body {
    padding: 1rem;
}

.program-card .price-tag {
    color: var(--accent-color, #8C1007);
    font-weight: 700;
    font-size: 1rem;
    margin-bottom: 0.4rem;
}

/* Empty State */
.empty-state {
    text-align: center;
    padding: 3rem 2rem;
    background: #f8f9fa;
    border-radius: 10px;
}

.empty-state i {
    font-size: 3rem;
    color: #dee2e6;
    margin-bottom: 1rem;
}

.empty-state h5 {
    color: #495057;
    margin-bottom: 0.5rem;
}

.empty-state p {
    color: #6c757d;
    font-size: 0.9rem;
}

/* Active Filter Tags */
.active-filters {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
    margin-top: 0.75rem;
}

.filter-tag {
    background: var(--accent-color, #8C1007);
    color: #fff;
    padding: 0.2rem 0.6rem;
    border-radius: 15px;
    font-size: 0.8rem;
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
}

.filter-tag .remove-filter {
    cursor: pointer;
    opacity: 0.8;
    font-weight: bold;
}

.filter-tag .remove-filter:hover {
    opacity: 1;
}

/* Button Primary matching theme */
.btn-primary-2 {
    background: var(--accent-color, #8C1007) !important;
    border-color: var(--accent-color, #8C1007) !important;
    color: #fff !important;
}

.btn-primary-2:hover {
    background: var(--accent-color-2, #430602) !important;
    border-color: var(--accent-color-2, #430602) !important;
}
</style>

<main class="main">

    <!-- Page Title -->
    <div class="page-title" data-aos="fade">
        <div class="container d-lg-flex justify-content-between align-items-center">
            <nav class="breadcrumbs">
                <ol>
                    <li><a href="{{ route('page.home') }}">Home</a></li>
                    @if(isset($parent))
                        <li><a href="{{ route('page.programs') }}">Program</a></li>
                        <li class="current">{{ $parent->name }}</li>
                    @else
                        <li class="current">Program</li>
                    @endif
                </ol>
            </nav>
        </div>
    </div>
    <!-- End Page Title -->

    <!-- Service Details Section -->
    <section id="service-details" class="service-details section">

        <div class="container-fluid">

            <div class="row gy-4 px-1 px-md-5">

                <!-- Sidebar Category -->
                <div class="col-lg-3" data-aos="fade-up" data-aos-delay="100">
                    <div class="service-box">
                        <h4>Kategori</h4>
                        <div class="services-list">
                            <a href="{{ route('page.programs') }}" class="{{ request()->routeIs('page.programs') && !isset($parent) ? 'active' : '' }}">
                                <i class="bi bi-arrow-right-circle"></i>Semua Program
                            </a>
                            @foreach(($parents ?? []) as $p)
                                <a href="{{ route('page.category.program', $p->slug) }}" class="{{ request()->segment(2) == $p->slug ? 'active' : '' }}">
                                    <i class="bi bi-arrow-right-circle"></i><span>{{ $p->name }}</span>
                                </a>
                                @if($p->children->count())
                                    <div class="ms-4 my-2">
                                        @foreach($p->children as $c)
                                            <a href="{{ route('page.category.program', $c->slug) }}" class="d-block {{ request()->segment(2) == $c->slug ? 'active' : '' }}">
                                                <i class="bi bi-dot"></i>{{ $c->name }}
                                            </a>
                                        @endforeach
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </div>
                </div>

                <!-- Main Content -->
                <div class="col-lg-9 ps-lg-3" data-aos="fade-up" data-aos-delay="200">
                    
                    {{-- Judul utama halaman (satu-satunya h1) --}}
                    <h1 class="h3 fw-bold mb-3">
                        @if (isset($child))
                            Program {{ $child->name }}
                        @elseif (isset($parent))
                            Program {{ $parent->name }}
                        @else
                            Katalog Program Pelatihan dan Sertifikasi
                        @endif
                    </h1>

                    <!-- Search & Filter Bar - Compact Inline -->
                    <div class="search-filter-bar">
                        <form id="filterForm" method="GET" action="{{ request()->url() }}">
                            <div class="row g-2 align-items-center">
                                <!-- Search Input -->
                                <div class="col-12 col-md-8">
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                                        <input type="text" 
                                               class="form-control" 
                                               name="q" 
                                               placeholder="Cari program..." 
                                               value="{{ $search ?? '' }}">
                                    </div>
                                </div>

                                <!-- Sort -->
                                <div class="col-6 col-md-2">
                                    <select class="form-select" name="sort" id="sortSelect">
                                        <option value="newest" {{ ($sort ?? 'newest') == 'newest' ? 'selected' : '' }}>Terbaru</option>
                                        <option value="oldest" {{ ($sort ?? '') == 'oldest' ? 'selected' : '' }}>Terlama</option>
                                        <option value="price_low" {{ ($sort ?? '') == 'price_low' ? 'selected' : '' }}>Harga ↑</option>
                                        <option value="price_high" {{ ($sort ?? '') == 'price_high' ? 'selected' : '' }}>Harga ↓</option>
                                        <option value="title_az" {{ ($sort ?? '') == 'title_az' ? 'selected' : '' }}>A-Z</option>
                                    </select>
                                </div>

                                <!-- Buttons -->
                                <div class="col-6 col-md-2">
                                    <div class="d-flex gap-1">
                                        <button type="submit" class="btn btn-filter flex-grow-1">
                                            <i class="bi bi-funnel-fill"></i> Filter
                                        </button>
                                        <a href="{{ request()->url() }}" class="btn btn-reset" title="Reset">
                                            <i class="bi bi-x-lg"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <!-- Active Filters Display -->
                            @if(($search ?? null))
                            <div class="active-filters">
                                @if($search ?? null)
                                    <span class="filter-tag">
                                        "{{ $search }}"
                                        <span class="remove-filter" data-filter="q">&times;</span>
                                    </span>
                                @endif
                            </div>
                            @endif
                        </form>
                    </div>

                    <!-- Results Info -->
                    <div class="results-info">
                        <span>
                            <strong>{{ $programs->total() }}</strong> program ditemukan
                            @if(isset($parent) && !isset($child))
                                di <strong>{{ $parent->name }}</strong>
                            @elseif(isset($child))
                                di <strong>{{ $child->name }}</strong>
                            @endif
                        </span>
                    </div>

                    @php
                        // Check if any filter/search is active
                        $hasActiveFilter = ($search ?? null);
                        // Kategori induk tanpa subkategori (mis. Webinar) langsung menampilkan programnya;
                        // induk yang punya subkategori menampilkan kartu subkategori dulu.
                        $tampilkanProgram = isset($child) || !isset($parent) || $hasActiveFilter
                            || !(isset($subcategories) && $subcategories->count());
                    @endphp

                    <!-- Subcategories Display - Only show if no filter active -->
                    @if(isset($parent) && !isset($child) && isset($subcategories) && $subcategories->count() && !$hasActiveFilter)
                        <div class="mb-4">
                            <h6 class="mb-3 fw-bold">Sub Kategori</h6>
                            <div class="row row-cols-1 row-cols-md-3 g-3">
                                @foreach($subcategories as $sub)
                                    <div class="col">
                                        <a href="{{ route('page.category.program', $sub->slug) }}" class="text-decoration-none">
                                            <div class="card shadow-sm h-100">
                                                <img src="{{ $sub->image_url }}" 
                                                     alt="{{ $sub->name }}" 
                                                     loading="lazy" decoding="async"
                                                     class="img-fluid rounded-top"
                                                     onerror="this.onerror=null;this.src='{{ asset('image/templageimgcategory.webp') }}'">
                                                <div class="card-body py-2">
                                                    <h6 class="fw-bold mb-0 small">{{ $sub->name }}</h6>
                                                </div>
                                            </div>
                                        </a>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <!-- Programs Grid - Show if: has child category OR no parent OR filter is active OR parent has no subcategories -->
                    @if($tampilkanProgram)
                        @if($programs->count() > 0)
                            <div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
                                @foreach ($programs as $program)
                                    {{-- <div class="col">
                                        <div class="card program-card shadow-sm h-100 d-flex flex-column">
                                            <div class="card-img-wrapper">
                                                <img src="{{ asset('image/program/' . $program->image) }}"
                                                    alt="{{ $program->title }}"
                                                    class="card-img-top"
                                                    onerror="this.onerror=null;this.src='{{ asset('image/templageimgcategory.webp') }}'">
                                            </div>
                                            <div class="card-body">
                                                <div class="price-tag">
                                                    {{ $program->harga_label }}
                                                </div>
                                                <h6 class="fw-bold card-title mb-3">
                                                    {{ $program->title }}
                                                </h6>
                                                <a href="{{ route('program.slug', $program->slug) }}"
                                                   class="btn btn-sm btn-primary-2">
                                                    Selengkapnya <i class="bi bi-arrow-right"></i>
                                                </a>
                                            </div>
                                        </div>
                                    </div> --}}
                                    <div class="col">
                                        <a href="{{ route('program.slug', $program->slug) }}"
                                        class="program-card-link">

                                            <div class="card program-card h-100 d-flex flex-column">

                                                <div class="card-img-wrapper">
                                                    <img src="{{ img_url('image/program/' . $program->image) }}"
                                                        alt="{{ filled($program->image_alt) ? $program->image_alt : $program->title }}"
                                                        loading="lazy" decoding="async"
                                                        class="card-img-top"
                                                        onerror="this.onerror=null;this.src='{{ asset('image/templageimgcategory.webp') }}'">
                                                </div>

                                                <div class="card-body d-flex flex-column">
                                                    <div class="price-tag">
                                                        {{ $program->harga_label }}
                                                    </div>

                                                    {{-- <h6 class="fw-bold card-title mb-3">
                                                        {{ $program->title }}
                                                    </h6> --}}

                                                    <h6 class="fw-bold card-title mb-3"
                                                        title="{{ $program->title }}">
                                                        {{ $program->title }}
                                                    </h6>

                                                    <span class="btn btn-primary-2 mt-auto">
                                                        Selengkapnya <i class="bi bi-arrow-right"></i>
                                                    </span>
                                                </div>

                                            </div>
                                        </a>
                                    </div>
                                @endforeach
                                {{-- Variabel loop tidak boleh bocor ke layout (header memakai $program untuk meta SEO dan Pixel) --}}
                                @php unset($program); @endphp
                            </div>
                        @else
                            <!-- Empty State -->
                            <div class="empty-state">
                                <i class="bi bi-search"></i>
                                <h5>Program tidak ditemukan</h5>
                                <p>Coba ubah filter pencarian atau lihat semua program.</p>
                                <a href="{{ route('page.programs') }}" class="btn btn-sm btn-primary-2 mt-2">
                                    <i class="bi bi-arrow-left me-1"></i>Lihat Semua
                                </a>
                            </div>
                        @endif
                    @endif

                    <!-- Pagination -->
                    @if($tampilkanProgram)
                        @if($programs->hasPages())
                            <div class="mt-4">
                                {{ $programs->links() }}
                            </div>
                        @endif
                    @endif
                </div>

            </div>

        </div>

    </section><!-- /Service Details Section -->

</main>

@endsection

@section('script')
<script>
document.addEventListener('DOMContentLoaded', function() {
    const filterForm = document.getElementById('filterForm');
    const sortSelect = document.getElementById('sortSelect');

    // Auto-submit when sort changes
    if (sortSelect) {
        sortSelect.addEventListener('change', function() {
            filterForm.submit();
        });
    }

    // Remove individual filter
    document.querySelectorAll('.remove-filter').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const filterName = this.dataset.filter;
            const input = filterForm.querySelector('[name="' + filterName + '"]');
            if (input) {
                input.value = '';
                filterForm.submit();
            }
        });
    });
});
</script>
@endsection
