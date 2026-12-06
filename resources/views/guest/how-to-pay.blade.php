@extends('layouts.front.main')
@php
    // Meta Pixel: PageView untuk halaman bantuan pembayaran
    $metaPixelEvent = 'PageView';
    $metaPixelData = [
        'page_type' => 'help',
        'page_title' => 'Cara Pembayaran',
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
                        <li class="current">Cara Pembayaran</li>
                    </ol>
                </nav>
            </div>
        </div>

<div class="container py-4 py-md-5">
    <!-- Metode Pembayaran -->
    <div class="mb-4" data-aos="fade-up">
        <div class="container section-title" data-aos="fade-up">
                    <h1 class="fw-bold">Metode Pembayaran</h1>
                    <h5>Pilih metode pembayaran yang tersedia sesuai kenyamanan Anda.</h5>
        </div>

        <!-- Transfer Bank -->
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center" style="cursor:pointer;" data-bs-toggle="collapse" data-bs-target="#bankCollapse">
                    <span class="fw-semibold">Transfer Bank (Mandiri, BNI, BCA, ATM Bersama, BPD DIY)</span>
                    <i class="bi bi-chevron-down"></i>
                </div>
                <div id="bankCollapse" class="collapse">
                    <hr class="my-3">
                    <div class="row row-cols-2 row-cols-md-4 g-3">
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-mandiri.png') }}" class="img-fluid" alt="Mandiri" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-bni.png') }}" class="img-fluid" alt="BNI" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-bca.webp') }}" class="img-fluid" alt="BCA" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-atmbersama.webp') }}" class="img-fluid" alt="ATM Bersama" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/bpd-diy.webp') }}" class="img-fluid" alt="BPD DIY" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- E-Wallet & QRIS -->
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center" style="cursor:pointer;" data-bs-toggle="collapse" data-bs-target="#ewalletCollapse">
                    <span class="fw-semibold">E-Wallet & QRIS (QRIS, GoPay, ShopeePay, DANA, Jenius, OVO)</span>
                    <i class="bi bi-chevron-down"></i>
                </div>
                <div id="ewalletCollapse" class="collapse">
                    <hr class="my-3">
                    <div class="row row-cols-2 row-cols-md-3 g-3">
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-qris.png') }}" class="img-fluid" alt="QRIS" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-gopay.webp') }}" class="img-fluid" alt="GoPay" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-shopeepay.webp') }}" class="img-fluid" alt="ShopeePay" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-dana.webp') }}" class="img-fluid" alt="DANA" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-jenius.webp') }}" class="img-fluid" alt="Jenius" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                        <div class="col text-center">
                            <div class="border rounded p-2">
                                <img src="{{ asset('newfront/assets/img/bank/logo-ovo.webp') }}" class="img-fluid" alt="OVO" style="max-height:40px;" loading="lazy" decoding="async">
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Virtual Account removed (automatic) -->
    </div>

    <!-- Langkah-Langkah Pembayaran -->
    <div class="mb-4" data-aos="fade-up" data-aos-delay="50">
        <h2 class="h5 mb-3">Langkah-Langkah Pembayaran</h2>

        @php
            $steps = [
                ['title' => 'Pilih Program & Klik Daftar', 'desc' => "Pilih program pelatihan yang Anda inginkan dan klik tombol 'Daftar Sekarang'."],
                ['title' => 'Isi Data Peserta', 'desc' => 'Lengkapi formulir pendaftaran dengan data diri yang valid dan benar'],
                ['title' => 'Pilih Metode Pembayaran', 'desc' => 'Pilih salah satu metode pembayaran yang tersedia sesuai kenyamanan Anda'],
                ['title' => 'Lakukan Pembayaran', 'desc' => 'Ikuti instruksi pembayaran sesuai metode yang dipilih dan selesaikan transaksi'],
                ['title' => 'Konfirmasi Otomatis', 'desc' => 'Sistem akan otomatis mengkonfirmasi pembayaran Anda dalam hitungan menit'],
                ['title' => 'Akses Kelas', 'desc' => 'Admin akan menghubungi Anda untuk detail pelaksanaan kelas'],
            ];
        @endphp

        <div class="d-flex flex-column gap-3">
            @foreach($steps as $i => $step)
            <div class="card border-0 shadow-sm">
                <div class="card-body d-flex align-items-start gap-3">
                    <div class="rounded-circle bg-danger text-white fw-bold d-inline-flex align-items-center justify-content-center" style="width:36px;height:36px;">{{ $i+1 }}</div>
                    <div>
                        <div class="fw-semibold">{{ $step['title'] }}</div>
                        <div class="text-muted">{{ $step['desc'] }}</div>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
    </div>

    <div class="mb-4" data-aos="fade-up" data-aos-delay="100">
        <h2 class="h5 mb-3">Informasi Penting</h2>
        <div class="row g-3">
            <div class="col-12 col-md-4">
                <div class="card border-0 shadow-sm h-100 text-center">
                    <div class="card-body d-flex flex-column align-items-center">
                        <div class="rounded-circle d-flex align-items-center justify-content-center mb-3" style="width:64px;height:64px;background-color:rgba(220,53,69,.08);">
                            <i class="bi bi-clock" style="color:#dc3545;font-size:28px;"></i>
                        </div>
                        <div class="fw-semibold mb-2">Batas Waktu Pembayaran</div>
                        <div class="text-muted">Selesaikan pembayaran dalam 1x24 jam setelah melakukan pendaftaran untuk mengamankan tempat kelas Anda.</div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card border-0 shadow-sm h-100 text-center">
                    <div class="card-body d-flex flex-column align-items-center">
                        <div class="rounded-circle d-flex align-items-center justify-content-center mb-3" style="width:64px;height:64px;background-color:rgba(25,135,84,.08);">
                            <i class="bi bi-shield-check" style="color:#198754;font-size:28px;"></i>
                        </div>
                        <div class="fw-semibold mb-2">Keamanan Transaksi</div>
                        <div class="text-muted">Semua transaksi pembayaran dilindungi dengan enkripsi SSL 256-bit untuk keamanan maksimal.</div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-md-4">
                <div class="card border-0 shadow-sm h-100 text-center">
                    <div class="card-body d-flex flex-column align-items-center">
                        <div class="rounded-circle d-flex align-items-center justify-content-center mb-3" style="width:64px;height:64px;background-color:rgba(13,110,253,.08);">
                            <i class="bi bi-exclamation-circle" style="color:#0d6efd;font-size:28px;"></i>
                        </div>
                        <div class="fw-semibold mb-2">Konfirmasi Manual</div>
                        <div class="text-muted">Jika pembayaran tidak terkonfirmasi otomatis dalam 2 jam, silakan hubungi customer service kami.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="mb-4" data-aos="fade-up" data-aos-delay="150">
        <h2 class="h5 mb-3">Pertanyaan Seputar Pembayaran</h2>
        <div class="accordion" id="paymentFAQ">
            <div class="accordion-item">
                <h2 class="accordion-header" id="faq1">
                    <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#faq1Collapse" aria-expanded="true" aria-controls="faq1Collapse">
                        Berapa lama konfirmasi pembayaran?
                    </button>
                </h2>
                <div id="faq1Collapse" class="accordion-collapse collapse show" aria-labelledby="faq1" data-bs-parent="#paymentFAQ">
                    <div class="accordion-body text-muted">
                        Pembayaran melalui e-wallet biasanya dikonfirmasi secara otomatis dalam 5-10 menit. Untuk transfer bank, konfirmasi membutuhkan waktu maksimal 2 jam di hari kerja.
                    </div>
                </div>
            </div>
            <div class="accordion-item">
                <h2 class="accordion-header" id="faq3">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq3Collapse" aria-expanded="false" aria-controls="faq3Collapse">
                        Bagaimana jika pembayaran gagal?
                    </button>
                </h2>
                <div id="faq3Collapse" class="accordion-collapse collapse" aria-labelledby="faq3" data-bs-parent="#paymentFAQ">
                    <div class="accordion-body text-muted">
                        Jika pembayaran gagal, Anda dapat menghubungi customer service kami di <a href="{{ wa_url() }}">{{ phone_display(wa_number()) }}</a> untuk bantuan.
                    </div>
                </div>
            </div>
            <div class="accordion-item">
                <h2 class="accordion-header" id="faq4">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq4Collapse" aria-expanded="false" aria-controls="faq4Collapse">
                        Apa bisa DP?
                    </button>
                </h2>
                <div id="faq4Collapse" class="accordion-collapse collapse" aria-labelledby="faq4" data-bs-parent="#paymentFAQ">
                    <div class="accordion-body text-muted">
                        Bisa, tapi tidak semua kelas menyediakan opsi DP. Silakan hubungi customer service untuk ketersediaan DP pada kelas yang Anda pilih.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="bg-primary-subtle border border-primary-subtle rounded-3 p-4" data-aos="fade-up" data-aos-delay="200">
        <div class="text-center">
            <div class="fw-semibold mb-2">Butuh Bantuan dengan Pembayaran?</div>
            <div class="text-muted mb-3">Tim customer service kami siap membantu Anda 24/7</div>
            <div class="d-flex flex-column flex-md-row justify-content-center gap-2">
                <a class="btn btn-primary" href="{{ wa_url() }}" target="_blank" rel="noopener">
                    <i class="bi bi-whatsapp me-1"></i> WhatsApp: {{ phone_display(wa_number()) }}
                </a>
                <a class="btn btn-outline-primary" href="mailto:info@trilogikaedutama.id">
                    <i class="bi bi-envelope me-1"></i> Email: info@trilogikaedutama.id
                </a>
            </div>
        </div>
    </div>
</div>
 </main>
@endsection
