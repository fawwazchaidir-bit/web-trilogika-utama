@extends('layouts.front.main')
@section('content')
    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">

                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li class="current">Starter Page</li>
                    </ol>
                </nav>
            </div>
        </div><!-- End Page Title -->

        <!-- Starter Section Section -->
        <section id="starter-section" class="starter-section section">

            <!-- Section Title -->
            <div class="container section-title" data-aos="fade-up">
                <h2>Metode Pembayaran</h2>
                <p>Metode Pembayaran</p>
            </div><!-- End Section Title -->

            <div class="container" data-aos="fade-up">
                <div class="accordion" id="accordionPanelsStayOpenExample">
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#panelsStayOpen-collapseOne" aria-expanded="false"
                                aria-controls="panelsStayOpen-collapseOne">
                                Bank Mandiri
                            </button>
                        </h2>
                        <div id="panelsStayOpen-collapseOne" class="accordion-collapse collapse">
                            <div class="accordion-body">
                                <h4>
                                    A. Pembayaran Melalui Mandiri Online (Livin' by Mandiri)
                                </h4>
                                <ol>
                                    <li>
                                        Login ke aplikasi Livin’ by Mandiri.
                                    </li>
                                    <li>
                                        Pilih menu Bayar.
                                    </li>
                                    <li>
                                        Pilih Multi Payment.
                                    </li>
                                    <li>
                                        Pilih Midtrans sebagai penyedia layanan.
                                    </li>
                                    <li>
                                        Masukkan Nomor Virtual Account yang diberikan.
                                    </li>
                                    <li>
                                        Konfirmasi detail transaksi dan tekan Lanjutkan.
                                    </li>
                                    <li>
                                        Masukkan PIN Anda untuk menyelesaikan pembayaran.
                                    </li>
                                    <li>
                                        Anda akan menerima notifikasi pembayaran berhasil.
                                    </li>
                                </ol>
                                <h4>
                                    B. Pembayaran Melalui ATM Mandiri
                                </h4>
                                <ol>
                                    <li>
                                        Masukkan kartu ATM Mandiri Anda, lalu masukkan PIN.
                                    </li>
                                    <li>
                                        Pilih menu Bayar/Beli.
                                    </li>
                                    <li>
                                        Pilih Lainnya, lalu pilih Multi Payment.
                                    </li>
                                    <li>
                                        Masukkan Kode Perusahaan Midtrans: 70012.
                                    </li>
                                    <li>
                                        Masukkan Nomor Virtual Account yang diberikan (contoh: 70012XXXXXXXXXXXX).
                                    </li>
                                    <li>
                                        Periksa kembali detail pembayaran, lalu tekan YA untuk konfirmasi.
                                    </li>
                                    <li>
                                        Simpan struk sebagai bukti pembayaran.
                                    </li>
                                </ol>
                            </div>
                        </div>
                    </div>
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#panelsStayOpen-collapseTwo" aria-expanded="false"
                                aria-controls="panelsStayOpen-collapseTwo">
                                Bank BCA
                            </button>
                        </h2>
                        <div id="panelsStayOpen-collapseTwo" class="accordion-collapse collapse">
                            <div class="accordion-body">
                                <div class="grid-kind-content">
                                    <h1><strong><span style="font-size:28px;">Bayar via BCA Virtual Account</span></strong>
                                    </h1>
                                    <p>
                                        Semua bisa bayar lebih nyaman dan mudah.&nbsp;<br>
                                        Anda akan langsung menerima notifikasi setelah transaksi selesai.<br>
                                        <br>
                                        Cara Pembayaran:
                                    </p>

                                    <ol>
                                        <li>
                                            <p>Pilih pembayaran melalui BCA Virtual Account.</p>
                                        </li>
                                        <li>
                                            <p>Catat nomor Virtual Account yang Anda dapat.</p>
                                        </li>
                                        <li>
                                            <p>Gunakan salah satu Layanan Perbankan BCA untuk menyelesaikan pembayaran (ATM,
                                                Internet Banking,
                                                atau Mobile Banking).</p>
                                        </li>
                                        <li>
                                            <p>Masukkan PIN Anda.</p>
                                        </li>
                                        <li>
                                            <p>Pilih 'Transfer ke BCA Virtual Account'.</p>
                                        </li>
                                        <li>
                                            <p>Masukkan nomor Virtual Account yang Anda dapat sebelumnya.</p>
                                        </li>
                                        <li>
                                            <p>Pastikan semua informasi pembayaran Anda telah sesuai.</p>
                                        </li>
                                        <li>
                                            <p>Pembayaran Anda dengan BCA Virtual Account selesai.</p>
                                        </li>
                                    </ol>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#panelsStayOpen-collapseThree" aria-expanded="false"
                                aria-controls="panelsStayOpen-collapseThree">
                                Bank BRI
                            </button>
                        </h2>
                        <div id="panelsStayOpen-collapseThree" class="accordion-collapse collapse">
                            <div class="accordion-body">
                                <h4>A. Pembayaran Melalui BRImo (Mobile Banking BRI)</h4>
                                <ol>
                                    <li>Buka aplikasi <span class="highlight">BRImo</span> dan login.</li>
                                    <li>Pilih menu <span class="highlight">BRIVA</span>.</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Cek detail transaksi dan tekan <span class="highlight">Lanjutkan</span>.</li>
                                    <li>Masukkan <span class="highlight">PIN BRImo</span> untuk menyelesaikan pembayaran.
                                    </li>
                                    <li>Anda akan menerima notifikasi bahwa pembayaran berhasil.</li>
                                </ol>

                                <h4>. Pembayaran Melalui ATM BRI</h4>
                                <ol>
                                    <li>Masukkan kartu ATM BRI dan input <span class="highlight">PIN</span> Anda.</li>
                                    <li>Pilih menu <span class="highlight">Transaksi Lainnya</span> → <span
                                            class="highlight">Pembayaran</span> → <span class="highlight">Lainnya</span>.
                                    </li>
                                    <li>Pilih <span class="highlight">BRIVA</span> (BRI Virtual Account).</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Periksa detail pembayaran dan pilih <span class="highlight">YA/Benar</span> untuk
                                        konfirmasi.</li>
                                    <li>Simpan struk sebagai bukti pembayaran.</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#panelsStayOpen-collapse4" aria-expanded="false"
                                aria-controls="panelsStayOpen-collapse4">
                                Bank BNI
                            </button>
                        </h2>
                        <div id="panelsStayOpen-collapse4" class="accordion-collapse collapse">
                            <div class="accordion-body">
                                <h4>A. Pembayaran Melalui BNI Mobile Banking</h4>
                                <ol>
                                    <li>Buka aplikasi <span class="highlight">BNI Mobile Banking</span> dan login.</li>
                                    <li>Pilih menu <span class="highlight">Transfer</span> → <span class="highlight">Virtual
                                            Account
                                            Billing</span>.</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Cek detail transaksi dan tekan <span class="highlight">Lanjut</span>.</li>
                                    <li>Masukkan <span class="highlight">PIN Mobile Banking</span> untuk menyelesaikan
                                        pembayaran.</li>
                                    <li>Anda akan menerima notifikasi bahwa pembayaran berhasil.</li>
                                </ol>

                                <h4>B. Pembayaran Melalui ATM BNI</h4>
                                <ol>
                                    <li>Masukkan kartu ATM BNI dan input <span class="highlight">PIN</span> Anda.</li>
                                    <li>Pilih menu <span class="highlight">Menu Lain</span> → <span
                                            class="highlight">Transfer</span>.
                                    </li>
                                    <li>Pilih <span class="highlight">Virtual Account Billing</span>.</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Periksa detail pembayaran dan pilih <span class="highlight">YA/Benar</span> untuk
                                        konfirmasi.</li>
                                    <li>Simpan struk sebagai bukti pembayaran.</li>
                                </ol>
                            </div>
                        </div>
                    </div>

                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#panelsStayOpen-collapse5" aria-expanded="false"
                                aria-controls="panelsStayOpen-collapse5">
                                Bank Permata
                            </button>
                        </h2>
                        <div id="panelsStayOpen-collapse5" class="accordion-collapse collapse">
                            <div class="accordion-body">
                                <h4>A. Pembayaran Melalui PermataMobile X (Mobile Banking)</h4>
                                <ol>
                                    <li>Buka aplikasi <span class="highlight">PermataMobile X</span> dan login.</li>
                                    <li>Pilih menu <span class="highlight">Transfer</span> → <span class="highlight">Virtual
                                            Account</span>.</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Cek detail transaksi dan tekan <span class="highlight">Lanjut</span>.</li>
                                    <li>Masukkan <span class="highlight">PIN Mobile Banking</span> untuk menyelesaikan
                                        pembayaran.</li>
                                    <li>Anda akan menerima notifikasi bahwa pembayaran berhasil.</li>
                                </ol>

                                <h4>B. Pembayaran Melalui ATM Permata</h4>
                                <ol>
                                    <li>Masukkan kartu ATM Permata dan input <span class="highlight">PIN</span> Anda.</li>
                                    <li>Pilih menu <span class="highlight">Transaksi Lainnya</span> → <span
                                            class="highlight">Pembayaran</span>.</li>
                                    <li>Pilih <span class="highlight">Virtual Account</span>.</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Periksa detail pembayaran dan pilih <span class="highlight">YA/Benar</span> untuk
                                        konfirmasi.</li>
                                    <li>Simpan struk sebagai bukti pembayaran.</li>
                                </ol>
                            </div>
                        </div>
                    </div>

                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#panelsStayOpen-collapse6" aria-expanded="false"
                                aria-controls="panelsStayOpen-collapse6">
                                CIMB Niaga
                            </button>
                        </h2>
                        <div id="panelsStayOpen-collapse6" class="accordion-collapse collapse">
                            <div class="accordion-body">
                                <h4>A. Pembayaran Melalui OCTO Mobile (Mobile Banking)</h4>
                                <ol>
                                    <li>Buka aplikasi <span class="highlight">OCTO Mobile</span> dan login.</li>
                                    <li>Pilih menu <span class="highlight">Transfer</span> → <span
                                            class="highlight">Virtual
                                            Account</span>.</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Cek detail transaksi dan tekan <span class="highlight">Lanjut</span>.</li>
                                    <li>Masukkan <span class="highlight">PIN OCTO Mobile</span> untuk menyelesaikan
                                        pembayaran.</li>
                                    <li>Anda akan menerima notifikasi bahwa pembayaran berhasil.</li>
                                </ol>

                                <h4>B. Pembayaran Melalui ATM CIMB Niaga</h4>
                                <ol>
                                    <li>Masukkan kartu ATM CIMB Niaga dan input <span class="highlight">PIN</span> Anda.
                                    </li>
                                    <li>Pilih menu <span class="highlight">Transfer</span> → <span
                                            class="highlight">Rekening CIMB Niaga
                                            Lainnya</span>.</li>
                                    <li>Pilih <span class="highlight">Virtual Account</span>.</li>
                                    <li>Masukkan <span class="highlight">Nomor Virtual Account</span> yang diberikan.</li>
                                    <li>Periksa detail pembayaran dan pilih <span class="highlight">YA/Benar</span> untuk
                                        konfirmasi.</li>
                                    <li>Simpan struk sebagai bukti pembayaran.</li>
                                </ol>
                            </div>
                        </div>
                    </div>

                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#panelsStayOpen-collapse7" aria-expanded="false"
                                aria-controls="panelsStayOpen-collapse7">
                                ATM Bersama
                            </button>
                        </h2>
                        <div id="panelsStayOpen-collapse7" class="accordion-collapse collapse">
                            <div class="accordion-body">
                                <h4>A. Pembayaran Melalui ATM Bersama</h4>
                                <ol>
                                    <li>Masukkan kartu ATM dan input <span class="highlight">PIN</span> Anda.</li>
                                    <li>Pilih menu <span class="highlight">Transfer</span> → <span
                                            class="highlight">Transfer ke Bank
                                            Lain</span>.</li>
                                    <li>Masukkan kode bank tujuan diikuti dengan <span class="highlight">Nomor Virtual
                                            Account</span> yang
                                        diberikan.</li>
                                    <li>Masukkan jumlah pembayaran sesuai dengan tagihan.</li>
                                    <li>Periksa kembali detail transaksi dan pilih <span class="highlight">YA/Benar</span>
                                        untuk
                                        konfirmasi.</li>
                                    <li>Simpan struk sebagai bukti pembayaran.</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </section>
        <!-- /Starter Section Section -->

    </main>
@endsection
