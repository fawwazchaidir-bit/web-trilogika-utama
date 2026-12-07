@extends('layouts.front.main')
@php
    // Meta Pixel: PageView untuk halaman bantuan
    $metaPixelEvent = 'PageView';
    $metaPixelData = [
        'page_type' => 'help',
        'page_title' => 'Cara Pendaftaran',
    ];
@endphp

@section('content')
    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">
                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li class="current">Cara Pendaftaran</li>
                    </ol>
                </nav>
            </div>
        </div>
        
        <!-- End Page Title -->

        <!-- Registration Steps Section -->
        <section class="section">
            <div class="container section-title" data-aos="fade-up">
                    <h1 class="fw-bold">Bergabung dengan Trilogika Edutama sangat mudah!</h1>
                    <h5>Ikuti langkah-langkah sederhana berikut untuk memulai perjalanan pembelajaran Anda bersama kami.</h5>
            </div>

            <div class="container">
                <!-- Registration Steps -->
                <div class="row mb-5">
                    <div class="col-12">
                        <h3 class="mb-4">Langkah Pendaftaran</h3>
                    </div>
                </div>

                <!-- Step 1 (was Step 2) -->
                <div class="row mb-4" data-aos="fade-up" data-aos-delay="100">
                    <div class="col-12">
                        <div class="card border-0 shadow-sm">
                            <div class="card-body p-4">
                                <div class="d-flex align-items-start">
                                    <div class="flex-shrink-0 me-3">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center"
                                             style="width: 60px; height: 60px; background-color: #34A853;">
                                            <i class="bi bi-file-earmark-text-fill text-white fs-4"></i>
                                        </div>
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <h5 class="mb-0">Langkah 1</h5>
                                            <span class="badge bg-danger">Pilih Program</span>
                                        </div>
                                        <p class="text-muted mb-0">Jelajahi berbagai program pelatihan kami dan pilih yang sesuai dengan kebutuhan Anda.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Step 2 (registration data) -->
                <div class="row mb-4" data-aos="fade-up" data-aos-delay="200">
                    <div class="col-12">
                        <div class="card border-0 shadow-sm">
                            <div class="card-body p-4">
                                <div class="d-flex align-items-start">
                                    <div class="flex-shrink-0 me-3">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center"
                                             style="width: 60px; height: 60px; background-color: #4285F4;">
                                            <i class="bi bi-person-plus-fill text-white fs-4"></i>
                                        </div>
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <h5 class="mb-0">Langkah 2</h5>
                                            <span class="badge bg-danger">Daftar</span>
                                        </div>
                                        <p class="text-muted mb-0">Daftar dengan mengisi formulir pendaftaran data diri.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Step 3 -->
                <div class="row mb-4" data-aos="fade-up" data-aos-delay="300">
                    <div class="col-12">
                        <div class="card border-0 shadow-sm">
                            <div class="card-body p-4">
                                <div class="d-flex align-items-start">
                                    <div class="flex-shrink-0 me-3">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center"
                                             style="width: 60px; height: 60px; background-color: #FBBC04;">
                                            <i class="bi bi-credit-card-fill text-white fs-4"></i>
                                        </div>
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <h5 class="mb-0">Langkah 3</h5>
                                            <span class="badge bg-danger">Lakukan Pembayaran</span>
                                        </div>
                                        <p class="text-muted mb-0">Pilih metode pembayaran yang tersedia (Transfer Bank, E-wallet, atau QRIS) dan selesaikan transaksi dengan aman.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Step 4 (confirmation) -->
                <div class="row mb-5" data-aos="fade-up" data-aos-delay="400">
                    <div class="col-12">
                        <div class="card border-0 shadow-sm">
                            <div class="card-body p-4">
                                <div class="d-flex align-items-start">
                                    <div class="flex-shrink-0 me-3">
                                        <div class="rounded-circle d-flex align-items-center justify-content-center"
                                             style="width: 60px; height: 60px; background-color: #EA4335;">
                                            <i class="bi bi-check-circle-fill text-white fs-4"></i>
                                        </div>
                                    </div>
                                    <div class="flex-grow-1">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <h5 class="mb-0">Langkah 4</h5>
                                            <span class="badge bg-danger">Konfirmasi</span>
                                        </div>
                                        <p class="text-muted mb-0">Anda akan mendapatkan konfirmasi dari admin via WhatsApp setelah pendaftaran/pembayaran diproses.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Requirements Section -->
                <div class="row mb-5" data-aos="fade-up">
                    <div class="col-12">
                        <div class="card border-0 shadow-sm bg-light">
                            <div class="card-body p-4">
                                <h4 class="mb-4">Persyaratan Pendaftaran</h4>
                                <p class="mb-3">Pastikan Anda memiliki dokumen dan informasi berikut sebelum mendaftar:</p>
                                <ul class="list-unstyled">
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Email aktif yang valid
                                    </li>
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Nomor telepon/WhatsApp
                                    </li>
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Alamat
                                    </li>
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Jenjang pendidikan terakhir
                                    </li>
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Pekerjaan / Profesi
                                    </li>
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Instansi (jika ada)
                                    </li>
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Metode pembayaran (Transfer Bank, E-wallet, atau QRIS)
                                    </li>
                                    <li class="mb-2">
                                        <i class="bi bi-check-circle-fill text-danger me-2"></i>
                                        Identitas diri sesuai KTP
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- CTA Button -->
                <div class="row mb-5" data-aos="fade-up">
                    <div class="col-12 text-center">
                        <a href="{{ route('page.category.program', 'pelatihan-berbasis-kompetensi') }}" class="btn btn-primary btn-lg px-5 py-3">
                                    <i class="bi bi-person-plus me-2"></i>Daftar Sekarang
                                </a>
                    </div>
                </div>

                <!-- FAQ Section -->
                <div class="row" data-aos="fade-up">
                    <div class="col-12">
                        <h3 class="mb-4">Pertanyaan yang Sering Diajukan</h3>

                        <div class="accordion" id="faqAccordion">
                            <!-- FAQ 1 -->
                            <div class="accordion-item border-0 shadow-sm mb-3">
                                <h2 class="accordion-header">
                                    <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#faq1">
                                        <strong>Berapa lama proses pendaftaran?</strong>
                                    </button>
                                </h2>
                                <div id="faq1" class="accordion-collapse collapse show" data-bs-parent="#faqAccordion">
                                    <div class="accordion-body">
                                        Proses pendaftaran hanya membutuhkan waktu 5-10 menit. Setelah pembayaran dikonfirmasi, Anda dapat langsung mengakses program.
                                    </div>
                                </div>
                            </div>

                            <!-- FAQ 2 -->
                            <div class="accordion-item border-0 shadow-sm mb-3">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq2">
                                        <strong>Apakah saya bisa mendaftar lebih dari satu program?</strong>
                                    </button>
                                </h2>
                                <div id="faq2" class="accordion-collapse collapse" data-bs-parent="#faqAccordion">
                                    <div class="accordion-body">
                                        Ya, Anda dapat mendaftar untuk beberapa program sekaligus. Setiap program akan muncul di dashboard Anda.
                                    </div>
                                </div>
                            </div>

                            <!-- FAQ 3 -->
                            <div class="accordion-item border-0 shadow-sm mb-3">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq3">
                                        <strong>Bagaimana cara pembayaran?</strong>
                                    </button>
                                </h2>
                                <div id="faq3" class="accordion-collapse collapse" data-bs-parent="#faqAccordion">
                                    <div class="accordion-body">
                                        Kami menerima berbagai metode pembayaran termasuk transfer bank, e-wallet (GoPay, OVO, DANA), dan QRIS.
                                    </div>
                                </div>
                            </div>

                            <!-- FAQ 4 -->
                            <div class="accordion-item border-0 shadow-sm mb-3">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq4">
                                        <strong>Berapa lama durasi penerbitan sertifikat kompetensi BNSP?</strong>
                                    </button>
                                </h2>
                                <div id="faq4" class="accordion-collapse collapse" data-bs-parent="#faqAccordion">
                                    <div class="accordion-body">
                                        Dalam rentang waktu 3-4 minggu setelah uji kompetensi dan dinyatakan kompeten oleh asesor.
                                    </div>
                                </div>
                            </div>

                            <!-- FAQ 5 -->
                            <div class="accordion-item border-0 shadow-sm mb-3">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq5">
                                        <strong>Apakah bisa In House Training?</strong>
                                    </button>
                                </h2>
                                <div id="faq5" class="accordion-collapse collapse" data-bs-parent="#faqAccordion">
                                    <div class="accordion-body">
                                        Bisa, silahkan hubungi Trilogika Edutama di nomor berikut: <a href="{{ wa_url() }}">{{ phone_display(wa_number()) }}</a>.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Contact Support -->
                <div class="row mt-5" data-aos="fade-up">
                    <div class="col-12">
                            <div class="alert alert-info d-flex align-items-center" role="alert">
                            <i class="bi bi-info-circle-fill me-3 fs-4"></i>
                            <div>
                                Masih ada pertanyaan? Hubungi tim support kami di
                                <a href="mailto:{{ config('contact.email') }}" class="alert-link">{{ config('contact.email') }}</a>
                                atau melalui WhatsApp di
                                <a href="{{ wa_url() }}" class="alert-link">{{ phone_display(wa_number()) }}</a>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </section><!-- End Registration Steps Section -->

    </main>
@endsection
