@extends('layouts.main')
@section('style')
<style>

    html, body {
        overflow-x: hidden;
    }

    section.upcoming-meetings {
        padding-top: 80px;
        padding-bottom: 80px;
    }

    .card-list {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
        max-width: 1250px;
        padding: 20px;
        gap: 20px;
    }

    .card-item {
        background: #fff;
        padding: 26px;
        border-radius: 8px;
        box-shadow: 0px 5px 10px rgba(0, 0, 0, 0.04);
        cursor: pointer;
        text-decoration: none;
        border: 2px solid transparent;
        transition: border 0.5s ease;
    }

    .card-item:hover {
        border: 2px solid #000;
    }

    .card-item img {
        width: 100%;
        aspect-ratio: 16/9;
        border-radius: 8px;
        object-fit: cover;
    }

    .card-item span {
        display: inline-block;
        background: #F7DFF5;
        margin-top: 32px;
        padding: 8px 15px;
        font-size: 0.75rem;
        border-radius: 50px;
        font-weight: 600;
    }

    .developer {
        background-color: #F7DFF5;
        color: #B22485;
    }

    .designer {
        background-color: #d1e8ff;
        color: #2968a8;
    }

    .editor {
        background-color: #d6f8d6;
        color: #205c20;
    }

    .card-item h3 {
        color: #000;
        font-size: 1.438rem;
        margin-top: 28px;
        font-weight: 600;
    }

    .arrow {
        display: flex;
        align-items: center;
        justify-content: center;
        transform: rotate(-35deg);
        height: 40px;
        width: 40px;
        color: #000;
        border: 1px solid #000;
        border-radius: 50%;
        margin-top: 40px;
        transition: 0.2s ease;
    }

    .card-item:hover .arrow {
        background: #000;
        color: #fff;
    }

    @media (max-width: 1200px) {
        .card-item {
            padding: 15px;
        }
    }

    @media screen and (max-width: 980px) {
        .card-list {
            margin: 0 auto;
        }
    }

    .customer-logos {
        padding: 20px;
        overflow: hidden;
    }

    .slick-slide {
        margin: 0 20px;
    }

    .slick-slide img {
        width: 100%;
        height: auto;
        object-fit: contain;
        max-height: 100px;
    }

    /* Force partner logos to display in full color (override theme grayscale rules) */
    .customer-logos .slide img,
    .customer-logos img {
        filter: none !important;
        -webkit-filter: none !important;
        opacity: 1 !important;
    }

    .slick-slider,
    .slick-list,
    .slick-track,
    .slick-slide {
        position: relative;
        display: block;
        box-sizing: border-box;
    }

    .slick-slide {
        float: left;
        height: 100%;
        min-height: 1px;
    }

    .slick-initialized .slick-slide {
        display: block;
    }

    .tiles {
        text-align: center;
    }

    .tile {
        display: inline-block;
        margin: 10px;
        text-align: left;
        opacity: 0.99;
        overflow: hidden;
        position: relative;
        border-radius: 3px;
        box-shadow: 0 0 20px 0 rgba(0, 0, 0, 0.05);
    }

    .tile:before {
        content: "";
        background: linear-gradient(to bottom, rgba(0, 0, 0, 0) 0%, rgba(0, 0, 0, 0.8) 100%);
        width: 100%;
        height: 50%;
        opacity: 0;
        position: absolute;
        top: 100%;
        left: 0;
        z-index: 2;
        transition: top 0.3s, opacity 0.3s;
    }

    .tile img {
        display: block;
        max-width: 100%;
        backface-visibility: hidden;
    }

    .details {
        font-size: 16px;
        padding: 20px;
        color: #fff;
        position: absolute;
        bottom: 0;
        left: 0;
        z-index: 3;
    }

    .details span {
        display: block;
        opacity: 0;
        position: relative;
        top: 100px;
        transition: top 0.3s, opacity 0.3s;
    }

    .tile:focus:before,
    .tile:focus span,
    .tile:hover:before,
    .tile:hover span {
        opacity: 1;
    }

    .tile:focus:before,
    .tile:hover:before {
        top: 50%;
    }

    .tile:focus span,
    .tile:hover span {
        top: 0;
    }

    .tile:focus .title,
    .tile:hover .title {
        transition-delay: 0.15s;
    }

    .tile:focus .info,
    .tile:hover .info {
        transition-delay: 0.25s;
    }

    @media screen and (max-width: 768px) {
        .tile .details {
            position: static;
            padding: 10px;
            background: #fff;
            color: #000;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
            border-bottom-left-radius: 8px;
            border-bottom-right-radius: 8px;
        }

        .tile img {
            border-radius: 8px 8px 0 0;
        }

        .tile:before {
            display: none;
        }

        .details span {
            position: static;
            opacity: 1;
            top: 0;
        }
    }
</style>
@endsection
@section('content')
<!-- ***** Main Banner Area Start ***** -->
<section class="section main-banner" id="top" data-section="section1">
    <video autoplay muted loop id="bg-video">
        <source src="{{asset('front/assets/images/course-video.mp4')}}" type="video/mp4" />
    </video>

    <div class="video-overlay header-text">
        <div class="container">
            <div class="row">
                <div class="col-lg-12">
                    <div class="caption">
                        <h6>Selamat Datang di</h6>
                        <h2>Trilogika Edutama</h2>
                        <p>Lembaga training riset dan konsultan sumber daya manusia.
                            sebagai Lembaga professional yang bergerak melakukan training dan sertifikasi untuk
                            mewujudkan Indonesia emas 2045
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
<!-- ***** Main Banner Area End ***** -->

<section class="upcoming-meetings" id="meetings">
    <div class="container">
        <div class="row mt-5">
            <div class="col-lg-12">
                <h1 class="text-white">Up Coming Program</h1>
                <p class="text-white mb-2">Program ini didesain untuk meningkatkan kualitas SDM di Indonesia melalui
                    program pendidikan yang berkualitas. Kami berkomitmen untuk membuka pintu akses pendidikan yang
                    lebih luas untuk masyarakat</p>
            </div>
            <div class="col-lg-12 text-white mb-3">
                <div class="row g-2">
                    @foreach ($programs as $program)
                    <div class="col-md-4">
                        <div class="tiles">
                            <a href="{{ route('program.slug', $program->slug) }}" class="thumbnail tile">
                                <img src="{{asset('image/program/' . $program->image)}}" class="img-fluid">
                                <div class="details">
                                    <span class="title">{{$program->title}}</span>
                                    <span
                                        class="info">{!! strip_tags(Str::words($program->content, '10', '...')) !!}</span>
                                </div>
                            </a>
                        </div>
                    </div>
                    @endforeach
                </div>
            </div>
            <div class="d-flex justify-content-center">
                <a href="{{route('page.programs')}}" class="btn btn-lg btn-danger"
                    style="background-color: #a12c2f; border: none;">
                    Selengkapnya <i class="fas fa-arrow-circle-right"></i>
                </a>
            </div>
        </div>
    </div>
</section>

<section class="our-facts">
    <div class="container">
        <div class="d-flex justify-content-end">
            <div class="mb-3 col-md-6">
                <h1 class="text-white">Portofolio Trilogika Edutama</h1>
                <p class="text-white">Proyek yang sudah berhasil dilaksanakan oleh Trilogika Edutama dalam membangun
                    ekosistem sumberdaya yang unggul.</p>
            </div>
        </div>
        <div class="row g-2">
            @foreach ($portofolios as $porto)
            <div class="col-md-4">
                <div class="tiles">
                    <a href="{{route('portofolio.slug', $porto->slug)}}" class="thumbnail tile">
                        <img src="{{asset('image/portofolio/' . $porto->image)}}"
                            style="height: 40vh; object-fit: cover;">
                        <div class="details">
                            <span class="title">{{$porto->title}}</span>
                            <span class="info">{!! strip_tags(Str::words($porto->content, '10', '...')) !!}</span>
                        </div>
                    </a>
                </div>
            </div>
            @endforeach
        </div>
        <div class="d-flex justify-content-center">
            <a href="{{route('page.list.portofolio')}}" class="btn btn-lg btn-danger"
                style="background-color: #a12c2f; border: none;">
                Selengkapnya <i class="fas fa-arrow-circle-right"></i>
            </a>
        </div>
    </div>
</section>

<section style="background-color: #23242a;">
    <div class="row py-5">
        <h2 class="text-center font-weight-bold text-white">Our Partners</h2>
        <div class="customer-logos slider ">
            <div class="slide"><img src="{{ asset('image/partner/dinsos-sleman1.png') }}" alt="Dinsos-sleman logo">
            </div>
            <div class="slide"><img src="{{ asset('image/partner/disnaker-sleman-1.png') }}" alt="Disnaker-sleman logo">
            </div>
            <div class="slide"><img src="{{ asset('image/partner/pt-lsp.png') }}" alt="Pt-lsp logo"></div>
            <div class="slide"><img src="{{ asset('image/partner/lampung.png') }}" alt="lampung logo"></div>
            <div class="slide"><img src="{{ asset('image/partner/pnl.png') }}" alt="Pnl logo"></div>
            <div class="slide"><img src="{{ asset('image/partner/unu.png') }}" alt="Unu logo"></div>
            <div class="slide"><img src="{{ asset('image/partner/upn.png') }}" alt="Upn logo"></div>
        </div>
    </div>
</section>

<section class="our-article" id="article">
    <div class="container">
        <div class="row">
            <div class="col-lg-12">
                <div class="section-heading text-center">
                    <h2>Artikel Terbaru</h2>
                </div>
            </div>
            <div class="col-lg-12">
                <div class="card-list">
                    @foreach($articles as $article)
                    <a href="{{ route('article.slug', $article->slug) }}" class="card-item">
                        <img src="{{asset('image/article/' . $article->image)}}" alt="Gambar {{ $loop->iteration }}"
                            style="height: 240px; object-fit: cover;">
                        <span class="article-category">{{ $article->category }}</span>
                        <h3>{{ \Illuminate\Support\Str::words($article->title, 6) }}</h3>
                        <p>{!! \Illuminate\Support\Str::words(strip_tags($article->content), 10, ' ...') !!}</p>
                        <div class="arrow">
                            <i class="fas fa-arrow-right card-icon"></i>
                        </div>
                    </a>
                    @endforeach
                </div>
                <div class="d-flex justify-content-center">
                    <a href="{{ route('page.articles') }}" class="btn btn-lg btn-danger"
                        style="background-color: #a12c2f; border: none;">
                        Selengkapnya <i class="fas fa-arrow-circle-right"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

@endsection
@section('script')
<script>
    $(document).ready(function() {
        // Ensure partner logos are displayed in full color
        $('.customer-logos .slide img').css({ 'filter': 'none', 'opacity': 1 });

        $('.customer-logos').slick({
            slidesToShow: 6,
            slidesToScroll: 1,
            autoplay: true,
            autoplaySpeed: 3000, // swipe berjalan 3 detik sekali
            arrows: false,
            dots: false,
            pauseOnHover: false,
            responsive: [{
                breakpoint: 768,
                setting: {
                    slidesToShow: 4
                }
            }, {
                breakpoint: 520,
                setting: {
                    slidesToShow: 3
                }
            }]
        });
    });
</script>
@endsection
