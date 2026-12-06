@extends('layouts.front.main')
@php
    // Meta Pixel: ViewContent event untuk detail artikel
    if ($article ?? null) {
        $metaPixelEvent = 'ViewContent';
        $metaPixelData = [
            'content_name' => $article->title ?? 'Unknown Article',
            'content_ids' => [strval($article->id ?? 'unknown')],
            'content_type' => 'article',
            'content_category' => 'Blog',
        ];
    } else {
        $metaPixelEvent = null;
        $metaPixelData = [];
    }
@endphp
@section('content')
    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">
                {{-- <h1 class="mb-2 mb-lg-0">Service Details</h1> --}}
                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li class=""><a href="{{ route('page.articles') }}">Articles</a></li>
                        <li class="current">Article Show</li>
                    </ol>
                </nav>
            </div>
        </div><!-- End Page Title -->

        <!-- Service Details Section -->
        <section id="service-details" class="service-details section">

            <div class="container">

                <div class="row gy-5">
                    <div class="col-lg-10 mx-auto" data-aos="fade-up" data-aos-delay="200">
                        <img src="{{ img_url('image/article/' . $article->image) }}"
                            alt="{{ filled($article->image_alt) ? $article->image_alt : $article->title }}"
                            class="img-fluid services-img" fetchpriority="high" decoding="async">
                        <h1 class="h3 mb-4">{{ $article->title }}
                        </h1>
                        {!! demote_h1($article->content) !!}
                    </div>

                </div>

            </div>

        </section><!-- /Service Details Section -->

    </main>
@endsection
