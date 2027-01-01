<!-- Your page content -->

<!-- Footer -->
<footer class="text-lg-start text-muted" style="background-color: #23242a;">
    <!-- Section: Social media -->
    <section class="d-flex justify-content-center p-4">
    </section>
    <!-- Section: Social media -->

    <!-- Section: Links  -->
    <section class="">
        <div class="container mt-5">
            <!-- Grid row -->
            <div class="row mt-3 justify-content-center">
                <!-- Grid column -->
                <div class="col-6 col-md-2 col-lg-2 col-xl-2 mb-4">
                    <!-- Links -->
                    <h6 class="text-uppercase fw-bold mb-4 text-white">Tentang Kami</h6>
                    <p><a class="text-white" href="{{ route('page.visi-misi') }}"> Visi & Misi</a></p>
                    <p><a class="text-white" href="{{ route('page.history') }}">History</a></p>
                    <p><a class="text-white" href="#">Patner</a></p>
                    <p><a class="text-white" href="#">Career</a></p>
                    <p><a class="text-white" href="#">Pricing</a></p>
                    <p><a class="text-white" href="#">About us</a></p>
                </div>
                <!-- Grid column -->

                <!-- Grid column -->
                <div class="col-6 col-md-4 col-lg-3 col-xl-3 mb-md-0 mb-4">
                    <!-- Links -->
                    <h6 class="text-uppercase fw-bold mb-4 text-white">Contact</h6>
                    <p class="contact-item"><i class="fas fa-home text-white"></i><span class="text-white">Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291</span></p>
                    <p class="contact-item text-break"><i class="fas fa-envelope text-white"></i><a
                            href="mailto:info@trilogikaedutama.id" class="text-white"> info@trilogikaedutama.id</a></p>
                    <p class="contact-item"><i class="fas fa-phone-alt text-white"></i><span class="text-white">
                            0857-0124-6319</span></p>
                </div>
                <!-- Grid column -->

                <!-- Grid column -->
                <div class="col-6 col-md-3 col-lg-2 col-xl-2 mb-4">
                    <!-- Links -->
                    <h6 class="text-uppercase fw-bold mb-4 text-white">Jam Kerja</h6>
                    <p class="text-white">Senin - Jumat</p>
                    <p class="text-white">08.00 - 16.30</p>
                </div>

                <!-- Grid column -->
                <div class="col-6 col-md-4 col-lg-3 col-xl-3 mb-md-0 mb-4">
                    <!-- Links -->
                    <h6 class="text-uppercase fw-bold mb-4 text-white">Follow Us</h6>
                    <a href="https://www.facebook.com/trilogikaedutama?locale=id_ID" type="button"
                        class="btn btn-floating btn-danger btn-lg"><i class="fab fa-facebook-f"></i></a>
                    <a href="https://www.instagram.com/trilogikaedutama" type="button"
                        class="btn btn-floating btn-danger btn-lg"><i class="fab fa-instagram"></i></a>
                    <h6 class="text-uppercase fw-bold mb-4 text-white"></h6>
                    <a href="https://www.tiktok.com/@trilogikaedutama" type="button"
                        class="btn btn-floating btn-danger btn-lg"><i class="fab fa-tiktok"></i></a>
                    <a href="https://www.youtube.com/@TrilogikaEdutama" type="button"
                        class="btn btn-floating btn-danger btn-lg"><i class="fab fa-youtube"></i></a>
                </div>
                <!-- Grid column -->
            </div>
            <!-- Grid row -->
        </div>
    </section>
    <!-- Section: Links  -->

    <!-- Copyright -->
    <div class="text-center p-4" style="background-color: rgba(0, 0, 0, 0.05);">
        © {{ now()->year }} Copyright:
        <a class="text-reset fw-bold" href="https://trilogikaedutama.id">Trilogika Edutama</a>
    </div>
    <!-- Copyright -->
</footer>

<!-- Placeholder for WhatsApp widget -->
<div id="WhatsApp"></div>

<!-- Scripts -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"
    integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
<script src="{{ asset('front') }}/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="{{ asset('front') }}/assets/js/owl-carousel.js"></script>
<script src="{{ asset('front') }}/assets/js/lightbox.js"></script>
<script src="{{ asset('front') }}/assets/js/tabs.js"></script>
<script src="{{ asset('front') }}/assets/js/video.js"></script>
<script src="{{ asset('front') }}/assets/js/slick-slider.js"></script>
<script src="{{ asset('front') }}/assets/js/custom.js"></script>
<script src="{{ asset('front/assets/js/floating-wpp.min.js') }}"></script>
@yield('script')
<script>
    $(function() {
        $('#WhatsApp').floatingWhatsApp({
            phone: '6285701246319',
            position: 'right',
            popupMessage: 'Hallo kak, Ada yang bisa kami bantu?',
            showPopup: true,
            zIndex: 99,
        });
    });
</script>
</body>

</html>
