@extends('layouts.front.main')
@php
    // Meta Pixel: Contact event untuk halaman kontak/bantuan
    $metaPixelEvent = 'Contact';
    $metaPixelData = [
        'page_type' => 'contact',
        'page_title' => 'Kontak Kami',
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
                        <li class="current">Kontak</li>
                    </ol>
                </nav>
            </div>
        </div>

        <!-- End Page Title -->

        <!-- Contact Section -->
        <section id="contact" class="contact section">

            <div class="container section-title" data-aos="fade-up">
                    <h2 class="fw-bold">Hubungi Kami</h2>
                    <h5>Kami siap membantu Anda. Silakan hubungi kami melalui informasi kontak di bawah atau isi
                                formulir untuk mengirimkan pesan langsung kepada kami.</h5>
            </div>

            <div class="container" data-aos="fade-up" data-aos-delay="100">
                <div class="row gy-4">
                    <!-- Contact Info Cards -->
                    <div class="col-lg-4">
                        <div class="info-item d-flex flex-column align-items-center text-center" data-aos="fade-up" data-aos-delay="200">
                            <i class="bi bi-geo-alt flex-shrink-0"></i>
                            <div>
                                <h3>Alamat</h3>
                                <p>Jl. Kabupaten, Jambon 01/21, Trihanggo, Gamping, Sleman, Yogyakarta 55291</p>
                            </div>
                        </div><!-- End Info Item -->

                        <div class="info-item d-flex flex-column align-items-center text-center" data-aos="fade-up" data-aos-delay="300">
                            <i class="bi bi-telephone flex-shrink-0"></i>
                            <div>
                                <h3>Hubungi Kami</h3>
                                <p><a href="tel:+6285701246319">+62 857-0124-6319</a></p>
                            </div>
                        </div><!-- End Info Item -->

                        <div class="info-item d-flex flex-column align-items-center text-center" data-aos="fade-up" data-aos-delay="400">
                            <i class="bi bi-envelope flex-shrink-0"></i>
                            <div>
                                <h3>Email</h3>
                                <p><a href="mailto:info@trilogikaedutama.id">info@trilogikaedutama.id</a></p>
                            </div>
                        </div><!-- End Info Item -->
                    </div>

                    <!-- Contact Form -->
                    <div class="col-lg-8">
                        <form action="#" method="post" class="php-email-form" data-aos="fade-up" data-aos-delay="200">
                            <div class="row gy-4">
                                <div class="col-md-6">
                                    <input type="text" name="name" class="form-control" placeholder="Nama Anda"
                                        required>
                                </div>
                                <div class="col-md-6 ">
                                    <input type="email" class="form-control" name="email" placeholder="Email Anda"
                                        required>
                                </div>
                                <div class="col-md-12">
                                    <input type="text" class="form-control" name="subject" placeholder="Subjek"
                                        required>
                                </div>
                                <div class="col-md-12">
                                    <textarea class="form-control" name="message" rows="6" placeholder="Pesan Anda"
                                        required></textarea>
                                </div>
                                <div class="col-md-12 text-center">
                                    <div class="loading">Loading</div>
                                    <div class="error-message"></div>
                                    <div class="sent-message">Pesan Anda telah dikirim. Terima kasih!</div>
                                    <button type="submit" class="btn btn-primary">Kirim Pesan</button>
                                </div>
                            </div>
                        </form>
                    </div><!-- End Contact Form -->

                </div>
            </div>
        </section><!-- End Contact Section -->

        <!-- Maps Section -->
        <section id="maps" class="maps section light-background">
            <div class="container-fluid p-0" data-aos="fade-up">
                <iframe
                    src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3953.143854955198!2d110.32859587450912!3d-7.7745667771267195!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x2e7a5926ebf3cd91%3A0x84837300a36becd1!2sTrilogika%20Edutama!5e0!3m2!1sid!2sid!4v1698207752831!5m2!1sid!2sid"
                    style="border:0; width: 100%; height: 450px;" allowfullscreen="" loading="lazy"
                    referrerpolicy="no-referrer-when-downgrade"></iframe>
            </div>
        </section><!-- End Maps Section -->

    </main>
@endsection
