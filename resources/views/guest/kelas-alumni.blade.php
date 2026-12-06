@extends('layouts.front.main')
@php
    // Meta Pixel: PageView untuk halaman alumni
    $metaPixelEvent = 'PageView';
    $metaPixelData = [
        'page_type' => 'alumni',
        'page_title' => 'Kelas Alumni & Testimoni',
    ];
@endphp
@section('style')
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.css">
    <style>
        /* head konten start  */
        /* ===== HIGHLIGHT TESTIMONIAL (KONTEN ATAS) ===== */

        .highlight-card {
            background: #fff;
            border-radius: 16px;
            padding: 28px;
            display: flex;
            gap: 32px;
            align-items: center;
            border: 1px solid #eee;
            /* box-shadow: 0 6px 20px rgba(0,0,0,.06); */
            box-shadow: 0 12px 28px rgba(0,0,0,.06);
            
            height: 100%;
            min-height: 420px; /* sesuaikan desain */
        }

        .highlight-card.reverse {
            flex-direction: row-reverse;
        }

        .highlight-photo {
            width: 220px;
            height: 260px;
            flex-shrink: 0;
            border-radius: 14px;
            overflow: hidden;
            background: linear-gradient(135deg, #430602, #8C1007);
        }

        .highlight-photo img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        
        .highlight-content {
            display: flex;
            flex-direction: column;
            height: 100%;
        }

        /* .highlight-text {
            color: #555;
            margin-bottom: 16px;
            line-height: 1.7;
        } */

        .highlight-text {
            flex-grow: 1;
            overflow: hidden;

            display: -webkit-box;
            -webkit-line-clamp: 5; /* jumlah baris */
            -webkit-box-orient: vertical;
        }

        .highlight-name {
            font-weight: 700;
            margin-bottom: 4px;
        }

        .highlight-role {
            color: #c5161d;
            font-weight: 600;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .highlight-card,
            .highlight-card.reverse {
                flex-direction: column;
                text-align: center;
            }

            .highlight-photo {
                width: 100%;
                height: 300px;
            }
        }
        /* head konten end */
        

        /* //coba swiper */
        .testimonial-slider {
            padding-bottom: 50px;
        }

        .testimonial-card-slider {
            background: #fff;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 8px 24px rgba(0,0,0,.08);
            
            height: 100%;
            display: flex;
            flex-direction: column;
            min-height: 520px;
            transition: transform .25s ease, box-shadow .25s ease;
        }


        .testimonial-card-slider:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 28px rgba(0,0,0,.12);
        }

        .testimonial-video {
            position: relative;
            aspect-ratio: 16/9;
            /* aspect-ratio: 4/3; */
            /* background: #000; */

            height: 220px; /* ⬅️ FIX tinggi video */
            background: #000;
            flex-shrink: 0;
        }

        .testimonial-video iframe {
            width: 100%;
            height: 100%;
        }

        .testimonial-body {
            padding: 20px;
            display: flex;
            flex-direction: column;
            /* height: 100%; */
            flex-grow: 1; /* ⬅️ ISI SISA TINGGI */
        }


        .testimonial-profile {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 12px;
        }

        .testimonial-profile img {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            object-fit: cover;
            border: 1px solid #8b0000;
            flex-shrink: 0;
        }

        .testimonial-profile-text {
            display: flex;
            flex-direction: column;
            justify-content: flex-start;
        }

        

        .testimonial-name {
            font-weight: 700;
            line-height: 1.2;
            margin: 0;
        }

        .testimonial-role {
            font-size: 13px;
            color: #555;
            line-height: 1.3;
            margin-top: 2px;
        }

        .testimonial-stars {
            color: #f4c430;
            font-size: 14px;
            margin-bottom: 10px;
        }

        .testimonial-text {
            font-size: 14px;
            line-height: 1.6;
            color: #333;

            flex-grow: 1;
            overflow: hidden;

            display: -webkit-box;
            -webkit-line-clamp: 4;
            -webkit-box-orient: vertical;

        }

        /* Video thumbnail */
        .video-thumb {
            position: relative;
            cursor: pointer;
            background: #000;
        }

        .video-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .play-button {
            position: absolute;
            inset: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 64px;
            color: #fff;
            background: rgba(0,0,0,.35);
        }

    </style>
@endsection
@section('content')
<main class="main">
    {{-- embed youtube --}}
@php
// Dibungkus function_exists agar render kedua dalam satu proses PHP (test, Octane)
// tidak fatal "Cannot redeclare youtubeId()".
if (! function_exists('youtubeId')) {
    function youtubeId($url) {
        if (!$url) return null;

        preg_match(
            '/(youtu\.be\/|youtube\.com\/(watch\?v=|embed\/))([^\&\?\/]+)/',
            $url,
            $matches
        );

        return $matches[3] ?? null;
    }
}
@endphp

    <!-- Page Title -->
    <div class="page-title" data-aos="fade">
        <div class="container d-lg-flex justify-content-between align-items-center">
            <nav class="breadcrumbs">
                <ol>
                    <li><a href="{{ route('page.home') }}">Home</a></li>
                    <li class="current">Alumni</li>
                </ol>
            </nav>
        </div>
    </div>

    <!-- TESTIMONIAL SECTION -->
    <section class="section">
        <div class="container">

            <!-- HEADER -->
            
            {{-- <div class="container section-title" data-aos="fade-up">
                    <h2 class="fw-bold">Testimoni Alumni</h2>
            </div> --}}

            <!-- CARD -->

            {{-- ===== KONTEN ATAS (HIGHLIGHT TESTIMONIAL) ===== --}}
            <div class="section-title text-center mb-5" data-aos="fade-up">
                <h1 class="fw-bold">Apa Kata Mereka Tentang Trilogika Edutama?</h1>
                <p class="text-muted">
                    Berikut adalah beberapa testimoni dari alumni kami yang telah mengikuti pelatihan
                    dan mendapatkan manfaat besar dari pengalaman belajar bersama Trilogika Edutama.
                
                </p>
            </div>

            <div class="swiper highlight-slider mb-5" data-aos="fade-up">
                <div class="swiper-wrapper">

                    @foreach ($highlightTestimonials as $index => $item)
                    <div class="swiper-slide">
                        <div class="highlight-card {{ $index % 2 == 1 ? 'reverse' : '' }}">

                            <div class="highlight-photo">
                                <img src="{{ asset('storage/' . $item->photo) }}" alt="{{ $item->name }}" loading="lazy" decoding="async"
                                    onerror="this.onerror=null;this.src='{{ asset('newfront/assets/img/default-user.webp') }}'">
                            </div>

                            <div class="highlight-content">
                                <p class="highlight-text">
                                    {{ $item->testimonial }}
                                </p>

                                <h4 class="highlight-name">{{ $item->name }}</h4>
                                <div class="highlight-role">
                                    {{ $item->position }}
                                    @if($item->company)
                                        · <strong>{{ $item->company }}</strong>
                                    @endif
                                </div>
                            </div>

                        </div>
                    </div>
                    @endforeach

                </div>
            </div>
        </div>
    </section>
            {{-- ===== END KONTEN ATAS ===== --}}
            {{-- coba konten atas end --}}
    <section class="section">
        <div class="container">
            <div class="swiper testimonial-slider mb-5" data-aos="fade-up">
                <div class="swiper-wrapper">

                    @foreach ($testimonials as $item)
                    <div class="swiper-slide">
                        <div class="testimonial-card-slider">

                            <!-- VIDEO -->
                            <div class="testimonial-video">

                                @php
                                    $ytId = youtubeId($item->youtube_url);
                                @endphp

                                <div class="testimonial-video video-thumb"
                                    @if($ytId) data-video-id="{{ $ytId }}" @endif>

                                    @if ($ytId)
                                        <img
                                            src="https://img.youtube.com/vi/{{ $ytId }}/hqdefault.jpg"
                                            alt="Video Testimoni" loading="lazy" decoding="async">
                                        <div class="play-button">▶</div>
                                    @else
                                        <div class="d-flex align-items-center justify-content-center h-100 text-white">
                                            Video tidak tersedia
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- BODY -->
                            <div class="testimonial-body">

                                <div class="testimonial-profile">
                                    <img src="{{ asset('storage/' . $item->photo) }}" alt="{{ $item->name }}" loading="lazy" decoding="async"
                                        onerror="this.onerror=null;this.src='{{ asset('newfront/assets/img/default-user.webp') }}'">

                                    <div class="testimonial-profile-text">
                                        <div class="testimonial-name">{{ $item->name }}</div>
                                        <div class="testimonial-role">
                                            {{ $item->position }}
                                            @if($item->company)
                                                · <strong>{{ $item->company }}</strong>
                                            @endif
                                        </div>
                                    </div>
                                </div>

                                <!-- RATING -->
                                <div class="testimonial-stars">
                                    @for ($i = 0; $i < $item->rating; $i++)
                                        ★
                                    @endfor
                                </div>

                                <p class="testimonial-text">
                                    {{ $item->testimonial }}
                                </p>

                            </div>
                        </div>
                    </div>
                    @endforeach

                </div>
            </div>
        </div>
        </div>
    </section>

</main>
@endsection

@section('script')
<script src="https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.js"></script>

<script>

    const highlightSwiper = new Swiper('.highlight-slider', {
        slidesPerView: 2,
        slidesPerGroup: 2, 
        spaceBetween: 32,
        loop: true,
        grabCursor: true,

        // 🔹 autoplay (opsional, aman)
        autoplay: {
            delay: 6000,
            disableOnInteraction: false,
            pauseOnMouseEnter: true,
        },

        breakpoints: {
            0: {
                slidesPerView: 1
            },
            992: {
                slidesPerView: 2
            }
        }
    });

const testimonialSwiper = new Swiper('.testimonial-slider', {
    slidesPerView: 3,
    spaceBetween: 24,
    loop: true,
    grabCursor: true,

    // 🔹 performa
    preloadImages: false,
    lazy: true,
    watchSlidesProgress: true,

    // 🔹 autoplay (opsional, aman)
    autoplay: {
        delay: 4500,
        disableOnInteraction: false,
        pauseOnMouseEnter: true,
    },

    // 🔹 responsive
    breakpoints: {
        0: {
            slidesPerView: 1
        },
        768: {
            slidesPerView: 2
        },
        1200: {
            slidesPerView: 3
        }
    }
});

testimonialSwiper.on('slideChange', () => {
    document.querySelectorAll('.testimonial-video iframe').forEach(iframe => {
        iframe.src = iframe.src; // stop video
    });
});

document.addEventListener('click', function (e) {
    const video = e.target.closest('.video-thumb');
    if (!video) return;

    // hentikan autoplay swiper
    if (testimonialSwiper.autoplay) {
        testimonialSwiper.autoplay.stop();
    }

    const videoId = video.dataset.videoId;
    if (!videoId) return;

    video.innerHTML = `
        <iframe
            src="https://www.youtube.com/embed/${videoId}?autoplay=1"
            frameborder="0"
            allow="autoplay; encrypted-media"
            allowfullscreen
            style="width:100%; height:100%;">
        </iframe>
    `;
});

</script>
@endsection