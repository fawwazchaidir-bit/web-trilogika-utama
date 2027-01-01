<footer id="footer" class="footer position-relative light-background">

    <div class="container footer-top">
        <div class="row gy-4">
            <div class="col-lg-4 col-md-6 footer-about">
                <a href="{{ route('page.home') }}" class="logo d-flex align-items-center">
                    <span class="sitename">Trilogika Edutama</span>
                </a>
                <div class="footer-contact pt-3">
                    <p><strong>Alamat:</strong> 
                        <span>
                            Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291
                        </span></p>
                    <p><strong>Telepon:</strong> <span><a href="tel:+{{ phone_number() }}">{{ phone_display() }}</a></span></p>
                    <p><strong>Email:</strong> <span><a href="mailto:{{ config('contact.email') }}">{{ config('contact.email') }}</a></span></p>
                </div>
                <div class="social-links d-flex mt-4">
                    <a href="https://www.facebook.com/trilogikaedutama?locale=id_ID"><i class="bi bi-facebook"></i></a>
                    <a href="https://www.instagram.com/trilogikaedutama"><i class="bi bi-instagram"></i></a>
                    <a href="https://www.tiktok.com/@trilogikaedutama"><i class="bi bi-tiktok"></i></a>
                    {{-- <a href="https://www.youtube.com/@TrilogikaEdutama"><i class="bi bi-youtube"></i></a> --}}
                    <a href="{{ wa_url() }}" target="_blank" rel="noopener" aria-label="WhatsApp Trilogika Edutama"><i class="bi bi-whatsapp"></i></a>
                </div>
            </div>

            <div class="col-lg-2 col-md-3 footer-links">
                <h4>Lainnya</h4>
                <ul>
                    <li><a href="{{ route('page.articles') }}">Artikel</a></li>
                    <li><a href="{{ route('page.profil-lembaga') }}">Profile</a></li>
                    {{-- <li><a href="#">Visi & Misi</a></li> --}}
                    <li><a href="{{ route('page.gallery') }}">Portofolio</a></li>
                    <!-- <li><a href="#">FAQ</a></li> -->
                    <li><a href="{{ route('page.privacy_policy') }}">Privacy policy</a></li>
                </ul>
            </div>

            <div class="col-lg-2 col-md-3 footer-links">
                <h4>Program Populer</h4>
                <ul>
                    <li><a href="{{ route('page.category.program', 'pelatihan-berbasis-kompetensi') }}">Pelatihan Berbasis Kompetensi</a></li>
                    <li><a href="{{ route('page.category.program', 'webinar') }}">Seminar</a></li>
                    <li><a href="{{ route('page.kerja-sama') }}">Kerjasama</a></li>
                    <li><a href="{{ route('page.kelas-alumni') }}">Alumni</a></li>
                </ul>
            </div>

            <!-- payment methode -->
            <div class="col-lg-4 col-md-12 footer-newsletter">
                <h4>Metode Pembayaran</h4>
                <div class="row row-cols-5 gap-3">
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-mandiri.png" class="img-fluid"
                            alt="Bank Mandiri" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-bni.png" class="img-fluid"
                            alt="Bank BNI" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-bri.webp" class="img-fluid"
                            alt="Bank BRI" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-bca.webp" class="img-fluid"
                            alt="Bank BCA" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-bsi.webp" class="img-fluid"
                            alt="Bank BSI" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-permata.png" class="img-fluid"
                            alt="Bank Permata" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-cimb.webp" class="img-fluid"
                            alt="CIMB Niaga" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-atmbersama.webp" class="img-fluid"
                            alt="ATM Bersama" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-qris.png" class="img-fluid"
                            alt="QRIS" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-gopay.webp" class="img-fluid"
                            alt="GoPay" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-shopeepay.webp" class="img-fluid"
                            alt="ShopeePay" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-dana.webp" class="img-fluid"
                            alt="DANA" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-jenius.webp" class="img-fluid"
                            alt="Jenius" loading="lazy" decoding="async">
                    </div>
                    <div class="col">
                        <img src="{{ asset('newfront') }}/assets/img/bank/logo-ovo.webp" class="img-fluid"
                            alt="OVO" loading="lazy" decoding="async">
                    </div>
                    <!-- <div class="col">
          <img src="{{ asset('newfront') }}/assets/img/bank/logo-linkaja.png" class="img-fluid" alt="">
        </div> -->
                </div>

            </div>

        </div>
    </div>

    <div class="container copyright text-center mt-4">
        <p><strong class="px-1 sitename">© {{ now()->year }} - Trilogika Edutama</strong></p>
        {{-- <div class="credits">
            Designed by <a href="https://bootstrapmade.com/">BootstrapMade</a> Dist <a href="https://themewagon.com">ThemeWagon</a>
        </div> --}}
    </div>

</footer>

<!-- Floating WhatsApp Button - Hidden on payment pages -->
@unless(request()->routeIs('pay.program') || request()->routeIs('payment.method') || request()->routeIs('pay.success'))

<!-- WhatsApp Float Button -->
<div class="wa-widget-container">
    <!-- Toggle Button -->
    <button class="wa-float-btn" id="waToggleBtn" title="Chat via WhatsApp">
        <i class="bi bi-whatsapp wa-icon-open"></i>
        <i class="bi bi-x-lg wa-icon-close" style="display: none;"></i>
        <span class="wa-float-text">Chat di sini</span>
    </button>

    <!-- Chat Popup -->
    <div class="wa-popup" id="waPopup">
        <!-- Header -->
        <div class="wa-popup-header">
            <div class="wa-header-avatar">
                <img src="{{ asset('newfront/assets/img/logo.webp') }}" alt="Trilogika Edutama" width="200" height="200" loading="lazy" decoding="async">
            </div>
            <div class="wa-header-info">
                <div class="wa-header-title">Info Trilogika Edutama</div>
                <div class="wa-header-status">Online</div>
            </div>
            <button class="wa-header-close" id="waCloseBtn">
                <i class="bi bi-chevron-down"></i>
            </button>
        </div>

        <!-- Chat Body -->
        <div class="wa-popup-body">
            <div class="wa-chat-bubble">
                <div class="wa-bubble-title">Selamat datang di Trilogika Edutama</div>
                <p>Kami siap membantu Anda memilih pelatihan yang tepat.</p>
                <p>Mohon isi form di bawah ini sebelum melanjutkan:</p>
            </div>

            <!-- Form -->
            <form id="waForm" class="wa-form">
                <div class="wa-form-group">
                    <label>Nama:</label>
                    <input type="text" name="nama" id="waNama" placeholder="Masukkan nama Anda" required>
                </div>
                <div class="wa-form-group">
                    <label>Pertanyaan:</label>
                    <textarea name="pesan" id="waPesan" rows="2" placeholder="Tulis pertanyaan Anda..."></textarea>
                </div>
            </form>
        </div>

        <!-- Footer -->
        <div class="wa-popup-footer">
            <button type="submit" form="waForm" class="wa-send-btn">
                <span>Mulai Chat</span>
                <i class="bi bi-send-fill"></i>
            </button>
        </div>
    </div>
</div>

<style>
/* WhatsApp Widget Container */
.wa-widget-container {
    position: fixed;
    bottom: 25px;
    right: 25px;
    z-index: 9999;
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
}

/* Float Button */
.wa-float-btn {
    background: linear-gradient(135deg, #25d366 0%, #128c7e 100%);
    color: #fff;
    border: none;
    border-radius: 50px;
    padding: 14px 22px;
    font-size: 16px;
    display: flex;
    align-items: center;
    gap: 10px;
    box-shadow: 0 4px 15px rgba(37, 211, 102, 0.4);
    cursor: pointer;
    transition: all 0.3s ease;
    font-weight: 500;
}

.wa-float-btn:hover {
    transform: scale(1.05);
    box-shadow: 0 6px 20px rgba(37, 211, 102, 0.5);
}

.wa-float-btn i {
    font-size: 24px;
}

.wa-float-btn.active {
    border-radius: 50px;
    padding: 16px;
}

.wa-float-btn.active .wa-float-text {
    display: none;
}

/* Popup */
.wa-popup {
    position: absolute;
    bottom: 75px;
    right: 0;
    width: 360px;
    background: #fff;
    border-radius: 16px;
    box-shadow: 0 8px 40px rgba(0,0,0,0.2);
    overflow: hidden;
    display: none;
    animation: waSlideUp 0.3s ease;
}

.wa-popup.show {
    display: block;
}

@keyframes waSlideUp {
    from {
        opacity: 0;
        transform: translateY(20px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

/* Header */
.wa-popup-header {
    background: linear-gradient(135deg, #075e54 0%, #128c7e 100%);
    color: #fff;
    padding: 16px;
    display: flex;
    align-items: center;
    gap: 12px;
}

.wa-header-avatar {
    width: 45px;
    height: 45px;
    border-radius: 50%;
    background: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
}

.wa-header-avatar img {
    width: 35px;
    height: 35px;
    object-fit: contain;
}

.wa-header-info {
    flex: 1;
}

.wa-header-title {
    font-weight: 600;
    font-size: 16px;
}

.wa-header-status {
    font-size: 12px;
    opacity: 0.9;
}

.wa-header-close {
    background: none;
    border: none;
    color: #fff;
    font-size: 20px;
    cursor: pointer;
    padding: 5px;
}

/* Body */
.wa-popup-body {
    background: #e5ddd5 url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Cpath fill='%23d4cdc4' fill-opacity='0.4' d='M10 10h5v5h-5zM25 10h5v5h-5zM40 10h5v5h-5zM55 10h5v5h-5zM70 10h5v5h-5zM85 10h5v5h-5z'/%3E%3C/svg%3E");
    padding: 16px;
    max-height: 350px;
    overflow-y: auto;
}

.wa-chat-bubble {
    background: #fff;
    padding: 12px 14px;
    border-radius: 0 8px 8px 8px;
    box-shadow: 0 1px 2px rgba(0,0,0,0.1);
    margin-bottom: 16px;
    position: relative;
}

.wa-chat-bubble::before {
    content: '';
    position: absolute;
    top: 0;
    left: -8px;
    border-width: 0 8px 8px 0;
    border-style: solid;
    border-color: transparent #fff transparent transparent;
}

.wa-bubble-title {
    font-weight: 600;
    color: #075e54;
    margin-bottom: 8px;
}

.wa-chat-bubble p {
    margin: 0 0 6px 0;
    font-size: 14px;
    color: #333;
    line-height: 1.4;
}

/* Form */
.wa-form {
    background: #fff;
    padding: 14px;
    border-radius: 8px;
    box-shadow: 0 1px 2px rgba(0,0,0,0.1);
}

.wa-form-group {
    margin-bottom: 12px;
}

.wa-form-group:last-child {
    margin-bottom: 0;
}

.wa-form-group label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    color: #075e54;
    margin-bottom: 4px;
}

.wa-form-group input,
.wa-form-group textarea {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid #ddd;
    border-radius: 8px;
    font-size: 14px;
    transition: border-color 0.2s;
}

.wa-form-group input:focus,
.wa-form-group textarea:focus {
    outline: none;
    border-color: #25d366;
}

.wa-form-group textarea {
    resize: none;
}

/* Footer */
.wa-popup-footer {
    padding: 12px 16px;
    background: #f5f5f5;
    border-top: 1px solid #e0e0e0;
}

.wa-send-btn {
    width: 100%;
    background: linear-gradient(135deg, #25d366 0%, #128c7e 100%);
    color: #fff;
    border: none;
    border-radius: 25px;
    padding: 12px 20px;
    font-size: 15px;
    font-weight: 600;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    transition: all 0.3s;
}

.wa-send-btn:hover {
    transform: scale(1.02);
    box-shadow: 0 4px 15px rgba(37, 211, 102, 0.4);
}

/* Responsive */
@media (max-width: 576px) {
    .wa-widget-container {
        right: 15px;
        bottom: 15px;
    }
    
    .wa-popup {
        width: calc(100vw - 30px);
        right: 0;
        bottom: 70px;
    }
    
    .wa-float-btn {
        padding: 14px;
        /* border-radius: 50%; */
        border-radius: 50px;
    }
    
    .wa-float-btn .wa-float-text {
        display: none;
    }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const toggleBtn = document.getElementById('waToggleBtn');
    const popup = document.getElementById('waPopup');
    const closeBtn = document.getElementById('waCloseBtn');
    const form = document.getElementById('waForm');
    const iconOpen = toggleBtn.querySelector('.wa-icon-open');
    const iconClose = toggleBtn.querySelector('.wa-icon-close');

    // Toggle popup
    toggleBtn.addEventListener('click', function() {
        const isOpen = popup.classList.contains('show');
        if (isOpen) {
            closePopup();
        } else {
            openPopup();
        }
    });

    // Close button
    closeBtn.addEventListener('click', function() {
        closePopup();
    });

    function openPopup() {
        popup.classList.add('show');
        toggleBtn.classList.add('active');
        iconOpen.style.display = 'none';
        iconClose.style.display = 'block';
    }

    function closePopup() {
        popup.classList.remove('show');
        toggleBtn.classList.remove('active');
        iconOpen.style.display = 'block';
        iconClose.style.display = 'none';
    }

    // Form submit
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        
        const nama = document.getElementById('waNama').value.trim();
        const pesan = document.getElementById('waPesan').value.trim();
        
        // Build message
        let message = `Halo Trilogika Edutama!\n\n`;
        message += `*Nama:* ${nama || '-'}\n`;
        if (pesan) message += `*Pertanyaan:* ${pesan}`;
        
        // Encode and open WhatsApp
        const waUrl = `https://wa.me/{{ wa_number() }}?text=${encodeURIComponent(message)}`;
        window.open(waUrl, '_blank');
        
        closePopup();
    });

    // Close on outside click
    document.addEventListener('click', function(e) {
        if (!toggleBtn.contains(e.target) && !popup.contains(e.target)) {
            closePopup();
        }
    });
});
</script>

@endunless

<!-- Scroll Top -->
<a href="#" id="scroll-top" class="scroll-top d-flex align-items-center justify-content-center"><i
        class="bi bi-arrow-up-short"></i></a>

<!-- Preloader -->
<div id="preloader"></div>

<!-- Vendor JS Files -->
<script src="{{ asset('newfront') }}/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="{{ asset('newfront') }}/assets/vendor/php-email-form/validate.js"></script>
<script src="{{ asset('newfront') }}/assets/vendor/aos/aos.js"></script>
<script src="{{ asset('newfront') }}/assets/vendor/glightbox/js/glightbox.min.js"></script>
<script src="{{ asset('newfront') }}/assets/vendor/swiper/swiper-bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"
    integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
<!-- Main JS File -->
<script src="{{ asset('newfront') }}/assets/js/main.js"></script>
@yield('script')
</body>

</html>
