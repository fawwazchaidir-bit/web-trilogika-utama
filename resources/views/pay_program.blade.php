@extends('layouts.main')
@section('meta')
    <!-- csrf token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection
@section('style')
    <style>
        html,
        body {
            overflow-x: hidden;
        }

        #pay-button:hover {
            background-color: red;
            border-color: red;
        }

        /* Akordion */
        h1 {
            text-align: center;
        }

        input {
            position: absolute;
            opacity: 0;
            z-index: -1;
        }

        .accordion-wrapper {
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 4px 4px -2px rgba(0, 0, 0, 0.5);
            width: 600px;
            margin: 0 auto;
        }

        .accordion {
            width: 100%;
            color: white;
            overflow: hidden;
            margin-bottom: 16px;
        }

        .accordion:last-child {
            margin-bottom: 0;
        }

        .accordion-label {
            display: flex;
            -webkit-box-pack: justify;
            justify-content: space-between;
            padding: 16px;
            background: rgba(4, 57, 94, .8);
            font-weight: bold;
            cursor: pointer;
            font-size: 20px;
            align-items: center;
            /* Menyejajarkan elemen vertikal */
        }

        .accordion-label:hover {
            background: rgba(4, 57, 94, 1);
        }

        .accordion-label::after {
            content: "\276F";
            width: 16px;
            height: 16px;
            text-align: center;
            -webkit-transition: all 0.3s;
            transition: all 0.3s;
        }

        .accordion-content {
            max-height: 0;
            padding: 0 16px;
            color: rgba(4, 57, 94, 1);
            background: white;
            -webkit-transition: all 0.3s;
            transition: all 0.3s;
        }

        .accordion-content p {
            margin: 0;
            color: rgba(4, 57, 94, .7);
            font-size: 18px;
        }

        input:checked+.accordion-label {
            background: rgba(4, 57, 94, 1);
        }

        input:checked+.accordion-label::after {
            -webkit-transform: rotate(90deg);
            transform: rotate(90deg);
        }

        input:checked~.accordion-content {
            max-height: 100vh;
            padding: 16px;
        }

        @media (max-width: 768px) {

            /* Sesuaikan lebar accordion-wrapper pada layar kecil */
            .accordion-wrapper {
                width: 100%;
                margin: 0 8px;
                /* Tambahkan margin sedikit di kiri-kanan */
            }

            /* Sesuaikan padding dan font-size pada label accordion */
            .accordion-label {
                font-size: 16px;
                /* Kurangi ukuran font */
                padding: 12px;
                /* Kurangi padding */
            }

            /* Sesuaikan ukuran dan padding pada konten accordion */
            .accordion-content {
                font-size: 14px;
            }

            /* Kurangi ukuran font pada konten paragraf */
            .accordion-content p {
                font-size: 14px;
            }
        }

        /*  */
    </style>
@endsection
@php
    use Carbon\Carbon;

    $time = Carbon::parse($pesanProgram->created_at)
        ->addHours(2)
        ->isoFormat('YYYY-MM-DD HH:mm:ss');
    $check = true;
    if ($pesanProgram->status !== 'process_dp' && $pesanProgram->status !== 'process_full') {
        $check = false;
    }
@endphp
@section('content')
    <section class="contact-us" id="top">
        <div class="container">
            <div class="d-flex justify-content-center align-items-center">
                <div class="col-10">
                    <div class="card mb-3">
                        <div class="row g-0">
                            <div class="col-md-4">
                                <img src="{{ asset('image/program/' . $program->image) }}" class="img-fluid rounded-start p-3"
                                    alt="...">
                            </div>
                            <div class="col-md-8 d-flex flex-column justify-content-between">
                                <!-- Flexbox di sini untuk tata letak vertikal -->
                                <div class="card-body d-flex flex-column justify-content-between">
                                    <!-- Tambahkan flex di card-body -->
                                    <div class=""> <!-- Bagian konten atas -->
                                        <h1 class="card-title">Payment Detail</h1>
                                    </div>
                                    <div class=""> <!-- Bagian untuk harga dan tombol di bawah -->
                                        <label for="" class="text-muted"> Program Pelatihan</label>
                                        <p class="card-text fw-bold">Pelatihan : {{ $program->title }}</p>
                                        <label for="" class="text-muted">Nama</label>
                                        <p class="card-text fw-bold">{{ $pesanProgram->nama }}</p>

                                    </div>
                                    <div class="mt-3 d-grid gap-2">
                                        <div id="countdown" class="text-center text-primary fw-bold"></div>
                                        <button type="button" id="pay-button" class="btn btn-lg btn-primary ">KLIK BAYAR
                                            DISINI SEKARANG <br><small class="fst-italic">CLICK TO PAY</small></button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

            <div class="d-flex justify-content-center align-items-center">
                <div class="col-lg-10 mt-2">
                    <div class="card rounded-4 bg-white">
                        <div class="card-body">
                            <h3 class="card-title text-center">Metode Pembayaran</h3>
                            <div class="accordion-wrapper">
                                <div class="accordion">
                                    <input type="radio" name="radio-a" id="check1" checked>
                                    <label class="accordion-label" for="check1">Via Mandiri
                                    </label>
                                    <div class="accordion-content">
                                        <b>Livin by Mandiri</b>
                                        <ol>
                                            <li>Pilih pembayaran pada menu utama.</li>
                                            <li>Pilih E-commerce.</li>
                                            <li>Pilih Midtrans pada kolom penyedia layanan.</li>
                                            <li>Masukkan nomor akun virtual pada kolom kode pembayaran.</li>
                                            <li>Klik lanjutkan untuk mengonfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>ATM Mandiri</b>
                                        <ol>
                                            <li>Pilih pembayaran pada menu utama.</li>
                                            <li>Pilih yang lain.</li>
                                            <li>Pilih multi pembayaran.</li>
                                            <li>Masukkan kode perusahaan Midtrans 70012.</li>
                                            <li>Masukkan kode pembayaran, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>Mandiri Internet Banking</b>
                                        <ol>
                                            <li>Pilih pembayaran pada menu utama.</li>
                                            <li>Pilih multi pembayaran.</li>
                                            <li>Pilih dari akun.</li>
                                            <li>Pilih Midtrans di kolom penyedia layanan.</li>
                                            <li>Masukkan kode pembayaran, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                    </div>
                                </div>
                                <div class="accordion">
                                    <input type="radio" name="radio-a" id="check2">
                                    <label class="accordion-label" for="check2">Via BCA</label>
                                    <div class="accordion-content">
                                        <b>M-BCA</b>
                                        <ol>
                                            <li>Pilih m-Transfer.</li>
                                            <li>Pilih rekening virtual BCA.</li>
                                            <li>Masukkan nomor rekening virtual BCA.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>ATM BCA</b>
                                        <ol>
                                            <li>Pilih transaksi lain pada menu utama.</li>
                                            <li>Pilih transfer.</li>
                                            <li>Pilih ke rekening virtual BCA.</li>
                                            <li>Masukkan nomor rekening virtual BCA.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>KLIK BCA</b>
                                        <ol>
                                            <li>Pilih transfer dana.</li>
                                            <li>Pilih transfer ke rekening virtual BCA.</li>
                                            <li>Masukkan nomor rekening virtual BCA.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                    </div>
                                </div>
                                <div class="accordion">
                                    <input type="radio" name="radio-a" id="check3">
                                    <label class="accordion-label" for="check3">Via BRI</label>
                                    <div class="accordion-content">
                                        <b>Brimo</b>
                                        <ol>
                                            <li>Pilih pembayaran.</li>
                                            <li>Pilih BRIVA.</li>
                                            <li>Masukkan nomor BRIVA, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>ATM BRI</b>
                                        <ol>
                                            <li>Pilih transaksi lain pada menu utama.</li>
                                            <li>Pilih pembayaran.</li>
                                            <li>Pilih lainnya.</li>
                                            <li>Pilih BRIVA.</li>
                                            <li>Masukkan nomor BRIVA, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>IB BRI</b>
                                        <ol>
                                            <li>Pilih pembayaran & pembelian.</li>
                                            <li>Pilih BRIVA.</li>
                                            <li>Masukkan nomor BRIVA, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>Via Other Banks</b>
                                        <ol>
                                            <li>Pilih bank & saluran pembayaran pilihan Anda (ATM/internet/mobile banking).
                                            </li>
                                            <li>Pilih transfer ke bank lain.</li>
                                            <li>Masukkan nomor BRIVA.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                    </div>
                                </div>
                                <div class="accordion">
                                    <input type="radio" name="radio-a" id="check5">
                                    <label class="accordion-label" for="check5">Via BNI</label>
                                    <div class="accordion-content">
                                        <b>Mobile Banking</b>
                                        <ol>
                                            <li>Pilih transfer.</li>
                                            <li>Pilih penagihan akun virtual.</li>
                                            <li>Pilih akun debit yang ingin Anda gunakan.</li>
                                            <li>Masukkan nomor akun virtual, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>ATM BNI</b>
                                        <ol>
                                            <li>Pilih yang lain pada menu utama.</li>
                                            <li>Pilih transfer.</li>
                                            <li>Pilih ke rekening BNI.</li>
                                            <li>Masukkan nomor rekening pembayaran.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>Via Other Banks</b>
                                        <ol>
                                            <li>Pilih bank & saluran pembayaran pilihan Anda (ATM/internet/mobile banking).
                                            </li>
                                            <li>Pilih transfer ke bank lain.</li>
                                            <li>Masukkan nomor rekening virtual BNI.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>

                                    </div>
                                </div>
                                <div class="accordion">
                                    <input type="radio" name="radio-a" id="check6">
                                    <label class="accordion-label" for="check6">Via PermataBank</label>
                                    <div class="accordion-content">
                                        <b>ATM Permata/ALTO</b>
                                        <ol>
                                            <li>Pilih transaksi lain pada menu utama.</li>
                                            <li>Pilih pembayaran.</li>
                                            <li>Pilih pembayaran lain.</li>
                                            <li>Pilih akun virtual.</li>
                                            <li>Masukkan nomor akun virtual, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>Via Other Banks</b>
                                        <ol>
                                            <li>Pilih bank & saluran pembayaran pilihan Anda (ATM/internet/mobile banking).
                                            </li>
                                            <li>Pilih transfer ke bank lain.</li>
                                            <li>Masukkan nomor rekening virtual.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                    </div>
                                </div>
                                <div class="accordion">
                                    <input type="radio" name="radio-a" id="check7">
                                    <label class="accordion-label" for="check7">Via CimbNiaga</label>
                                    <div class="accordion-content">
                                        <b>OCTO Mobile</b>
                                        <ol>
                                            <li>Pilih menu transfer.</li>
                                            <li>Pilih transfer ke rekening CIMB Niaga lainnya.</li>
                                            <li>Pilih rekening sumber Anda: CASA atau rekening ponsel.</li>
                                            <li>Masukkan nomor rekening virtual.</li>
                                            <li>Masukkan jumlah yang harus dibayarkan.</li>
                                            <li>Ikuti petunjuk untuk menyelesaikan pembayaran.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>OCTO Clicks</b>
                                        <ol>
                                            <li>Pilih menu pembayaran tagihan.</li>
                                            <li>Pilih akun virtual seluler.</li>
                                            <li>Masukkan nomor akun virtual, lalu klik lanjutkan untuk memverifikasi detail.
                                            </li>
                                            <li>Pilih kirim OTP untuk melanjutkan.</li>
                                            <li>Masukkan OTP yang dikirim ke nomor seluler Anda, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                        <b>ATM CIMB Niaga</b>
                                        <ol>
                                            <li>Pilih menu pembayaran tagihan.</li>
                                            <li>Pilih akun virtual.</li>
                                            <li>Masukkan nomor akun virtual, lalu konfirmasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>

                                    </div>
                                </div>
                                <div class="accordion">
                                    <input type="radio" name="radio-a" id="check8">
                                    <label class="accordion-label" for="check8">Via Qris</label>
                                    <div class="accordion-content">
                                        <ol>
                                            <li>Buka aplikasi pembayaran yang mendukung QRIS.</li>
                                            <li>Unduh atau scan QRIS di monitor Anda.</li>
                                            <li>Konfirmasi pembayaran di aplikasi.</li>
                                            <li>Pembayaran selesai.</li>
                                        </ol><br>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
        </div>
    </section>
@endsection
@section('script')
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ config('midtrans.snap_url') }}" data-client-key="{{ config('midtrans.client_key') }}"></script>
    <script type="text/javascript">
        let check = '{{ $check }}';
        if (check) {
            const countDownTime = new Date('{{ $time }}').getTime();
            const x = setInterval(function() {
                const now = new Date().getTime();

                const distance = countDownTime - now;
                const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
                const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
                const seconds = Math.floor((distance % (1000 * 60)) / 1000);

                document.getElementById("countdown").innerHTML = "Selesaikan pembayaran dalam " + hours + "j " +
                    minutes + "m " + seconds + "d ";

                if (distance < 0) {
                    clearInterval(x);
                    document.getElementById("countdown").innerHTML = "Waktu habis";
                }
            }, 1000);

        }

        document.getElementById('pay-button').onclick = function() {
            // SnapToken acquired from previous step
            snap.pay('{{ $pesanProgram->snap_token }}', {
                // Optional
                onSuccess: function(result) {
                    /* You may add your own js here, this is just example */
                    // document.getElementById('result-json').innerHTML += JSON.stringify(result, null, 2);

                    // Google Ads Conversion Event
                    if (typeof gtag !== 'undefined' && '{{ config('services.google.ads_id') }}' && '{{ config('services.google.ads_conversion_label') }}') {
                        gtag('event', 'conversion', {
                            'send_to': '{{ config('services.google.ads_id') }}/{{ config('services.google.ads_conversion_label') }}',
                            'value': {{ $pesanProgram->harga }},
                            'currency': 'IDR',
                            'transaction_id': '{{ $pesanProgram->id }}'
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
                    fetch(`{{ route('pay.success', $pesanProgram->uuid) }}`, {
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
                            check = false;
                        })
                        .catch(error => {
                            console.error('Error:', error);
                        });
                },
                // Optional
                onPending: function(result) {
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



                },
                // Optional
                onError: function(result) {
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


                }
            });
        };
    </script>
@endsection
