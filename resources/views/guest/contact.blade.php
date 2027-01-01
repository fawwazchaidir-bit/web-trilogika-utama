@extends('layouts.front.main')
{{-- Meta Pixel: halaman ini hanya mengirim PageView (otomatis). Event `Contact` dikirim dari JS saat pengunjung
     menekan "Kirim via WhatsApp", bukan saat halaman dibuka dan bukan `Lead` (Lead khusus pendaftaran program). --}}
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
                    <h1 class="fw-bold">Hubungi Kami</h1>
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
                                <p>Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291</p>
                            </div>
                        </div><!-- End Info Item -->

                        <div class="info-item d-flex flex-column align-items-center text-center" data-aos="fade-up" data-aos-delay="300">
                            <i class="bi bi-telephone flex-shrink-0"></i>
                            <div>
                                <h3>Hubungi Kami</h3>
                                <p><a href="tel:+{{ phone_number() }}">{{ phone_display() }}</a></p>
                            </div>
                        </div><!-- End Info Item -->

                        <div class="info-item d-flex flex-column align-items-center text-center" data-aos="fade-up" data-aos-delay="400">
                            <i class="bi bi-envelope flex-shrink-0"></i>
                            <div>
                                <h3>Email</h3>
                                <p><a href="mailto:{{ config('contact.email') }}">{{ config('contact.email') }}</a></p>
                            </div>
                        </div><!-- End Info Item -->
                    </div>

                    <!-- Contact Form -->
                    <div class="col-lg-8">
                        {{-- Formulir kontak: pesan diteruskan ke WhatsApp admisi (nomor di config/contact.php), sama dengan widget chat.
                             Sebelumnya action="#" dan tidak ada yang menerima pesan, sehingga lead hilang. --}}
                        <form id="contactForm" action="{{ wa_url() }}" method="get" target="_blank" data-aos="fade-up" data-aos-delay="200">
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
                                    <div id="contactSent" class="alert alert-success d-none" role="status">
                                        WhatsApp dibuka dengan pesan Anda. Tekan <strong>Kirim</strong> di WhatsApp agar tim admisi menerimanya.
                                        Jika tidak terbuka, <a id="contactSentLink" href="{{ wa_url() }}" target="_blank" rel="noopener">klik di sini</a>.
                                    </div>
                                    <button type="submit" class="btn btn-primary"><i class="bi bi-whatsapp me-1"></i> Kirim via WhatsApp</button>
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

@section('script')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var form = document.getElementById('contactForm');
            if (!form) return;
            var contactTracked = false;

            form.addEventListener('submit', function (e) {
                e.preventDefault();
                if (!form.reportValidity()) return;

                var data = new FormData(form);
                var pesan = 'Halo Trilogika Edutama!\n\n'
                    + '*Nama:* ' + data.get('name') + '\n'
                    + '*Email:* ' + data.get('email') + '\n'
                    + '*Subjek:* ' + data.get('subject') + '\n\n'
                    + data.get('message');
                var url = 'https://wa.me/{{ wa_number() }}?text=' + encodeURIComponent(pesan);

                // Contact (niat menghubungi): yang terukur hanya klik tombol, pesan baru terkirim setelah pengunjung
                // menekan Kirim di WhatsApp. Sengaja bukan `Lead` supaya optimasi iklan tidak belajar dari klik.
                // Sekali per pemuatan halaman (klik berulang tidak menggandakan), tanpa data pribadi.
                if (!contactTracked) {
                    contactTracked = true;
                    try {
                        if (typeof fbq === 'function') {
                            fbq('track', 'Contact', { content_name: 'Formulir Kontak', content_category: 'contact' },
                                { eventID: 'Contact:' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8) });
                        }
                    } catch (err) {}
                }

                document.getElementById('contactSentLink').href = url;
                document.getElementById('contactSent').classList.remove('d-none');
                window.open(url, '_blank', 'noopener');
                form.reset();
            });
        });
    </script>
@endsection
