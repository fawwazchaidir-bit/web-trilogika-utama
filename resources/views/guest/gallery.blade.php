@extends('layouts.front.main')
@php
    // Meta Pixel: Search event untuk browsing galeri
    $metaPixelEvent = 'Search';
    $metaPixelData = [
        'page_type' => 'gallery',
        'search_string' => 'Galeri Portofolio',
        'content_category' => 'Portofolio',
    ];
@endphp
@section('style')
    <style>
        .gallery-title {
            text-align: center;
            margin-bottom: 48px;
        }

        .gallery-title h1,
        .gallery-title h2 {
            font-weight: 700;
        }

        .gallery-divider {
            width: 60px;
            height: 3px;
            background: #c5161d;
            margin: 12px auto 0;
            border-radius: 2px;
        }

        .gallery-card {
            text-align: center;
        }

        .gallery-img {
            width: 100%;
            aspect-ratio: 1 / 1;
            background: #e0e0e0;
            border-radius: 12px;
            overflow: hidden;
        }

        .gallery-img img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .gallery-caption {
            font-size: 13px;
            margin-top: 8px;
            color: #333;
        }

        .pagination {
            justify-content: flex-end;
        }
       
    </style>
@endsection
@section('content')
    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">
                <!-- <h1 class="mb-2 mb-lg-0">Starter Page</h1> -->
                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li class="current">Portofolio</li>
                    </ol>
                </nav>
            </div>
        </div><!-- End Page Title -->

        <!-- Starter Section Section -->
        <section id="starter-section" class="starter-section section">

            <!-- Section Title -->
            {{-- <div class="container section-title" data-aos="fade-up">
                <h2>Galery</h2>
                <p>Galery kegiatan trilogika edutama</p>
            </div> --}}
            <div class="gallery-title" data-aos="fade-up">
                <h1>Galeri</h1>
                <p>Galeri portofolio kegiatan trilogika edutama</p>
                <div class="gallery-divider"></div>
            </div>
            <!-- End Section Title -->
          

            {{-- <div class="container" data-aos="fade-up">
                <div class="grid">
                    @foreach ($gallery as $item)
                        <div class="grid-item">
                            <img class="border" src="{{ asset('image/portofolio/' . $item->image) }}" alt="Image">
                            <p class="title"><small>{{ $item->title }}</small></p>
                        </div>
                    @endforeach
                </div>
                <div class="row">
                    <div class="col-10 mx-auto">
                        {{ $gallery->links() }}
                    </div>
                </div>
            </div> --}}

            <div class="container" data-aos="fade-up">
                <div class="row g-4">

                    @foreach ($gallery as $item)
                        <div class="col-lg-4 col-md-6 col-sm-6">
                            <div class="gallery-card">
                                <div class="gallery-img">
                                    <img src="{{ img_url('image/portofolio/' . $item->image) }}" alt="{{ filled($item->image_alt) ? $item->image_alt : $item->title }}" loading="lazy" decoding="async">
                                </div>
                                <div class="gallery-caption">
                                    {{ $item->title }}
                                </div>
                            </div>
                        </div>
                    @endforeach

                </div>

                <!-- PAGINATION -->
                <div class="mt-4">
                    {{ $gallery->links() }}
                </div>
            </div>

        </section><!-- /Starter Section Section -->

    </main>
@endsection
@section('script')
    <script src="https://cdnjs.cloudflare.com/ajax/libs/masonry/4.2.2/masonry.pkgd.min.js"></script>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            var grid = document.querySelector('.grid');
            new Masonry(grid, {
                itemSelector: '.grid-item',
                columnWidth: '.grid-item',
                percentPosition: true
            });
        });
    </script>
@endsection
