@extends('layouts.front.main')
@php
    use App\Services\Payment\MidtransPaymentService;
    use Carbon\Carbon;

    // Pesanan Rp0 sudah lunas tanpa Midtrans: tidak ada tombol bayar, Snap, atau hitung mundur.
    $isFree = $pesanProgram->payment_type === 'free';

    // Pesanan manual (diinput admin untuk peserta yang bayar langsung di kantor/lokasi) tidak punya transaksi Midtrans:
    // tidak ada tombol bayar, Snap, atau hitung mundur, dan tidak pernah kedaluwarsa. Peserta diminta menghubungi admin.
    $isManual = $pesanProgram->payment_type === \App\Services\Payment\MidtransPaymentService::PAYMENT_TYPE_MANUAL;

    // Meta Pixel: InitiateCheckout/Purchase dirakit di server (MetaPixelHelper) dan dikirim dari JS di bawah
    // ($metaCheckout, $metaPurchase); halaman ini hanya mengirim PageView otomatis dari komponen pixel.

    // R1: halaman bercabang menurut status. Tombol bayar, modal S&K, dan skrip Snap hanya untuk pesanan yang
    // masih menunggu pembayaran DAN belum lewat batas waktu bayar; lunas/dibatalkan/kedaluwarsa hanya info.
    $isPaid = in_array($pesanProgram->status, MidtransPaymentService::PAID_STATUSES, true);
    $isPaidDp = in_array($pesanProgram->status, [MidtransPaymentService::STATUS_PAID_DP, 'dp'], true);
    $isCanceled = $pesanProgram->status === MidtransPaymentService::STATUS_CANCELED;
    $isPending = in_array($pesanProgram->status, MidtransPaymentService::PENDING_STATUSES, true);

    // Batas bayar = waktu pesanan dibuat + jendela bayar Midtrans (24 jam, config payment.payment_window_hours),
    // dicetak ISO 8601 + zona waktu agar benar di semua zona peramban.
    $expiresAt = Carbon::parse($pesanProgram->created_at)->addHours(max(1, (int) config('payment.payment_window_hours', 24)));
    // Masih "menunggu" di database tetapi lewat batas: Midtrans sudah menutup transaksinya.
    $isExpired = ! $isManual && $isPending && now()->greaterThanOrEqualTo($expiresAt);
    $canPay = ! $isFree && ! $isManual && $isPending && ! $isExpired;
    $check = $canPay;

    // Teks kartu "tidak bisa dibayar" (dibatalkan/kedaluwarsa/status tak dikenal) dan tujuan "Daftar Ulang".
    if ($isCanceled) {
        $judulTutup = 'Pesanan dibatalkan';
        $isiTutup = 'Pesanan ini sudah dibatalkan atau kedaluwarsa, sehingga tidak bisa dibayar lagi.';
    } elseif ($isExpired) {
        $judulTutup = 'Batas waktu pembayaran berakhir';
        $isiTutup = 'Waktu pembayaran untuk pesanan ini sudah habis dan tidak bisa dibayar lagi. Bila Anda sudah membayar, status akan diperbarui otomatis.';
    } else {
        $judulTutup = 'Pesanan tidak dapat dibayar';
        $isiTutup = 'Pesanan ini tidak dapat dibayar melalui halaman ini. Silakan hubungi admin.';
    }
    $daftarUlangUrl = filled($program->link) ? route('mendaftar.program', $program->link) : url('/');
@endphp
@section('meta')
    <!-- csrf token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection
@section('content')
    <main class="main">
        <!-- Starter Section Section -->
        <section id="starter-section" class="starter-section section mt-5">
            <div class="container-fluid">
                <div class="row px-4 gap-3 justify-content-center">
                    <div class="col-12 col-lg-4 text-lg-end text-sm-center">
                        <img src="{{ img_url('image/program/' . $program->image) }}" alt="{{ $program->title }}" class="img-fluid rounded"
                            style="max-width: 400px">
                        {{-- <div class="card-body">
                            <div class="d-flex flex-column gap-2 justify-content-between">
                                <h5 class="text-dark">{{ $program->title }}</h5>
                                <div class="text-secondary" style="font-size: 15px; line-height: 20px;">
                                    <div>Atas nama : {{ $pesanProgram->nama }}</div>
                                    <div>Metode Pelaksanaan : Online</div>
                                </div>
                            </div>
                        </div> --}}

                    </div>

                    <!-- payment -->
                    <div class="col-12 col-lg-7">
                        <div class="card border-0">
                            <div class="card-header text-bg-primary-2 rounded p-4">
                                <h1 class="h2 card-title fw-bold">Payment</h1>
                                <div class="border-bottom border-2 my-2"></div>
                                <div class="d-flex justify-content-start gap-4">
                                    <h6 class="text-light">Nama:</h6>
                                    <h6 class="text-light">{{ $pesanProgram->nama }}</h6>
                                </div>
                                <div class="d-flex justify-content-start gap-4">
                                    <h6 class="text-light">Produk:</h6>
                                    <h6 class="text-light">{{ $program->title }}</h6>
                                </div>
                                @if ($canPay)
                                    <div class="d-flex justify-content-start gap-4">
                                        <h6 class="text-light">Waktu:</h6>
                                        <div id="countdown" class="text-center text-white"></div>
                                    </div>
                                @endif
                                {{-- <div class="d-flex justify-content-start gap-4">
                                    <h6 class="text-light">Harga: &nbsp;</h6>
                                    <h6 class="text-light">Rp {{ number_format($pesanProgram->harga, 0, ',', '.') }}</h6>
                                </div> --}}
                                {{-- <div class="d-flex justify-content-between">
                                    <h6 class="text-light">Discount</h6>
                                    <h6 class="text-light">Rp 250.000</h6>
                                </div> --}}
                                <div class="border-bottom border-2 my-2"></div>
                                <div class="d-flex justify-content-between">
                                    <h6 class="text-light">Harga Program</h6>
                                    <h6 class="text-light">Rp {{ number_format($pesanProgram->harga, 0, ',', '.') }}</h6>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <h6 class="text-light">Biaya Layanan</h6>
                                    <h6 class="text-light">Rp
                                        {{ number_format($pesanProgram->admin_fee ?? 0, 0, ',', '.') }}
                                    </h6>
                                </div>

                                <div class="border-bottom border-2 my-2"></div>
                                <div class="d-flex justify-content-between mt-3">
                                    <h5 class="text-light fw-bold">Total Harga</h5>
                                    <h5 class="text-light fw-bold">Rp
                                        {{ number_format($pesanProgram->harga + ($pesanProgram->admin_fee ?? 0), 0, ',', '.') }}
                                    </h5>
                                </div>
                                {{-- <div class="d-flex justify-content-between">
                                    <h5 class="text-light fw-bold">Harga DP</h5>
                                    <h5 class="text-light fw-bold">Rp 1.000.000</h5>
                                </div> --}}

                                @if ($isFree)
                                    <div class="mx-5 mt-3 text-center text-light">
                                        <h5 class="text-light fw-bold"><i class="bi bi-check-circle-fill me-2"></i>Pendaftaran berhasil</h5>
                                        <p class="mb-0">Pendaftaran Anda gratis dan sudah lunas, tidak ada pembayaran yang perlu dilakukan. Silakan hubungi admin untuk informasi selanjutnya.</p>
                                    </div>
                                @elseif ($isPaid)
                                    @php
                                        // Sisa pelunasan: dari ringkasan pembayaran pesanan ini (dikirim controller untuk paid_dp). Tanpa sisa
                                        // (data lama yang sudah lunas) halaman memakai teks lama.
                                        $sisaPelunasan = $isPaidDp && $ringkasDp ? $ringkasDp->sisa() : 0;
                                    @endphp
                                    <div class="mx-5 mt-3 text-center text-light">
                                        <h5 class="text-light fw-bold"><i class="bi bi-check-circle-fill me-2"></i>{{ $isPaidDp ? 'DP sudah diterima' : 'Pembayaran lunas' }}</h5>
                                        @if ($sisaPelunasan > 0)
                                            <p class="mb-2" data-sisa-pelunasan>
                                                {{ $ringkasDp->jumlahPembayaranMasuk > 1 ? 'Pembayaran' : 'DP' }}
                                                {{ \App\Support\Rupiah::format($ringkasDp->totalDibayar) }} sudah diterima.
                                                Sisa pelunasan <strong>{{ \App\Support\Rupiah::format($sisaPelunasan) }}</strong>.
                                                Silakan hubungi admin untuk pelunasan.
                                            </p>
                                            {{-- Nomor admin satu sumber (config/contact.php lewat wa_url()), tidak ditulis di view --}}
                                            <a href="{{ wa_url('Halo, saya ingin melunasi pembayaran program '.$program->title.' atas nama '.$pesanProgram->nama.'. Sisa pelunasan '.\App\Support\Rupiah::format($sisaPelunasan).'.') }}"
                                                target="_blank" rel="noopener" class="btn btn-light text-red fw-bold w-100 mt-2">
                                                <i class="bi bi-whatsapp me-1"></i> Hubungi admin via WhatsApp
                                            </a>
                                        @else
                                            <p class="mb-0">{{ $isPaidDp ? 'Terima kasih, pembayaran DP Anda sudah kami terima.' : 'Terima kasih, pembayaran Anda sudah kami terima.' }} Tidak ada pembayaran yang perlu dilakukan. Silakan cek email Anda atau hubungi admin untuk informasi selanjutnya.</p>
                                        @endif
                                    </div>
                                @elseif ($isManual && $isPending)
                                    <div class="mx-5 mt-3 text-center text-light" data-pembayaran-manual>
                                        <h5 class="text-light fw-bold"><i class="bi bi-info-circle-fill me-2"></i>Pembayaran melalui admin</h5>
                                        <p class="mb-2">Pembayaran untuk pendaftaran ini dilakukan langsung ke admin Trilogika. Hubungi admin.</p>
                                        {{-- Nomor admin satu sumber (config/contact.php lewat wa_url()), tidak ditulis di view --}}
                                        <a href="{{ wa_url('Halo, saya ingin melakukan pembayaran program '.$program->title.' atas nama '.$pesanProgram->nama.'.') }}"
                                            target="_blank" rel="noopener" class="btn btn-light text-red fw-bold w-100 mt-2">
                                            <i class="bi bi-whatsapp me-1"></i> Hubungi admin via WhatsApp
                                        </a>
                                    </div>
                                @elseif (! $canPay)
                                    <div class="mx-5 mt-3 text-center text-light">
                                        <h5 class="text-light fw-bold"><i class="bi bi-x-circle-fill me-2"></i>{{ $judulTutup }}</h5>
                                        <p class="mb-2">{{ $isiTutup }} Silakan daftar ulang untuk mendapatkan tagihan baru.</p>
                                        <a href="{{ $daftarUlangUrl }}" class="btn btn-light text-red fw-bold w-100 mt-2">Daftar Ulang</a>
                                    </div>
                                @else
                                <div class="mx-5 mt-3">
                                    {{-- <a href="" class="btn btn-light w-100 text-red fw-bold">Bayar sekarang</a> --}}

                                    <button class="btn btn-light text-red fw-bold w-100 mt-2" type="button"
                                        data-bs-toggle="modal" data-bs-target="#termsModal">Bayar
                                        sekarang</button>
                                    <p class="mt-3 text-center" style="font-size: 15px;">Petunjuk cara pembayaran klik <a
                                            href="{{ route('payment.method') }}"
                                            class="text-light text-decoration-underline" target="_blank">disini</a></p>
                                </div>
                                @endif
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </section>


        @if ($canPay)
        <!-- Terms Modal -->
        <div class="modal fade" id="termsModal" tabindex="-1" aria-labelledby="termsModalLabel" aria-hidden="true"
            data-bs-backdrop="static" data-bs-keyboard="false">
            <div class="modal-dialog modal-dialog-scrollable modal-lg">
                <div class="modal-content border-0 shadow">
                    <div class="modal-header text-white" style="background-color: #8D1310;">
                        <h5 class="modal-title fw-bold text-white" id="termsModalLabel">
                            <i class="bi bi-shield-check me-2 text-white"></i>Syarat dan Ketentuan
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                            aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4" style="font-size: 0.95rem; line-height: 1.6; color: #444;">
                        <h6 class="fw-bold mb-3 text-dark">Lembaga Pelatihan Trilogika Edutama</h6>
                        <p>Selamat datang di sistem pendaftaran Trilogika Edutama. Sebelum melanjutkan pendaftaran, Anda
                            diwajibkan untuk membaca dan menyetujui seluruh ketentuan di bawah ini. Dengan mencentang kotak
                            persetujuan, Anda dianggap telah memahami dan tunduk pada aturan operasional kami.</p>

                        <h6 class="fw-bold mt-4 mb-2" style="color: #8D1310;">1. STATUS PENDAFTARAN &
                            PEMBAYARAN</h6>
                        <ol type="A" class="mb-3">
                            <li>Pendaftaran peserta hanya dianggap sah apabila telah melengkapi data diri dan melakukan
                                pembayaran sesuai tagihan (invoice).</li>
                            <li>Konfirmasi kepesertaan akan dilakukan oleh Staff Administrasi Keuangan setelah dana
                                terverifikasi masuk ke rekening lembaga.</li>
                            <li>Trilogika Edutama berhak menolak pendaftaran jika kuota kelas telah terpenuhi atau ditemukan
                                ketidaksesuaian data.</li>
                        </ol>

                        <h6 class="fw-bold mt-4 mb-2" style="color: #8D1310;">2. KETENTUAN KEHADIRAN &
                            PELAKSANAAN</h6>
                        <ol type="A" class="mb-3">
                            <li>Peserta wajib mengikuti jadwal pelatihan sesuai dengan agenda yang diterbitkan oleh Lembaga
                                melalui Kanal Resmi Lembaga.</li>
                            <li>Untuk pelatihan luring, peserta wajib mematuhi protokol kesehatan dan tata tertib lokasi
                                yang berlaku.</li>
                            <li>Untuk pelatihan daring, peserta bertanggung jawab penuh atas stabilitas koneksi internet dan
                                perangkat masing-masing.</li>
                            <li>Ketidakhadiran tanpa pemberitahuan maks. H-1 dapat mengakibatkan hak kepesertaan hangus.
                            </li>
                        </ol>

                        <h6 class="fw-bold mt-4 mb-2" style="color: #8D1310;">3. KEBIJAKAN RESCHEDULE &
                            REFUND</h6>
                        <ol type="A" class="mb-3">
                            <li>Lembaga berhak melakukan reschedule (penjadwalan ulang) jika terjadi kondisi darurat atau
                                instruktur berhalangan tetap, dengan pemberitahuan resmi kepada peserta.</li>
                            <li>Jika terjadi reschedule oleh lembaga, peserta berhak mengikuti jadwal baru atau meminta
                                pengembalian dana sesuai kebijakan yang berlaku. Pengembalian dana dilaksanakan maksimal H+3
                                sejak permintaan pengembalian dana atau sejak tanggal diumumkannya reschedule tersebut.</li>
                            <li>Jika terjadi permintaan reschedule oleh peserta, maka diberikan kesempatan satu kali
                                reschedule secara gratis. Permintaan reschedule kedua dan seterusnya dikenakan biaya
                                administrasi sebesar Rp 500.000,- (lima ratus ribu rupiah) per pergantian jadwal.</li>
                            <li>Permintaan refund oleh peserta tunduk pada biaya administrasi dan batas waktu pengajuan
                                sebelum kelas dimulai.</li>
                            <li>Permintaan refund maksimal H-7 kegiatan akan dilaksanakan secara penuh 100%,</li>
                            <li>Permintaan refund maksimal H-3 kegiatan akan dilaksanakan sebesar 75% dari biaya pendaftaran
                                (tidak termasuk admin).</li>
                            <li>Permintaan refund maksimal H-1 kegiatan akan dilaksanakan sebesar 50% dari biaya pendaftaran
                                (tidak termasuk admin).</li>
                            <li>Permintaan refund pada hari H kegiatan tidak diperkenankan.</li>
                        </ol>

                        <h6 class="fw-bold mt-4 mb-2" style="color: #8D1310;">4. MATERI & HAK KEKAYAAN
                            INTELEKTUAL</h6>
                        <ol type="A" class="mb-3">
                            <li>Seluruh kurikulum, silabus, modul, dan bank soal adalah hak intelektual milik Trilogika
                                Edutama.</li>
                            <li>Peserta dilarang keras merekam, menyebarluaskan, atau memperjualbelikan materi pelatihan
                                dalam bentuk apapun tanpa izin tertulis dari Direktur Utama.</li>
                        </ol>

                        <h6 class="fw-bold mt-4 mb-2" style="color: #8D1310;">5. SERTIFIKASI & EVALUASI
                        </h6>
                        <ol type="A" class="mb-3">
                            <li>Sertifikat pelatihan hanya diberikan kepada peserta yang memenuhi syarat kehadiran minimal
                                dan menyelesaikan tugas/evaluasi.</li>
                            <li>Sertifikat kompetensi BNSP hanya diberikan kepada peserta yang direkomendasikan / dinyatakan
                                Kompeten oleh Asesor. Adapun rentang proses penerbitan Sertifikat Kompetensi BNSP adalah 21
                                – 30 hari kerja sejak kegiatan Asesmen.</li>
                            <li>Peserta wajib mengisi survei kepuasan pasca-pelatihan sebagai masukan peningkatan kualitas
                                layanan.</li>
                            <li>Nol kesalahan pada data sertifikat sangat kami utamakan; peserta wajib memastikan nama dan
                                identitas yang diinput saat registrasi sudah akurat.</li>
                        </ol>

                        <hr class="my-4">

                        <div class="p-3 rounded border"
                            style="background-color: #f8f9fa; border-left: 4px solid #8D1310 !important;">
                            <h6 class="fw-bold mb-2">Pernyataan Persetujuan:</h6>
                            <p class="mb-0 fst-italic text-secondary">"Saya menyatakan bahwa saya telah berusia cakap
                                menurut hukum atau diwakili secara sah oleh wali saya. Saya menjamin bahwa seluruh informasi
                                yang saya berikan adalah benar dan akurat. Saya telah membaca, memahami, dan menyetujui
                                seluruh Syarat dan Ketentuan Trilogika Edutama."</p>
                        </div>
                    </div>
                    <div class="modal-footer d-flex flex-column align-items-stretch border-top-0 pt-0 pb-4 px-4">
                        <button type="button" class="btn fw-bold py-2 shadow-sm text-white" id="confirm-pay-button"
                            style="background-color: #198754;">
                            <i class="bi bi-check2-circle me-1"></i>Saya menyetujui syarat dan ketentuan yang berlaku - Lanjutkan Pembayaran
                            <i class="bi bi-arrow-right-circle ms-1"></i>
                        </button>
                        <p class="small text-secondary text-center mb-0" id="terms-clickwrap-note">
                            Dengan menekan tombol di atas, Anda menyatakan telah membaca dan menyetujui Syarat dan Ketentuan di atas.
                        </p>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </main>
@endsection
@section('script')
    @if ($canPay)
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ config('midtrans.snap_url') }}" data-client-key="{{ config('midtrans.client_key') }}"></script>

    <script type="text/javascript">
        // Meta Pixel: InitiateCheckout (hanya pesanan berbayar yang masih menunggu pembayaran; payload dari server).
        @if (!empty($metaCheckout))
        try { window.metaTrack && window.metaTrack(@json($metaCheckout, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); } catch (e) {}
        @endif

        const check = @json((bool) $check);
        if (check) {
            const countDownTime = new Date(@json($expiresAt->toIso8601String())).getTime();
            const x = setInterval(function () {
                const now = new Date().getTime();

                const distance = countDownTime - now;
                // Jam tidak dimodulo hari: jendela bayar 24 jam harus tampil "23j ..", bukan kembali ke 0.
                const hours = Math.floor(distance / (1000 * 60 * 60));
                const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
                const seconds = Math.floor((distance % (1000 * 60)) / 1000);

                document.getElementById("countdown").innerHTML = "Selesaikan pembayaran dalam " + hours + "j " +
                    minutes + "m " + seconds + "d ";

                if (distance < 0) {
                    clearInterval(x);
                    document.getElementById("countdown").innerHTML = "Waktu habis";
                    // Transaksi Midtrans sudah ditutup: tombol bayar tidak boleh bisa dipakai lagi.
                    document.querySelectorAll('#confirm-pay-button, [data-bs-target="#termsModal"]').forEach(function (b) { b.dataset.waktuHabis = '1'; b.disabled = true; });
                }
            }, 1000);

        }


        // Tombol konfirmasi dikunci selama popup Snap terbuka (cegah klik ganda), lalu dibuka lagi bila pembayaran
        // belum selesai (popup ditutup, pending, error) supaya peserta bisa mencoba lagi dari modal yang sama.
        var sudahBayar = false;
        function bukaKembaliTombolKonfirmasi() {
            var tombol = document.getElementById('confirm-pay-button');
            // Jangan buka lagi bila pembayaran sudah selesai atau hitung mundur sudah habis (data-waktu-habis diset skrip hitung mundur).
            if (tombol && !sudahBayar && tombol.dataset.waktuHabis !== '1') {
                tombol.disabled = false;
            }
        }

        document.getElementById('confirm-pay-button').onclick = function () {
            this.disabled = true; // cegah klik ganda; dibuka lagi lewat bukaKembaliTombolKonfirmasi()

            // Tutup modal
            var termsModalEl = document.getElementById('termsModal');
            if (termsModalEl) {
                var termsModal = bootstrap.Modal.getInstance(termsModalEl);
                if (termsModal) {
                    termsModal.hide();
                }
            }

            // Skrip Snap gagal dimuat (diblokir peramban/jaringan): beri tahu peserta, jangan biarkan tombol terkunci.
            if (typeof snap === 'undefined') {
                bukaKembaliTombolKonfirmasi();
                Swal.fire({
                    title: 'Gagal',
                    text: 'Halaman pembayaran belum termuat. Silahkan muat ulang halaman ini.',
                    icon: 'error',
                    confirmButtonText: 'OK',
                    customClass: {
                        confirmButton: 'btn btn-danger',
                    },
                    buttonsStyling: false,
                });
                return;
            }

            // SnapToken acquired from previous step
            snap.pay(@json($pesanProgram->snap_token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), {
                // Optional
                onSuccess: function (result) {
                    /* You may add your own js here, this is just example */
                    // document.getElementById('result-json').innerHTML += JSON.stringify(result, null, 2);

                    // Meta Pixel: Purchase - pembayaran sukses. Payload (value = harga pesanan, eventID) dari server;
                    // satu pesanan paling banyak satu Purchase per perangkat (penjaga di metaTrack).
                    @if (!empty($metaPurchase))
                    try { window.metaTrack && window.metaTrack(@json($metaPurchase, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); } catch (e) {}
                    @endif
                    // Pembayaran sudah selesai: matikan tombol bayar supaya tidak dibayar/dihitung dua kali.
                    sudahBayar = true;
                    try {
                        document.querySelectorAll('#confirm-pay-button, [data-bs-target="#termsModal"]').forEach(function (b) { b.disabled = true; });
                    } catch (e) {}

                    // Google Ads Conversion Event
                    const googleAdsId = @json(config('services.google.ads_id'));
                    const googleAdsLabel = @json(config('services.google.ads_conversion_label'));
                    if (typeof gtag !== 'undefined' && googleAdsId && googleAdsLabel) {
                        gtag('event', 'conversion', {
                            'send_to': googleAdsId + '/' + googleAdsLabel,
                            'value': @json((float) $pesanProgram->harga),
                            'currency': 'IDR',
                            'transaction_id': @json($pesanProgram->uuid)
                        });
                    }

                    Swal.fire({
                        title: 'Success',
                        text: 'Transaksi sukses silahkan cek email anda!',
                        icon: 'success',
                        confirmButtonText: 'Done!',
                        customClass: {
                            confirmButton: 'btn btn-success',
                        },
                        buttonsStyling: false,
                    });
                    fetch(@json(route('pay.success', $pesanProgram->uuid)), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            //csrf token
                            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                        },
                    })
                        .then(response => response.json())
                        .then(data => {
                            console.log(data);
                        })
                        .catch(error => {
                            console.error('Error:', error);
                        });
                },
                // Optional
                onPending: function (result) {
                    /* You may add your own js here, this is just example */
                    // document.getElementById('result-json').innerHTML += JSON.stringify(result, null, 2);
                    Swal.fire({
                        title: 'Pending',
                        text: 'Menunggu proses transaksi!',
                        icon: 'info',
                        confirmButtonText: 'Done!',
                        customClass: {
                            confirmButton: 'btn btn-info',
                        },
                        buttonsStyling: false,
                    });
                    bukaKembaliTombolKonfirmasi();


                },
                // Optional
                onError: function (result) {
                    /* You may add your own js here, this is just example */
                    // document.getElementById('result-json').innerHTML += JSON.stringify(result, null, 2);
                    Swal.fire({
                        title: 'Gagal',
                        text: 'Transaksi anda gagal silahkan coba lagi!',
                        icon: 'error',
                        confirmButtonText: 'Done!',
                        customClass: {
                            confirmButton: 'btn btn-danger',
                        },
                        buttonsStyling: false,
                    });
                    bukaKembaliTombolKonfirmasi();
                },
                // Popup ditutup peserta sebelum pembayaran selesai
                onClose: function () {
                    bukaKembaliTombolKonfirmasi();
                }
            });
        };
    </script>
    @endif
@endsection