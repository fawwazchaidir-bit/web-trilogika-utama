@extends('layouts.front.main')
@php
    // Meta Pixel: PageView dengan page_type untuk Homepage
    $metaPixelEvent = 'PageView';
    $metaPixelData = [
        'page_type' => 'home',
        'page_title' => 'Trilogika Edutama - Beranda',
    ];

    // FAQ: satu sumber untuk tampilan dan data terstruktur (FAQPage); isi JSON-LD harus sama dengan yang terlihat.
    $faqs = [
        [
            'q' => 'Bagaimana cara mendaftar program Training of Trainer di Trilogika Edutama?',
            'a' => 'TOT atau Training of Trainer adalah suatu program pelatihan untuk menjadi pelatih atau trainer. '
                .'Cara daftarnya yaitu dengan melakukan pendaftaran online melalui '
                .'<a href="'.e(route('page.category.program', 'pelatihan-berbasis-kompetensi')).'"><u>link ini</u></a>. '
                .'Setelah itu isi formulir dengan lengkap sesuai data peserta, lalu lanjutkan dengan pembayaran langsung '
                .'melalui sistem kami. Setelah selesai membayar, admin Trilogika akan menghubungi peserta melalui pesan WhatsApp.',
        ],
        [
            'q' => 'Lokasi saya jauh dari tempat pelatihan Trilogika Edutama?',
            'a' => 'Kami menyediakan pelatihan jarak jauh / daring / online, sehingga peserta tetap dapat mengikuti pelatihan dari kami.',
        ],
        [
            'q' => 'Apakah saya bisa mengikuti pelatihan sambil bekerja?',
            'a' => 'Kami menyediakan pelatihan secara online yang direkam menjadi video, yang nantinya dapat dilihat lagi '
                .'oleh peserta yang berhalangan hadir dalam mengikuti pelatihan.',
        ],
    ];
    seo()->faq($faqs);
@endphp
@section('content')
<style>
    .clients {
    padding: 1px 0;
}

.marquee {
    width: 100%;
    overflow: hidden;
    position: relative;

    /* fade kiri & kanan */
    -webkit-mask-image: linear-gradient(
        to right,
        transparent 0%,
        black 10%,
        black 90%,
        transparent 100%
    );

    mask-image: linear-gradient(
        to right,
        transparent 0%,
        black 10%,
        black 90%,
        transparent 100%
    );

}


.marquee-track {
    display: flex;
    gap: 1px;
    width: max-content;
}

.marquee:hover .marquee-track {
    animation-play-state: paused;
}

.client-logo {
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: center;
}

.client-logo img {
    max-height: 180px;
    width: auto;
    /* filter: grayscale(100%); */
    opacity: 0.7;
    transition: 0.3s;
}

.client-logo img:hover {
    /* filter: grayscale(0%); */
    opacity: 1;
}

/* ANIMATIONS */
.marquee-left .marquee-track {
    animation: marquee-left 100s linear infinite;
}

.marquee-right .marquee-track {
    animation: marquee-right 100s linear infinite;
}

@keyframes marquee-left {
    from {
        transform: translateX(0);
    }
    to {
        transform: translateX(-50%);
    }
}

@keyframes marquee-right {
    from {
        transform: translateX(-50%);
    }
    to {
        transform: translateX(0);
    }
}

/* RESPONSIVE */
@media (max-width: 768px) {
    .client-logo img {
        max-height: 120px;
    }

    .marquee-track {
        gap: 1px;
    }
}

.about-images img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    border-radius: 16px;
}

/* Grid utama */
.about-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px; /* 🔥 jarak horizontal & vertical konsisten */
}

/* Kolom kiri (1 gambar besar) */
.grid-big {
    height: 100%;
   
}

/* Kolom kanan (2 gambar stack) */
.grid-small {
    display: grid;
    grid-template-rows: 1fr 1fr;
    gap: 16px;
}

/* Responsive */
@media (max-width: 991px) {
    .about-grid {
        grid-template-columns: 1fr;
    }

    .grid-small {
        grid-template-rows: auto;
    }
}

/* ===== CTA CARD ===== */
.feature-cta {
    position: relative;
    background: linear-gradient(135deg, #8C1007, #430602);
    border-radius: 20px;
    padding: 36px 40px 80px; /* bawah dilebihkan untuk tempat gambar */
    color: #fff;
    overflow: hidden;
}

/* CONTENT */
.feature-content {
    max-width: 720px;
}

.feature-title {
    font-size: 26px;
    color: #fff;
    font-weight: 700;
    line-height: 1.3;
    margin-bottom: 14px;
}

.feature-desc {
    font-size: 16px;
    line-height: 1.7;
    margin-bottom: 20px;
}

/* BUTTON */
.feature-btn {
    font-size: 15px;
    padding: 10px 22px;
    border-radius: 10px;
}

/* ===== IMAGE DESKTOP ===== */
.feature-image-wrap {
    position: absolute;
    bottom: -8px;          /* menempel ke bawah card */
    right: 48px;
}

.feature-img {
    /* width: 220px; */
    width: 420px;
    height: auto;
    max-width: none;
}

/* IMAGE DESKTOP - KIRI */
.feature-image-left {
    position: absolute;
    bottom: -8px;     /* tetap menempel bawah */
    left: 48px;       /* PINDAH KE KIRI */
}


/* ===== MOBILE ADJUST ===== */
@media (max-width: 768px) {

    .feature-cta {
        padding: 24px 20px 0;
        
        
    }

    .feature-title {
        font-size: 20px;
    }

    .feature-desc {
        font-size: 15px;
        text-align: justify;
    }

    /* IMAGE JADI NORMAL FLOW */
    .feature-image-wrap {
        position: static;
        /* position: absolute; */
        margin-top: 16px;
        text-align: center;
        bottom: -8px; 
    }

    .feature-img {
        width: 320px;
        height: auto;
       
    }

    /* CTA BUTTON TIDAK FULL */
    .feature-btn {
        width: auto;
    }
}

</style>

    <main class="main">
        <!-- Hero Section -->
        {{-- <section id="hero" class="hero section">
            <div class="hero-bg">
                <img src="{{ asset('newfront') }}/assets/img/hero-home-bg-img.png" alt="">
            </div>
            <div class="container">
                
                <div class="row align-items-center gy-4">
                    <div class="col text-center d-flex flex-column justify-content-center">
                        <h1 data-aos="fade-up">Trilogika <span>Edutama</span></h1>
                        <p data-aos="fade-up" data-aos-delay="100">Lembaga Training, Riset, dan Konsultan SDM untuk
                            Mewujudkan
                            Indonesia Emas 2045.<br></p>
                        <div class="d-flex justify-content-center" data-aos="fade-up" data-aos-delay="200">
                            <a href="#about" class="btn-get-started">Get Started</a>
                            
                        </div>
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/hero-home-img.png" class="img-fluid hero-img"
                            alt="" data-aos="zoom-out" data-aos-delay="300">
                    </div>
                </div>
            </div>

        </section> --}}
        <!-- /Hero Section -->

        <!-- Hero Section -->
        <section id="hero" class="hero section">
            <div class="hero-bg">
                <img src="{{ asset('newfront') }}/assets/img/hero-home-bg-img.webp" alt="" width="1218" height="543"
                    decoding="async">
            </div>

            <div class="container">
                <div class="row align-items-center gy-4">

                    <!-- TEXT -->
                    <div class="col-12 col-lg-6 text-center text-lg-start
                                d-flex flex-column justify-content-center
                                order-1 order-lg-1">

                        <h1 data-aos="fade-up">
                            Trilogika <span>Edutama</span>
                            <span class="visually-hidden">: Pelatihan dan Sertifikasi Kompetensi BNSP di Yogyakarta</span>
                        </h1>

                        <p data-aos="fade-up" data-aos-delay="100">
                            Lembaga Training, Riset, dan Konsultan SDM untuk
                            Mewujudkan Indonesia Emas 2045.
                        </p>

                        <div class="d-flex justify-content-center justify-content-lg-start"
                            data-aos="fade-up" data-aos-delay="200">
                            <a href="#about" class="btn-get-started">Get Started</a>
                        </div>
                    </div>

                    <!-- IMAGE -->
                    <div class="col-12 col-lg-6 text-center order-2 order-lg-2">
                        <img src="{{ asset('newfront') }}/assets/img/hero-home-img.webp"
                            class="img-fluid hero-img"
                            alt="Tenaga profesional bersertifikat kompetensi BNSP dari Trilogika Edutama"
                            width="1000" height="1000" fetchpriority="high" decoding="async"
                            data-aos="zoom-out"
                            data-aos-delay="300">
                    </div>

                </div>
            </div>
        </section>
        <!-- /Hero Section -->

        <!-- Featured Services Section -->
        <section id="featured-services" class="featured-services section light-background">
            <div class="container">
                <div class="row gy-4">
                    <div class="col-xl-3 col-lg-6" data-aos="fade-up" data-aos-delay="100">
                        <div class="service-item d-flex">
                            <div class="icon flex-shrink-0"><i class="bi bi-award"></i></div>
                            <div>
                                <h4 class="title"><a
                                        href="{{ route('page.category.program', 'pelatihan-berbasis-kompetensi') }}"
                                        class="stretched-link">Pelatihan Berbasis
                                        Kompetensi</a></h4>
                                <p class="description">Pelatihan Berbasis Kompetensi adalah Pelatihan yang berfokus pada pemecahan masalah Sumber Daya Manusia sesuai Standar Industri
                                </p>
                            </div>
                        </div>
                    </div>
                    <!-- End Service Item -->

                    <div class="col-xl-3 col-lg-6" data-aos="fade-up" data-aos-delay="200">
                        <div class="service-item d-flex">
                            <div class="icon flex-shrink-0"><i class="bi bi-person-workspace"></i></div>
                            <div>
                                <h4 class="title"><a href="{{ route('page.category.program', 'webinar') }}"
                                        class="stretched-link">Seminar</a></h4>
                                <p class="description">Pembahasan Topik - Topik aktual yang dibawakan oleh Ahli Bertaraf Nasional dan Internasional. Tersedia dalam Format Offline dan Online.
                                </p>
                            </div>
                        </div>
                    </div><!-- End Service Item -->

                    <div class="col-xl-3 col-lg-6" data-aos="fade-up" data-aos-delay="300">
                        <div class="service-item d-flex">
                            <div class="icon flex-shrink-0"><i class="bi bi-people"></i></div>
                            <div>
                                <h4 class="title"><a href="{{ route('page.kerja-sama') }}"
                                        class="stretched-link">Kerja Sama</a>
                                </h4>
                                <p class="description">Trilogika Edutama membuka peluang kerja sama dengan berbagai Stakeholder, baik Pemerintah, Swasta, Perusahaan, maupun Non-Govermental Organization (NGO) untuk Pengembangan Kualitas SDM.
                                    </p>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-lg-6" data-aos="fade-up" data-aos-delay="300">
                        <div class="service-item d-flex">
                            <div class="icon flex-shrink-0"><i class="bi bi-mortarboard"></i></div>
                            <div>
                                <h4 class="title"><a href="{{ route('page.kelas-alumni') }}"
                                        class="stretched-link">Alumni</a>
                                </h4>
                                <p class="description">Lihat profil para Alumni kami. Mulai dari Level Staff hingga Direktur. Perusahaan Nasional & Multinasional. Mereka menunggu Anda bergabung!</p>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

        </section>
        <!-- /Featured Services Section -->

        <!-- Features Details Section -->
        <!-- <section id="features-details" class="features-details section"> -->


        {{-- <section id="features-details">

            <div class="container">
                <div class="row justify-content-between text-bg-primary-2 rounded " style="background: linear-gradient(135deg, #8C1007, #430602);"  data-aos="fade-up" data-aos-delay="200">
                    <div class="col-lg-12"> 
                        <div class="row content">
                            
                            <div class="row align-items-center gy-4 mt-0">
                    
                                <div class="col-md-auto order-2 order-lg-1">
                                    <img class="img-fluid" src="{{ asset('newfront') }}/assets/img/fix-1.webp"
                                        alt="Profesional Trilogika Edutama" width="381" height="321"
                                        loading="lazy" decoding="async">
                                </div>
                            
                                <div class="col order-1 order-lg-2">
                                
                                    <h2 class="text-white fw-bold " style="font-size: 24px">Tingkatkan Kemampuan Profesionalmu Bersama Kami !</h2>
                                    <p class="" style="text-align: justify; font-size: 20px;">
                                        Kamu dapat belajar dan mengasah kemampuan profesionalmu melalui berbagai materi dan
                                        pelatihan yang dirancang sesuai dengan kebutuhan industri.
                                        Jangan lewatkan kesempatan untuk berkembang dan menjadi lebih kompetitif di
                                        bidangmu. Mari mulai
                                        perjalanan belajarmu sekarang!
                                    </p>
                                    
                                    <a href="#" class="btn btn-lg btn-light" style="font-size: 16px">Selengkapnya</a>
                                    
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </section> --}}
        <!-- /Features Details Section -->

        <section id="features-details" class="py-4 py-lg-5">
            <div class="container">
                <div class="feature-cta" data-aos="fade-up">

                    <div class="row justify-content-end">
                        <!-- TEXT CONTENT (KANAN) -->
                        <div class="col-12 col-lg-8 feature-content">
                            <h2 class="feature-title">
                                Tingkatkan Kemampuan Profesionalmu Bersama Kami
                            </h2>

                            <p class="feature-desc">
                                Kamu dapat belajar dan mengasah kemampian profesionalmu melalui berbagai materi dan pelatihan yang dirancang sesuai kebutuhan industri. Jangan lewatkan kesempatan untuk berkembang dan menjadi lebih kompetitif di bidangmu. Mari mulai perjalanan belajarmu sekarang!
                            </p>

                            <a href="#" class="btn btn-light feature-btn">
                                Selengkapnya
                            </a>
                        </div>
                    </div>

                    <!-- IMAGE (KIRI) -->
                    <div class="feature-image-wrap feature-image-left">
                        <img src="{{ asset('newfront') }}/assets/img/fix-1.webp"
                            alt="Pelatihan Profesional"
                            width="381" height="321" loading="lazy" decoding="async"
                            class="feature-img">
                    </div>

                </div>
            </div>
        </section>



        <!-- About Section -->
        <section id="about" class="about section">

            <div class="container">
                <div class="row align-items-center gy-4">
                    <div class="col-lg-6 content mb-5" data-aos="fade-up" data-aos-delay="100">
                        <p class="who-we-are" style="">trilogika edutama training institute</p>
                        <h3>Kenal lebih dekat dengan kami!</h3>
                        <p class="" style="text-align: justify; font-size: 16px;">
                            Sebagai lembaga pelatihan, riset, dan lembaga konsultan SDM, memiliki peran penting dalam membangun SDM yang kompeten. Melalui program-program Pelatihan bersertifikasi kompetensi BNSP, Trilogika Edutama membantu masyarakat, swasta, dan pemerintah daerah untuk meningkatkan kompetensi SDM di berbagai bidang.
                        </p>
                        <ul>
                            <li><i class="bi bi-check-circle"></i> <span>Pelatihan Berbasis Kompetensi.</span></li>
                            <li><i class="bi bi-check-circle"></i> <span>Sebagai Media untuk Link and Match antara Dunia Pendidikan dan Dunia Industri  (DUDI) untuk membentuk SDM terampil siap kerja.</span></li>
                            <li><i class="bi bi-check-circle"></i> <span>Mitra Terpecaya Anda Dalam Pengembangan SDM yang Berkelanjutan.</span></li>
                        </ul>
                      </div>

                    

                    <div class="col-lg-6 about-images" data-aos="fade-up" data-aos-delay="200">
                        <div class="about-grid">
                            <div class="grid-big">
                                <img src="{{ asset('newfront') }}/assets/img/about-company-11.webp" alt="Penyerahan kenang-kenangan kerja sama Trilogika Edutama" width="714" height="1083" loading="lazy" decoding="async">
                            </div>
                            <div class="grid-small">
                                <img src="{{ asset('newfront') }}/assets/img/about-company-22.webp" alt="Workshop pelatihan bersama peserta Trilogika Edutama" width="663" height="537" loading="lazy" decoding="async">
                                <img src="{{ asset('newfront') }}/assets/img/about-company-33.webp" alt="Foto bersama peserta kegiatan Trilogika Edutama" width="663" height="534" loading="lazy" decoding="async">
                            </div>
                        </div>
                    </div>

                </div>

            </div>
        </section>
        <!-- /About Section -->
        <!-- More Features Section -->
        <section id="more-features" class="more-features section">
            <div class="container">

                <div class="row align-items-center gy-4">

                    <!-- KIRI: TEXT -->
                    <div class="col-lg-6 d-flex flex-column justify-content-center"
                        data-aos="fade-up" data-aos-delay="100">

                        <h3>Wujudkan Kompetensi Anda Bersama Trilogika Edutama</h3>
                        <p style="text-align: justify; font-size:16px">
                            Di Trilogika Edutama, Anda akan belajar dari instruktur yang berpengalaman dan kompeten di bidangnya. Kami menyediakan berbagai program pelatihan yang dirancang untuk memenuhi kebutuhan industri dan individu yang ingin meningkatkan daya saing di dunia kerja.
                        </p>

                        <div class="row gy-4">

                            <div class="col-lg-6 icon-box d-flex">
                                <i class="bi bi-easel flex-shrink-0"></i>
                                <div>
                                    <h4>Pelatihan Berbasis Kompetensi</h4>
                                    <p style="text-align: justify; font-size:16px">Program pelatihan kami dirancang sesuai dengan Standar Kompetensi Kerja Nasional
                                        Indonesia (SKKNI)</p>
                                </div>
                            </div>

                            <div class="col-lg-6 icon-box d-flex">
                                <i class="bi bi-patch-check flex-shrink-0"></i>
                                <div>
                                    <h4>Sertifikasi BNSP Resmi</h4>
                                    <p style="text-align: justify; font-size:16px">Dapatkan sertifikasi kompetensi yang diakui secara nasional dan meningkatkan
                                        kredibilitas Anda di
                                        dunia kerja.</p>
                                </div>
                            </div>

                            <div class="col-lg-6 icon-box d-flex">
                                <i class="bi bi-person-check flex-shrink-0"></i>
                                <div>
                                    <h4>Instruktur Berpengalaman</h4>
                                    <p style="text-align: justify; font-size:16px">Belajar dari instruktur yang ahli di bidangnya dan memiliki pengalaman praktis di
                                        industri.</p>
                                </div>
                            </div>

                            <div class="col-lg-6 icon-box d-flex">
                                <i class="bi bi-bag-check flex-shrink-0"></i>
                                <div>
                                    <h4>Fasilitas Lengkap</h4>
                                    <p style="text-align: justify; font-size:16px">Nikmati lingkungan belajar yang nyaman dan dilengkapi dengan fasilitas pelatihan
                                        yang mendukung proses pembelajaran.</p>
                                </div>
                            </div>

                        </div>
                    </div>

                    <!-- KANAN: IMAGE -->
                    <div class="col-lg-6 text-center" data-aos="fade-up" data-aos-delay="200">
                        <img src="{{ asset('newfront') }}/assets/img/features-33.webp"
                            class="img-fluid rounded"
                            alt="Foto bersama peserta bimbingan teknis Trilogika Edutama"
                            width="932" height="796" loading="lazy" decoding="async">
                    </div>

                </div>

            </div>

        </section>
        <!-- /More Features Section -->

        {{-- coba start --}}
        <section id="clients" class="clients section">
            <div class="container section-title" data-aos="fade-up">
                <h2>Partner kami</h2>
                <p>Kerja Sama dengan beberapa mitra kami</p>
            </div>

            <div class="container-fluid overflow-hidden" data-aos="fade-up">

                <!-- ROW ATAS (KE KIRI) -->
                <div class="marquee marquee-left">
                    <div class="marquee-track">
                        @foreach($partners as $partner)
                            <div class="client-logo">
                                <img src="{{ img_url('image/partner/'.$partner->image) }}"
                                    alt="{{ $partner->title }}" loading="lazy" decoding="async">
                            </div>
                        @endforeach

                        {{-- duplicate untuk infinite --}}
                        @foreach($partners as $partner)
                            <div class="client-logo">
                                <img src="{{ img_url('image/partner/'.$partner->image) }}"
                                    alt="{{ $partner->title }}" loading="lazy" decoding="async">
                            </div>
                        @endforeach
                    </div>
                </div>

                <!-- ROW BAWAH (KE KANAN) -->
                <div class="marquee marquee-right mt-4">
                    <div class="marquee-track">
                        @foreach($partners as $partner)
                            <div class="client-logo">
                                <img src="{{ img_url('image/partner/'.$partner->image) }}"
                                    alt="{{ $partner->title }}" loading="lazy" decoding="async">
                            </div>
                        @endforeach

                        {{-- duplicate --}}
                        @foreach($partners as $partner)
                            <div class="client-logo">
                                <img src="{{ img_url('image/partner/'.$partner->image) }}"
                                    alt="{{ $partner->title }}" loading="lazy" decoding="async">
                            </div>
                        @endforeach
                    </div>
                </div>

            </div>
        </section>
        {{-- coba end --}}

        <!-- /Clients Section -->

        <!-- Faq Section -->
        <section id="faq" class="faq section">

            <!-- Section Title -->
            <div class="container section-title" data-aos="fade-up">
                <h2>Frequently Asked Questions</h2>
            </div><!-- End Section Title -->

            <div class="container">

                <div class="row justify-content-center">

                    <div class="col-lg-10" data-aos="fade-up" data-aos-delay="100">

                        <div class="faq-container">

                            @foreach ($faqs as $faq)
                                <div class="faq-item">
                                    <h3>{{ $faq['q'] }}</h3>
                                    <div class="faq-content">
                                        <p>{!! $faq['a'] !!}</p>
                                    </div>
                                    <i class="faq-toggle bi bi-chevron-right"></i>
                                </div><!-- End Faq item-->
                            @endforeach

                        </div>

                    </div><!-- End Faq Column-->

                </div>

            </div>

        </section><!-- /Faq Section -->

    </main>
@endsection
