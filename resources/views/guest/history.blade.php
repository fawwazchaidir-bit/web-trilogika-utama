@extends('layouts.front.main')



@section('content')
    <!-- Custom CSS -->
    <style>
        /* ===== SECTION TITLE ===== */
        .vm-title {
            font-size: 24px;
            text-align: center;
            margin-bottom: 48px;
        }

        .vm-title h1,
        .vm-title h2 {
            font-weight: 700;
        }

        .vm-divider {
            width: 60px;
            height: 3px;
            background: #c5161d;
            margin: 12px auto 0;
            border-radius: 2px;
        }

        .section-title h1,
        .section-title h2 {
            text-align: center;
            font-weight: 800;
            position: relative;
            display: inline-block;
            padding-bottom: 12px;
        }

        .section-title h1::after,
        .section-title h2::after {
            content: '';
            width: 48px;
            height: 3px;
            background: #c5161d;
            position: absolute;
            left: 50%;
            bottom: 0;
            transform: translateX(-50%);
            border-radius: 2px;
        }

        /* ===== QUOTE BOX ===== */
        .quote-box {
            background: linear-gradient(135deg, #8C1007, #430602);
            color: #fff;
            border-radius: 20px;
            padding: 80px;
        }

        .quote-box blockquote {
            font-size: 1.3rem;
            text-align: justify;
            line-height: 1.8;
            margin: 0;
        }

        .quote-author {
            font-size: 20px;
            display: flex;
            align-items: center;
            gap: 14px;
            margin-top: 24px;
        }

        .quote-author img {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            object-fit: cover;
            border: 1px solid rgba(255, 255, 255, .6);
        }

        /* TABLET */
        @media (max-width: 992px) {
            .quote-box {
                padding: 48px;
            }

            .quote-box blockquote {
                font-size: 1.1rem;
                text-align: justify;
            }
        }

        /* MOBILE */
        @media (max-width: 576px) {
            .quote-box {
                padding: 24px;
                border-radius: 16px;
            }

            .quote-box blockquote {
                font-size: 1rem;
                line-height: 1.7;
                text-align: justify;
                /* lebih enak dibaca di mobile */
            }

            .quote-author {
                font-size: 14px;
                gap: 10px;
                margin-top: 16px;
            }

            .quote-author img {
                width: 44px;
                height: 44px;
            }
        }

        /* ===== HISTORY CARD ===== */
        .history-card {
            background: #fff;
            border-radius: 16px;
            padding: 24px;
            border: 1px solid #eee;
            box-shadow: 0 8px 24px rgba(0, 0, 0, .05);
            height: 100%;
            display: flex;
            flex-direction: column;
        }

        .history-header {
            margin-bottom: 8px;
        }

        .history-dots {
            display: flex;
            gap: 6px;
            margin-bottom: 8px;
        }

        .history-dots span {
            width: 6px;
            height: 6px;
            background: #8C1007;
            border-radius: 50%;
        }

        .history-year {
            font-size: 40px;
            font-weight: 600;
            color: #8C1007;
        }

        .history-title {
            font-size: 20px;
            font-weight: 600;
            margin-bottom: 20px;
        }

        .history-card p {
            font-size: 16px;
            font-weight: 500;
            line-height: 1.7;
            text-align: justify
        }

        /* IMAGE PLACEHOLDER STYLE */
        .history-image {
            background: #e6e6e6;
            border-radius: 12px;
            margin-top: auto;
            height: 340px;
            overflow: hidden;
        }

        .history-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
    </style>

    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">
                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li class="current">Sejarah Perusahaan</li>
                    </ol>
                </nav>
            </div>
        </div>

        <!-- Sejarah Section -->
        <section class="history-page py-5">

            <!-- Section Title -->
            <div class="vm-title" data-aos="fade-up">
                <h1>Sejarah Perusahaan</h1>
                <div class="vm-divider"></div>
            </div>

            <!-- Quote -->

            <div class="container mb-5">
                <div class="quote-box" data-aos="fade-up">

                    <blockquote>
                        "Perjalanan adalah petualangan yang membawa kita melintasi beragam
                        pengalaman dan tantangan, mencakup lebih dari sekadar perpindahan
                        dari satu tempat ke tempat lainnya. Ia adalah sebuah proses
                        pembelajaran yang memperluas pandangan, merangsang pertumbuhan
                        pribadi, dan membuka pintu ke dunia yang luas.”
                    </blockquote>

                    <div class="quote-author">
                        <img src="{{ asset('newfront') }}/assets/img/Hazwan.webp" alt="Hazwan Iskandar Jaya, Founder Trilogika Edutama" width="60" height="60" loading="lazy" decoding="async">
                        <div>
                            <strong>Hazwan Iskandar Jaya, S.P., M.M., CMT-ASEAN</strong><br>
                            <small>Founder of Trilogika Edutama</small>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Vertical Timeline -->

            <div class="container">
                <div class="row g-4">


                    <div class="col-lg-6" data-aos="fade-right">
                        <div class="history-card">

                            <div class="history-header">
                                <div class="history-dots">
                                    <span></span><span></span>
                                </div>
                                <div class="history-year">2001</div>
                                <div class="history-title">Yayasan Bhakti Bangsa</div>
                            </div>

                            <p>
                                Yayasan Bhakti Bangsa adalah lembaga sosial yang berdiri pada tahun
                                2001 dengan fokus pada bidang sosial dan kemanusiaan.
                            </p>

                            <div class="history-image">
                                <img src="{{ asset('image/history/yayasanbhakti.webp') }}" alt="Yayasan Bhakti Bangsa, berdiri 2001" width="960" height="641" loading="lazy" decoding="async">
                            </div>

                        </div>
                    </div>

                    <!-- 2019 -->

                    <div class="col-lg-6" data-aos="fade-left">
                        <div class="history-card">

                            <div class="history-header">
                                <div class="history-dots">
                                    <span></span><span></span>
                                </div>
                                <div class="history-year">2019</div>
                                <div class="history-title">Trilogika Edutama</div>
                            </div>

                            <p>
                                Lembaga Pendidikan Vokasi dan Pelatihan Ketenagakerjaan yang
                                berkembang dari Yayasan Bhakti Bangsa.
                            </p>

                            <div class="history-image">
                                <img src="{{ asset('image/history/trilogika.webp') }}" alt="Trilogika Edutama, berdiri 2019" width="960" height="640" loading="lazy" decoding="async">
                            </div>

                        </div>
                    </div>

                    <!-- 2022 -->

                    <div class="col-lg-6" data-aos="fade-right">
                        <div class="history-card">

                            <div class="history-header">
                                <div class="history-dots">
                                    <span></span><span></span>
                                </div>
                                <div class="history-year">2022</div>
                                <div class="history-title">LSP Pariwisata Indo Nusa</div>
                            </div>

                            <p>
                                LSP Pariwisata Indo Nusa adalah Lembaga Sertifikasi Profesi yang berdiri untuk memastikan
                                kompetensi individu dibidang Pariwisata secara menyeluruh (Perhotelan, Restoran,
                                Kepemanduan, MICE, Desa Wisata, dll) melalui mekanisme dari Badan Nasional Sertifikasi
                                Profesi (BNSP).
                            </p>

                            <div class="history-image">
                                <img src="{{ asset('image/history/lsppin.webp') }}" alt="LSP Pariwisata Indo Nusa, berdiri 2022" width="960" height="640" loading="lazy" decoding="async">
                            </div>

                        </div>
                    </div>

                    <!-- 2024 -->

                    <div class="col-lg-6" data-aos="fade-left">
                        <div class="history-card">

                            <div class="history-header">
                                <div class="history-dots">
                                    <span></span><span></span>
                                </div>
                                <div class="history-year">2024</div>
                                <div class="history-title">Trilogika Academy</div>
                            </div>

                            <p>
                                Trilogika Academy adalah lembaga pelatihan yang berfokus pada peningkatan keterampilan
                                masyarakat Indonesia.
                            </p>

                            <div class="history-image">
                                <img src="{{ asset('image/history/trilogika.webp') }}" alt="Trilogika Academy, berdiri 2024" width="960" height="640" loading="lazy" decoding="async">
                            </div>

                        </div>
                    </div>

                </div>
            </div>

        </section>


    </main>
@endsection
