@extends('layouts.front.main')
@php
    // Meta Pixel: form dimuat hanya mengirim PageView (otomatis dari komponen). Lead dikirim dari JS
    // setelah pendaftaran berhasil disimpan (payload dari server, lihat handler submit).

    // Get schedule_id from URL parameter
    $selectedScheduleId = request()->query('schedule_id');

    // Harga NULL (belum ditetapkan, mis. kursus LMS tanpa harga) atau negatif bukan gratis: pendaftaran ditutup di server.
    $priceUnset = $program->hasUnsetPrice();
@endphp
@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection
@section('style')
    <style>
        /* Enhanced form styling - softer borders for better UX */
        .form-control,
        .form-select {
            border: 1px solid #ced4da !important;
            border-radius: 6px;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #8C1007 !important;
            box-shadow: 0 0 0 2px rgba(140, 16, 7, 0.15) !important;
        }

        .form-check-input {
            border: 2px solid #333 !important;
            width: 1.2em;
            height: 1.2em;
        }

        .form-check-input:checked {
            background-color: #8C1007;
            border-color: #8C1007 !important;
        }

        .form-check-input:focus {
            box-shadow: 0 0 0 2px rgba(140, 16, 7, 0.15);
        }

        textarea.form-control {
            min-height: 80px;
        }

        /* Styling untuk kolom yang error (hanya muncul saat validasi) */
        .form-control.is-invalid,
        .form-select.is-invalid {
            border-color: #dc3545 !important;
            box-shadow: 0 0 0 2px rgba(220, 53, 69, 0.15) !important;
            background-color: rgba(220, 53, 69, 0.03);
        }

        /* Radio button group yang error */
        .radio-group-invalid {
            padding: 8px 12px;
            border-radius: 6px;
            border: 1px solid #dc3545;
            box-shadow: 0 0 0 2px rgba(220, 53, 69, 0.15);
            background-color: rgba(220, 53, 69, 0.03);
        }

        /* Pesan error per field */
        .field-error {
            color: #dc3545;
            font-size: 0.875rem;
            margin-top: 4px;
            display: none;
        }

        .field-error.show {
            display: block;
        }

        /* Consent checkbox styling */
        #persetujuan-wrapper {
            padding: 12px;
            border: 1px solid #ddd;
            border-radius: 8px;
            background: #f9f9f9;
        }

        #persetujuan-wrapper.is-invalid {
            border-color: #dc3545;
            background: #fff5f5;
        }

        .consent-error {
            color: #dc3545;
            font-size: 0.875rem;
            margin-top: 8px;
            display: none;
        }

        .consent-error.show {
            display: block;
        }
    </style>
@endsection
@section('content')
    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">
                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li><a href="{{ route('page.programs') }}">Program</a></li>
                        <li class="current">Formulir Pendaftaran</li>
                    </ol>
                </nav>
            </div>
        </div>
        <!-- End Page Title -->

        <!-- Starter Section Section -->
        <section id="starter-section" class="starter-section section ">
            <div class="container-fluid">
                <div class="row px-1">
                    <div class="col-12 col-lg-9 mx-auto mb-5">
                        <div class="card shadow">
                            <!-- <img src="https://dummyimage.com/800x200" alt="" class="img-fluid rounded-top"> -->
                            <div class="card-header text-bg-primary-2 p-4">
                                <h1 class="h3 card-title">Formulir Pendaftaran</h1>
                                <p class="card-text mb-3">Silahkan isi formulir berikut ini untuk mendaftar di program
                                    ( {{ $program->title }} )</p>
                            </div>

                            @if ($programClosed ?? false)
                                <div class="alert alert-warning m-4 d-flex align-items-center" role="alert">
                                    <i class="bi bi-exclamation-triangle-fill fs-4 me-3"></i>
                                    <div>
                                        <strong>Pendaftaran Ditutup!</strong><br>
                                        Mohon maaf, pendaftaran untuk program <strong>{{ $program->title }}</strong> saat
                                        ini sudah ditutup.
                                        Silakan hubungi kami untuk informasi lebih lanjut atau cek program lainnya.
                                    </div>
                                </div>
                            @endif

                            @if ($priceUnset)
                                <div class="alert alert-warning m-4 d-flex align-items-center" role="alert">
                                    <i class="bi bi-exclamation-triangle-fill fs-4 me-3"></i>
                                    <div>
                                        <strong>Harga belum tersedia.</strong><br>
                                        Harga program ini belum ditetapkan, sehingga pendaftaran belum dapat dilakukan.
                                        Silakan hubungi kami untuk informasi lebih lanjut.
                                    </div>
                                </div>
                            @endif

                            <!-- <div class="text-bg-primary-2 p-2"></div> -->
                            <form id="formPendaftaran" action="{{ route('pesan.program.store') }}" method="POST" @if (($programClosed ?? false) || $priceUnset) style="pointer-events: none; opacity: 0.5;" @endif>
                                @csrf
                                @if ($errors->any())
                                    <div class="alert alert-danger">
                                        <ul>
                                            @foreach ($errors->all() as $error)
                                                <li>{{ $error }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                                <input type="hidden" name="id_program" value="{{ $program->id }}">
                                {{-- pilih jadwal start --}}
                                <div class="card-body p-4 border-bottom">
                                    <h5 class="mb-3">📅 Pilih Jadwal</h5>

                                    <div class="mb-3">
                                        <label class="form-label">Jadwal *</label>

                                        <select name="program_schedule_id" class="form-select" required>
                                            <option value="" disabled {{ !$selectedScheduleId ? 'selected' : '' }}>
                                                Pilih jadwal</option>

                                            {{-- $schedules sudah difilter di CheckoutController::form (hanya jadwal yang masih terbuka). --}}
                                            @foreach ($schedules as $schedule)
                                                <option value="{{ $schedule->id }}" {{ $selectedScheduleId == $schedule->id ? 'selected' : '' }}>
                                                    {{ optional($schedule->start_time)->format('d M Y H:i') }}
                                                    -
                                                    {{ optional($schedule->end_time)->format('d M Y H:i') }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                {{-- pilih jadwal end --}}

                                {{-- data diri peserta start --}}
                                <div class="card-body p-4 border-bottom">
                                    <div class="mb-5">
                                        <h5 class="mb-4 text-primary border-bottom pb-2">Informasi Pribadi</h5>
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="form-label">Nama Lengkap *</label>
                                                <input type="text" name="nama" class="form-control" maxlength="255"
                                                    placeholder="Contoh: Budi Santoso" required>
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label">Tempat Lahir *</label>
                                                <input type="text" name="tempat_lahir" class="form-control" maxlength="255"
                                                    placeholder="Contoh: Jakarta">
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label">Tanggal Lahir *</label>
                                                <input type="date" name="tgl_lahir" class="form-control" min="1940-01-02"
                                                    max="{{ now()->subDay()->toDateString() }}">
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label">Jenis Kelamin *</label>
                                                <div class="d-flex gap-4 pt-2">
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="radio" name="jenis_kelamin"
                                                            value="L">
                                                        <label class="form-check-label">Laki-laki</label>
                                                    </div>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="radio" name="jenis_kelamin"
                                                            value="P">
                                                        <label class="form-check-label">Perempuan</label>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="mb-5">
                                        <h5 class="mb-4 text-primary border-bottom pb-2">Informasi Kontak</h5>
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="form-label">Email *</label>
                                                <input type="email" name="email" class="form-control" maxlength="255"
                                                    pattern="[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}$"
                                                    title="Masukkan email yang valid, contoh: nama@email.com"
                                                    placeholder="Contoh: nama@email.com" required>
                                                <div class="field-error" id="emailError"></div>
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label">Nomor Telepon *</label>
                                                <input type="tel" name="no_hp" class="form-control" inputmode="numeric"
                                                    pattern="[0-9]*" minlength="9" maxlength="15"
                                                    onkeypress="return event.charCode >= 48 && event.charCode <= 57"
                                                    placeholder="Contoh: 08123456789" required>
                                            </div>

                                            <div class="col-12">
                                                <label class="form-label">Alamat KTP *</label>
                                                <textarea name="alamat_ktp" class="form-control" rows="2" maxlength="255"
                                                    placeholder="Alamat lengkap (Desa, Kecamatan, Kota/Kab, Prov)"
                                                    required></textarea>
                                            </div>

                                            <div class="col-12">
                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                    <label class="form-label mb-0">Alamat Saat Ini / Domisili *</label>
                                                    <div class="form-check mb-0">
                                                        <input class="form-check-input" type="checkbox" id="sameAsKtp"
                                                            style="width: 1em; height: 1em;">
                                                        <label class="form-check-label small" for="sameAsKtp">
                                                            Sama dengan KTP
                                                        </label>
                                                    </div>
                                                </div>
                                                <textarea name="alamat_domisili" class="form-control" rows="2" maxlength="255"
                                                    placeholder="Alamat lengkap (RT/RW, Desa, Kec, Kab, Prov) dan Kode Pos"
                                                    required></textarea>
                                                <div id="alamatDomisiliHelp" class="form-text">
                                                    <i class="bi bi-info-circle me-1"></i>Harap lengkapi detail rumah /
                                                    gedung dan <strong>Kode Pos</strong> untuk keperluan pengiriman
                                                    resi/sertifikat fisik.
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="mb-2">
                                        <h5 class="mb-4 text-primary border-bottom pb-2">Informasi Karir & Pendidikan</h5>
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="form-label">Pendidikan Terakhir *</label>
                                                <select class="form-select" name="pendidikan" required>
                                                    <option value="" disabled selected>Pilih...</option>
                                                    <option value="SD">SD</option>
                                                    <option value="SMP">SMP</option>
                                                    <option value="SMA/Sederajat">SMA/Sederajat</option>
                                                    <option value="D1">D1</option>
                                                    <option value="D2">D2</option>
                                                    <option value="D3">D3</option>
                                                    <option value="D4">D4</option>
                                                    <option value="S1">S1</option>
                                                    <option value="S2">S2</option>
                                                    <option value="S3">S3</option>
                                                </select>
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label">Sekolah / Universitas *</label>
                                                <input type="text" name="nama_sekolah" class="form-control" maxlength="255"
                                                    placeholder="Contoh: Universitas Gadjah Mada" required>
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label">Profesi / Jabatan *</label>
                                                <input type="text" name="profesi" class="form-control" maxlength="255"
                                                    placeholder="Contoh: Manager Operasional / Mahasiswa" required>
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label">Perusahaan / Organisasi *</label>
                                                <input type="text" name="instansi" class="form-control" maxlength="255"
                                                    placeholder="Contoh: PT. Maju Bersama / Instansi Pemerintahan" required>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="card-body p-4 border-bottom">
                                    {{-- Pilih Tipe Pembayaran (Full / DP) --}}
                                    <div class="mb-4 payment text-bg-primary-2 p-4 rounded">
                                        <label for="" class="form-label fs-5">Tipe Pembayaran *</label>
                                        <div class="form-text text-light mb-2" style="opacity: 0.9;">Harap memilih salah
                                            satu</div>
                                        <div class="d-flex gap-3 mb-3">
                                            <input type="radio" class="btn-check" id="success-outlined" autocomplete="off"
                                                checked name="harga" value="FULL">
                                            <label class="btn btn-outline-light" for="success-outlined">{{ $program->isFree() ? 'Gratis (tanpa pembayaran)' : 'Full payment ' . $program->harga_label }}</label>
                                            @if ($program->harga > 0 && $program->harga_dp > 10000)
                                                <input type="radio" class="btn-check" id="danger-outlined" autocomplete="off"
                                                    name="harga" value="DP">
                                                <label class="btn btn-outline-light" for="danger-outlined">DP Down payment
                                                    Rp
                                                    {{ number_format($program->harga_dp, 0, ',', '.') }}</label>
                                            @endif
                                        </div>
                                    </div>

                                    {{-- Pilih Metode Pembayaran --}}
                                    @php
                                        $channels = config('payment.channels');
                                        $feeCalculator = app(\App\Services\Payment\AdminFeeCalculator::class);
                                    @endphp
                                    <div class="mb-4 payment text-bg-secondary p-4 rounded">
                                        <label class="form-label fs-5">Metode Pembayaran *</label>
                                        <div class="form-text text-light mb-2" style="opacity: 0.9;">Pilih cara bayar
                                        </div>
                                        <div class="d-flex flex-wrap gap-3">
                                            @foreach ($channels as $key => $channel)
                                                <input type="radio" class="btn-check" id="method-{{ $key }}" autocomplete="off"
                                                    name="payment_method" value="{{ $key }}" {{ $loop->first ? 'checked' : '' }}
                                                    data-type="{{ $channel['type'] }}"
                                                    data-label="{{ $channel['type'] === 'flat' ? 'Biaya Layanan' : 'Biaya layanan '.$channel['label'].' (termasuk PPN)' }}"
                                                    @if ($channel['type'] === 'flat')
                                                        data-fee="{{ $channel['fee'] }}"
                                                    @else
                                                        data-rate="{{ json_encode($feeCalculator->rate($channel)) }}"
                                                    @endif>
                                                <label class="btn btn-outline-light" for="method-{{ $key }}">
                                                    {{ $channel['label'] }}
                                                    @if ($channel['type'] === 'flat')
                                                        <small>(+ Rp
                                                            {{ number_format($channel['fee'], 0, ',', '.') }})</small>
                                                    @else
                                                        <small>(+ {{ number_format($feeCalculator->rate($channel) * 100, 3, ',', '.') }}% termasuk PPN)</small>
                                                    @endif
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>

                                    {{-- Kode Promo (Hanya untuk Full Payment) --}}
                                    <div class="mb-4 p-4 rounded border" id="promo-section"
                                        style="background-color: #f8f9fa;">
                                        <label class="form-label fs-5"><i class="bi bi-gift me-2"></i>Kode Promo</label>
                                        <div class="form-text text-muted mb-2">Opsional. Masukkan kode promo jika ada (hanya
                                            berlaku untuk pembayaran Full)</div>
                                        <input type="hidden" name="referral_code_id" id="referral_code_id" value="">
                                        <input type="hidden" name="promo_code_id" id="promo_code_id" value="">
                                        <div class="input-group">
                                            <input type="text" class="form-control" id="promo_code_input" name="promo_code"
                                                placeholder="Masukkan kode promo" maxlength="50"
                                                style="text-transform: uppercase;">
                                            <button type="button" class="btn btn-outline-primary" id="btn-apply-promo"
                                                onclick="applyPromoCode()">
                                                <i class="bi bi-check-circle me-1"></i>Terapkan
                                            </button>
                                        </div>
                                        <div id="promo-feedback" class="mt-2" style="display: none;"></div>
                                    </div>

                                    {{-- Rincian Biaya --}}
                                    <div class="bg-light text-dark rounded p-3 mt-3">
                                        <div class="d-flex justify-content-between mb-1">
                                            <span>Harga Program:</span>
                                            <span id="harga-program">{{ $program->harga_label }}</span>
                                        </div>
                                        <div class="d-flex justify-content-between mb-1" id="row-diskon"
                                            style="display: none !important;">
                                            <span class="text-success"><i class="bi bi-tag-fill me-1"></i>Potongan
                                                Harga:</span>
                                            <span id="nilai-diskon" class="text-success">- Rp 0</span>
                                        </div>
                                        <div class="d-flex justify-content-between mb-1">
                                            <span id="label-biaya-layanan">Biaya Layanan:</span>
                                            <span id="biaya-layanan">Rp 0</span>
                                        </div>
                                        <hr class="my-2">
                                        <div class="d-flex justify-content-between fw-bold">
                                            <span>Total Bayar:</span>
                                            <span id="total-bayar">{{ $program->harga_label }}</span>
                                        </div>
                                    </div>
                                </div>

                                <!-- persetujuan -->
                                <div class="card-body p-4 border-bottom">
                                    <div class="mb-4 payment text-bg-warning p-4 rounded">
                                        <div class="row">
                                            <div class="col-md-12">
                                                <div class="form-check">
                                                    <input type="checkbox" class="form-check-input" id="persetujuan"
                                                        onchange="toggleSubmitButton()" autocomplete="off" checked>
                                                    <label class="form-check-label" for="persetujuan"><u><strong>Saya
                                                                menyetujui
                                                                keikutsertaan
                                                                saya dalam program ini</u>.<br></strong> Saya memahami dan
                                                        menyetujui bahwa
                                                        informasi
                                                        yang
                                                        saya
                                                        berikan akan dijaga kerahasiaannya </label>
                                                </div>
                                                <div class="consent-error" id="consentError">
                                                    <i class="bi bi-exclamation-circle me-1"></i>Harap centang persetujuan
                                                    untuk melanjutkan pendaftaran.
                                                </div>

                                            </div>
                                        </div>
                                    </div>
                                    <div class="d-grid gap-2 col-6 mx-auto">
                                        <button type="submit" class="btn btn-lg btn-primary-2 px-3"
                                            id="submitBtn">Kirim</button>


                                        <a href="{{ url()->previous() }}" class="btn btn-outline-secondary">Kembali</a>
                                    </div>


                                </div>

                        </div>
                        </form>
                    </div>
                </div>
            </div>
            </div>
        </section>

        <!-- Terms Modal -->
        <div class="modal fade" id="termsModal" tabindex="-1" aria-labelledby="termsModalLabel" aria-hidden="true"
            data-bs-backdrop="static" data-bs-keyboard="false">
            <div class="modal-dialog modal-dialog-scrollable modal-lg">
                <div class="modal-content border-0 shadow">
                    <div class="modal-header text-white" style="background-color:  #8D1310;">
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

                        <h6 class="fw-bold mt-4 mb-2" style="color:  #8D1310;">1. STATUS PENDAFTARAN &
                            PEMBAYARAN</h6>
                        <ol type="A" class="mb-3">
                            <li>Pendaftaran peserta hanya dianggap sah apabila telah melengkapi data diri dan melakukan
                                pembayaran sesuai tagihan (invoice).</li>
                            <li>Konfirmasi kepesertaan akan dilakukan oleh Staff Administrasi Keuangan setelah dana
                                terverifikasi masuk ke rekening lembaga.</li>
                            <li>Trilogika Edutama berhak menolak pendaftaran jika kuota kelas telah terpenuhi atau ditemukan
                                ketidaksesuaian data.</li>
                        </ol>

                        <h6 class="fw-bold mt-4 mb-2" style="color:  #8D1310;">2. KETENTUAN KEHADIRAN &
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

                        <h6 class="fw-bold mt-4 mb-2" style="color:  #8D1310;">3. KEBIJAKAN RESCHEDULE &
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

                        <h6 class="fw-bold mt-4 mb-2" style="color:  #8D1310;">4. MATERI & HAK KEKAYAAN
                            INTELEKTUAL</h6>
                        <ol type="A" class="mb-3">
                            <li>Seluruh kurikulum, silabus, modul, dan bank soal adalah hak intelektual milik Trilogika
                                Edutama.</li>
                            <li>Peserta dilarang keras merekam, menyebarluaskan, atau memperjualbelikan materi pelatihan
                                dalam bentuk apapun tanpa izin tertulis dari Direktur Utama.</li>
                        </ol>

                        <h6 class="fw-bold mt-4 mb-2" style="color:  #8D1310;">5. SERTIFIKASI & EVALUASI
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
                            style="background-color: #f8f9fa; border-left: 4px solid  #8D1310 !important;">
                            <h6 class="fw-bold mb-2">Pernyataan Persetujuan:</h6>
                            <p class="mb-0 fst-italic text-secondary">"Saya menyatakan bahwa saya telah berusia cakap
                                menurut hukum atau diwakili secara sah oleh wali saya. Saya menjamin bahwa seluruh informasi
                                yang saya berikan adalah benar dan akurat. Saya telah membaca, memahami, dan menyetujui
                                seluruh Syarat dan Ketentuan Trilogika Edutama."</p>
                        </div>
                    </div>
                    <div class="modal-footer d-flex flex-column align-items-stretch border-top-0 pt-0 pb-4 px-4">
                        <div class="form-check mb-3 mx-auto">
                            <input class="form-check-input" type="checkbox" value="" id="agreeTerms"
                                style="width: 1.25rem; height: 1.25rem; cursor: pointer; border-color: #adb5bd;">
                            <label class="form-check-label ms-2 pt-1 text-dark" for="agreeTerms"
                                style="cursor: pointer; user-select: none;">
                                Saya menyetujui syarat dan ketentuan yang berlaku.
                            </label>
                        </div>
                        <button type="button" class="btn fw-bold py-2 shadow-sm text-white" id="confirm-pay-button" disabled
                            style="background-color: #8D1310;">
                            Lanjutkan Pembayaran <i class="bi bi-arrow-right-circle ms-1"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>

    </main>
@endsection
@section('script')
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ config('midtrans.snap_url') }}" data-client-key="{{ config('midtrans.client_key') }}"></script>
    @include('guest.partials.admin-fee-script')
    <script>
        // State untuk promo code
        let currentPromo = null;

        // Fungsi untuk toggle submit button berdasarkan checkbox persetujuan
        function toggleSubmitButton() {
            let checkBox = document.getElementById("persetujuan");
            let submitButton = document.getElementById("submitBtn");
            let wrapper = document.getElementById("persetujuan-wrapper");
            let errorMsg = document.getElementById("consentError");

            // Jika checkbox dicentang, tombol aktif dan hapus error
            submitButton.disabled = !checkBox.checked;

            if (checkBox.checked) {
                wrapper.classList.remove('is-invalid');
                errorMsg.classList.remove('show');
            }
        }

        // === AJAX Form Submission dengan Direct Midtrans Popup ===
        document.getElementById('formPendaftaran').addEventListener('submit', function (e) {
            e.preventDefault();

            // Jalankan validasi form secara eksplisit
            if (!validateForm(e)) {
                return;
            }

            // Show Terms Modal
            var termsModalEl = document.getElementById('termsModal');
            if (termsModalEl) {
                var termsModal = new bootstrap.Modal(termsModalEl);
                termsModal.show();
            }
        });

        document.getElementById('agreeTerms').addEventListener('change', function () {
            var btn = document.getElementById('confirm-pay-button');
            if (this.checked) {
                btn.disabled = false;
                btn.classList.add('btn-success');
                btn.classList.remove('btn-primary');
                btn.style.backgroundColor = '#198754';
            } else {
                btn.disabled = true;
                btn.classList.remove('btn-success');
                btn.classList.add('btn-primary');
                btn.style.backgroundColor = '#793a39ff';
            }
        });

        document.getElementById('confirm-pay-button').addEventListener('click', async function () {
            // Tutup modal
            var termsModalEl = document.getElementById('termsModal');
            if (termsModalEl) {
                var termsModal = bootstrap.Modal.getInstance(termsModalEl);
                if (termsModal) {
                    termsModal.hide();
                }
            }

            const form = document.getElementById('formPendaftaran');
            const submitBtn = document.getElementById('submitBtn');
            const originalBtnText = submitBtn.innerHTML;

            // Show loading state
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Memproses...';

            try {
                const formData = new FormData(form);

                const response = await fetch(form.action, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                    }
                });

                const data = await response.json();

                // Meta Pixel: Lead (+ CompleteRegistration untuk gratis, InitiateCheckout untuk berbayar).
                // Hanya saat server menyatakan sukses; payload & eventID dari server; tidak memutus alur bila pixel mati.
                if (data.success && data.meta) {
                    try { window.metaTrackAll && window.metaTrackAll(data.meta.events); } catch (e) {}
                }

                if (data.success && data.free) {
                    // Total Rp0: pesanan sudah lunas di server, tidak ada popup Midtrans
                    Swal.fire({
                        title: 'Pendaftaran Berhasil!',
                        text: 'Pendaftaran Anda gratis dan sudah lunas. Silahkan konfirmasi admin untuk informasi selanjutnya.',
                        icon: 'success',
                        allowOutsideClick: false,
                        confirmButtonText: 'Lanjut',
                        customClass: { confirmButton: 'btn btn-success' },
                        buttonsStyling: false,
                    }).then(() => {
                        window.location.href = data.redirect_url;
                    });
                } else if (data.success && data.snap_token) {
                    // Langsung buka Midtrans popup
                    snap.pay(data.snap_token, {
                        onSuccess: function (result) {
                            // Meta Pixel: Purchase - hanya dari onSuccess. Payload dari server: value = harga pesanan
                            // (setelah promo, tanpa biaya layanan; DP = nominal DP), eventID Purchase:{id}.
                            try { window.metaTrack && data.meta && window.metaTrack(data.meta.purchase); } catch (e) {}

                            // Google Ads Conversion Event
                            const googleAdsId = @json(config('services.google.ads_id'));
                            const googleAdsLabel = @json(config('services.google.ads_conversion_label'));
                            if (typeof gtag !== 'undefined' && googleAdsId && googleAdsLabel) {
                                gtag('event', 'conversion', {
                                    'send_to': googleAdsId + '/' + googleAdsLabel,
                                    'value': @json((float) $program->harga_js),
                                    'currency': 'IDR',
                                    'transaction_id': data.order_id
                                });
                            }

                            // Update status pembayaran
                            fetch(`/pay-success/${data.order_id}`, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                                },
                            });

                            const userName = document.querySelector('input[name="nama"]')?.value || 'Peserta';
                            const programTitle = @json($program->title, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                            const waMessage = `Hi, saya ${userName} sudah mendaftar program ${programTitle}`;
                            const waUrl = `https://wa.me/{{ wa_number() }}?text=${encodeURIComponent(waMessage)}`;

                            Swal.fire({
                                title: 'Pembayaran Berhasil!',
                                text: 'Terima kasih! Silahkan konfirmasi admin untuk informasi selanjutnya.',
                                icon: 'success',
                                showCancelButton: false,
                                allowOutsideClick: false,
                                confirmButtonText: '<i class="bi bi-whatsapp"></i> Konfirmasi WA',
                                customClass: {
                                    confirmButton: 'btn btn-success'
                                },
                                buttonsStyling: false,
                            }).then((result) => {
                                if (result.isConfirmed) {
                                    window.open(waUrl, '_blank');
                                }
                                window.location.href = @json(route('page.programs'));
                            });
                        },
                        onPending: function (result) {
                            Swal.fire({
                                title: 'Menunggu Pembayaran',
                                text: 'Silahkan selesaikan pembayaran Anda.',
                                icon: 'info',
                                confirmButtonText: 'Lihat Detail Pembayaran',
                                customClass: { confirmButton: 'btn btn-info' },
                                buttonsStyling: false,
                            }).then(() => {
                                window.location.href = data.redirect_url;
                            });
                        },
                        onError: function (result) {
                            Swal.fire({
                                title: 'Pembayaran Gagal',
                                text: 'Terjadi kesalahan saat memproses pembayaran. Silahkan coba lagi.',
                                icon: 'error',
                                confirmButtonText: 'Coba Lagi',
                                customClass: { confirmButton: 'btn btn-danger' },
                                buttonsStyling: false,
                            });
                            submitBtn.disabled = false;
                            submitBtn.innerHTML = originalBtnText;
                        },
                        onClose: function () {
                            // User menutup popup sebelum menyelesaikan pembayaran
                            Swal.fire({
                                title: 'Pendaftaran Berhasil!',
                                html: 'Data Anda sudah tersimpan.<br>Silahkan selesaikan pembayaran untuk mengkonfirmasi pendaftaran.',
                                icon: 'info',
                                confirmButtonText: 'Bayar Sekarang',
                                showCancelButton: true,
                                cancelButtonText: 'Bayar Nanti',
                                customClass: {
                                    confirmButton: 'btn btn-primary me-2',
                                    cancelButton: 'btn btn-outline-secondary'
                                },
                                buttonsStyling: false,
                                allowOutsideClick: false,
                            }).then((result) => {
                                // Apapun yang dipilih, arahkan ke halaman pembayaran
                                window.location.href = data.redirect_url;
                            });
                        }
                    });
                } else {
                    // Handle validation errors
                    let errorMessage = 'Terjadi kesalahan. Silahkan periksa kembali form Anda.';
                    if (data.errors) {
                        errorMessage = Object.values(data.errors).flat().join('\n');
                    } else if (data.message) {
                        errorMessage = data.message;
                    }

                    Swal.fire({
                        title: 'Gagal',
                        text: errorMessage,
                        icon: 'error',
                        confirmButtonText: 'OK',
                        customClass: { confirmButton: 'btn btn-danger' },
                        buttonsStyling: false,
                    });

                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnText;
                }
            } catch (error) {
                console.error('Error:', error);
                Swal.fire({
                    title: 'Error',
                    text: 'Terjadi kesalahan jaringan. Silahkan coba lagi.',
                    icon: 'error',
                    confirmButtonText: 'OK',
                    customClass: { confirmButton: 'btn btn-danger' },
                    buttonsStyling: false,
                });

                submitBtn.disabled = false;
                submitBtn.innerHTML = originalBtnText;
            }
        });

        // Fungsi untuk membuat/menampilkan pesan error pada field
        function showFieldError(field, message) {
            // Cari atau buat element error
            let errorEl = field.parentElement.querySelector('.field-error');
            if (!errorEl) {
                errorEl = document.createElement('div');
                errorEl.className = 'field-error';
                field.parentElement.appendChild(errorEl);
            }
            errorEl.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>' + message;
            errorEl.classList.add('show');
            field.classList.add('is-invalid');
        }

        // Fungsi untuk menghapus pesan error pada field
        function clearFieldError(field) {
            const errorEl = field.parentElement.querySelector('.field-error');
            if (errorEl) {
                errorEl.classList.remove('show');
            }
            field.classList.remove('is-invalid');
        }

        // Fungsi untuk menghapus semua error
        function clearAllErrors() {
            document.querySelectorAll('.field-error').forEach(el => el.classList.remove('show'));
            document.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
            document.querySelectorAll('.radio-group-invalid').forEach(el => el.classList.remove('radio-group-invalid'));
        }

        // Fungsi validasi kode promo via API
        async function applyPromoCode() {
            const promoInput = document.getElementById('promo_code_input');
            const feedback = document.getElementById('promo-feedback');
            const btn = document.getElementById('btn-apply-promo');
            const hiddenPromoInput = document.getElementById('promo_code_id');
            const hiddenReferralInput = document.getElementById('referral_code_id');

            const code = promoInput.value.trim().toUpperCase();

            if (!code) {
                feedback.innerHTML = '<span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Masukkan kode promo terlebih dahulu</span>';
                feedback.style.display = 'block';
                return;
            }

            // Disable button sementara
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Memvalidasi...';

            const hargaFull = @json((float) $program->harga_js);

            try {
                const response = await fetch(@json(route('promo-code.validate')), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': @json(csrf_token()),
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        code: code,
                        price: hargaFull,
                        program_id: @json((int) $program->id)
                                                                                                                            })
                });

                const data = await response.json();

                if (data.valid) {
                    currentPromo = data;

                    // Set hidden input berdasarkan tipe kode
                    if (data.type === 'promo') {
                        hiddenPromoInput.value = data.promo.id;
                        hiddenReferralInput.value = '';

                        let message = '<span class="text-success"><i class="bi bi-ticket-perforated-fill me-1"></i><strong>Kode Promo!</strong> ' + data.message + '</span>';
                        feedback.innerHTML = message;
                    } else if (data.type === 'referral') {
                        hiddenReferralInput.value = data.referral.id;
                        hiddenPromoInput.value = '';

                        // Referral code tidak memberikan diskon langsung, tapi cashback untuk pemilik
                        let message = '<span class="text-info"><i class="bi bi-gift-fill me-1"></i><strong>Kode Referral!</strong> ' + data.message + '</span>';
                        message += '<br><small class="text-muted">Kode referral berhasil diterapkan.</small>';
                        feedback.innerHTML = message;
                    }

                    feedback.style.display = 'block';
                    promoInput.classList.remove('is-invalid');
                    promoInput.classList.add('is-valid');
                } else {
                    currentPromo = null;
                    hiddenPromoInput.value = '';
                    hiddenReferralInput.value = '';
                    feedback.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle-fill me-1"></i>' + (data.message || 'Kode tidak valid') + '</span>';
                    feedback.style.display = 'block';
                    promoInput.classList.remove('is-valid');
                    promoInput.classList.add('is-invalid');
                }
            } catch (error) {
                currentPromo = null;
                hiddenPromoInput.value = '';
                hiddenReferralInput.value = '';
                feedback.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle-fill me-1"></i>Terjadi kesalahan. Silakan coba lagi.</span>';
                feedback.style.display = 'block';
                promoInput.classList.remove('is-valid');
                promoInput.classList.add('is-invalid');
            }

            // Update total dengan promo
            updateTotal();

            // Re-enable button
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-circle me-1"></i>Terapkan';
        }

        // Fungsi reset promo code
        function resetPromo() {
            currentPromo = null;
            document.getElementById('referral_code_id').value = '';
            document.getElementById('promo_code_id').value = '';
            document.getElementById('promo_code_input').value = '';
            document.getElementById('promo_code_input').classList.remove('is-valid', 'is-invalid');
            document.getElementById('promo-feedback').style.display = 'none';
            updateTotal();
        }

        // === Address Copy Logic ===
        document.addEventListener('DOMContentLoaded', function () {
            const sameAsKtpCheckbox = document.getElementById('sameAsKtp');
            const ktpInput = document.querySelector('textarea[name="alamat_ktp"]');
            const domisiliInput = document.querySelector('textarea[name="alamat_domisili"]');

            if (sameAsKtpCheckbox && ktpInput && domisiliInput) {
                // When checkbox is toggled
                sameAsKtpCheckbox.addEventListener('change', function () {
                    if (this.checked) {
                        domisiliInput.value = ktpInput.value;
                        // Trigger input event to remove any validation errors if present
                        domisiliInput.dispatchEvent(new Event('input'));
                    }
                });

                // When KTP address changes, update domisili if checked
                ktpInput.addEventListener('input', function () {
                    if (sameAsKtpCheckbox.checked) {
                        domisiliInput.value = this.value;
                    }
                });

                // When domisili changes manually, uncheck the box
                domisiliInput.addEventListener('input', function () {
                    if (sameAsKtpCheckbox.checked && this.value !== ktpInput.value) {
                        sameAsKtpCheckbox.checked = false;
                    }
                });
            }
        });

        // Fungsi utama validasi form saat submit
        function validateForm(event) {
            // Hapus semua error sebelumnya
            clearAllErrors();

            let firstInvalidField = null;
            let isValid = true;

            // Daftar field yang wajib diisi
            const requiredFields = [{
                name: 'program_schedule_id',
                label: 'Jadwal',
                type: 'select'
            },
            {
                name: 'email',
                label: 'Email',
                type: 'input'
            },
            {
                name: 'nama',
                label: 'Nama Lengkap',
                type: 'input'
            },
            {
                name: 'tempat_lahir',
                label: 'Tempat Lahir',
                type: 'input'
            },
            {
                name: 'tgl_lahir',
                label: 'Tanggal Lahir',
                type: 'input'
            },
            {
                name: 'jenis_kelamin',
                label: 'Jenis Kelamin',
                type: 'radio'
            },
            {
                name: 'alamat_ktp',
                label: 'Alamat KTP',
                type: 'textarea'
            },
            {
                name: 'alamat_domisili',
                label: 'Alamat Sekarang',
                type: 'textarea'
            },
            {
                name: 'no_hp',
                label: 'Nomor Telepon',
                type: 'input'
            },
            {
                name: 'pendidikan',
                label: 'Pendidikan Terakhir',
                type: 'select'
            },
            {
                name: 'nama_sekolah',
                label: 'Sekolah / Universitas',
                type: 'input'
            },
            {
                name: 'profesi',
                label: 'Profesi / Jabatan',
                type: 'input'
            },
            {
                name: 'instansi',
                label: 'Perusahaan / Organisasi',
                type: 'input'
            },
            ];

            requiredFields.forEach(function (fieldInfo) {
                if (fieldInfo.type === 'radio') {
                    // Untuk radio button
                    const radios = document.querySelectorAll('input[name="' + fieldInfo.name + '"]');
                    let radioChecked = false;
                    radios.forEach(function (radio) {
                        if (radio.checked) radioChecked = true;
                    });

                    if (!radioChecked) {
                        isValid = false;
                        const radioGroup = radios[0].closest('.d-flex');
                        if (radioGroup) {
                            radioGroup.classList.add('radio-group-invalid');
                            // Tambah pesan error di bawah radio group
                            let errorEl = radioGroup.parentElement.querySelector('.field-error');
                            if (!errorEl) {
                                errorEl = document.createElement('div');
                                errorEl.className = 'field-error';
                                radioGroup.parentElement.appendChild(errorEl);
                            }
                            errorEl.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>Kolom ' + fieldInfo
                                .label + ' harus diisi terlebih dahulu';
                            errorEl.classList.add('show');
                        }
                        if (!firstInvalidField) {
                            firstInvalidField = radios[0];
                        }
                    }
                } else {
                    // Untuk input, select, textarea
                    const field = document.querySelector('[name="' + fieldInfo.name + '"]');
                    if (field) {
                        let isEmpty = false;

                        if (fieldInfo.type === 'select') {
                            isEmpty = field.value === '' || (field.selectedIndex === 0 && field.options[0]
                                .disabled);
                        } else {
                            isEmpty = field.value.trim() === '';
                        }

                        if (isEmpty) {
                            isValid = false;
                            showFieldError(field, 'Kolom ' + fieldInfo.label + ' harus diisi terlebih dahulu');
                            if (!firstInvalidField) {
                                firstInvalidField = field;
                            }
                        }
                    }
                }
            });

            // Cek checkbox persetujuan
            const checkBox = document.getElementById("persetujuan");
            if (!checkBox.checked) {
                isValid = false;
                const wrapper = document.getElementById("persetujuan-wrapper");
                const errorMsg = document.getElementById("consentError");
                wrapper.classList.add('is-invalid');
                errorMsg.classList.add('show');
                if (!firstInvalidField) {
                    firstInvalidField = checkBox;
                }
            }

            // Jika ada field yang invalid, scroll ke field tersebut
            if (!isValid && firstInvalidField) {
                event.preventDefault();
                firstInvalidField.scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
                // Focus ke field setelah scroll selesai
                setTimeout(function () {
                    if (firstInvalidField.type !== 'radio') {
                        firstInvalidField.focus();
                    }
                }, 500);
                return false;
            }

            return true;
        }

        // Jalankan saat halaman dimuat
        document.addEventListener('DOMContentLoaded', function () {
            // Tambahkan event listener ke form
            const form = document.querySelector('form');
            if (form) {
                form.addEventListener('submit', validateForm);
            }

            // Hapus error saat user mulai mengisi field
            const allInputs = document.querySelectorAll(
                'input[type="text"], input[type="email"], input[type="date"], textarea, select');
            allInputs.forEach(function (input) {
                input.addEventListener('input', function () {
                    clearFieldError(this);
                });
                input.addEventListener('change', function () {
                    clearFieldError(this);
                });
            });

            // Hapus error saat radio button dipilih
            const radioInputs = document.querySelectorAll('input[name="jenis_kelamin"]');
            radioInputs.forEach(function (radio) {
                radio.addEventListener('change', function () {
                    const radioGroup = this.closest('.d-flex');
                    if (radioGroup) {
                        radioGroup.classList.remove('radio-group-invalid');
                        const errorEl = radioGroup.parentElement.querySelector('.field-error');
                        if (errorEl) {
                            errorEl.classList.remove('show');
                        }
                    }
                });
            });

            // Update harga saat pilih Full/DP atau Metode Pembayaran
            const hargaFull = @json((float) $program->harga_js);
            const hargaDP = @json((float) ($program->harga_dp ?? 0));
            const hargaRadios = document.querySelectorAll('input[name="harga"]');
            const methodRadios = document.querySelectorAll('input[name="payment_method"]');
            const promoSection = document.getElementById('promo-section');

            function formatRupiah(angka) {
                return 'Rp ' + Math.ceil(angka).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
            }

            // Harga/total Rp0 tampil "Gratis" (sama dengan label di halaman program)
            function formatHarga(angka) {
                return angka <= 0 ? 'Gratis' : formatRupiah(angka);
            }

            function calculateFee(harga) {
                const selectedMethod = document.querySelector('input[name="payment_method"]:checked');
                if (!selectedMethod) return 0;

                // Harga Rp0 tidak dikenai biaya layanan (sama dengan PricingService::adminFee di server)
                if (harga <= 0) return 0;

                // Rumus ada di partial admin-fee-script (sama dengan AdminFeeCalculator di server)
                return adminFeeFor(
                    harga,
                    selectedMethod.dataset.type,
                    parseFloat(selectedMethod.dataset.fee),
                    parseFloat(selectedMethod.dataset.rate)
                );
            }

            // Toggle promo section visibility based on payment type
            function togglePromoSection() {
                const selectedHarga = document.querySelector('input[name="harga"]:checked');
                const isFullPayment = !selectedHarga || selectedHarga.value === 'FULL';

                if (promoSection) {
                    if (isFullPayment) {
                        promoSection.style.display = 'block';
                    } else {
                        promoSection.style.display = 'none';
                        // Reset promo jika pindah ke DP
                        resetPromo();
                    }
                }
            }

            const hargaBelumAda = @json($priceUnset);

            window.updateTotal = function () {
                // Harga belum ditetapkan: ringkasan biaya dibiarkan apa adanya (jangan tampil Rp 0).
                if (hargaBelumAda) return;
                const selectedHarga = document.querySelector('input[name="harga"]:checked');
                const isDP = selectedHarga && selectedHarga.value === 'DP' && hargaDP > 100;
                let harga = isDP ? hargaDP : hargaFull;

                // Apply discount jika ada promo dan bukan DP
                let discountAmount = 0;

                if (!isDP && currentPromo && currentPromo.valid) {
                    // Hanya kode promo yang memberikan diskon langsung
                    if (currentPromo.type === 'promo') {
                        discountAmount = currentPromo.discount_amount;
                    }
                    // Kode referral tidak memberikan diskon ke user (cashback untuk pemilik kode)
                }

                const hargaSetelahDiskon = Math.max(0, harga - discountAmount);
                const adminFee = calculateFee(hargaSetelahDiskon);
                const total = hargaSetelahDiskon + adminFee;

                const hargaEl = document.getElementById('harga-program');
                const feeEl = document.getElementById('biaya-layanan');
                const feeLabelEl = document.getElementById('label-biaya-layanan');
                const checkedMethod = document.querySelector('input[name="payment_method"]:checked');
                if (feeLabelEl && checkedMethod) feeLabelEl.textContent = checkedMethod.dataset.label + ':';
                const totalEl = document.getElementById('total-bayar');
                const rowDiskon = document.getElementById('row-diskon');
                const nilaiDiskon = document.getElementById('nilai-diskon');

                if (hargaEl) hargaEl.textContent = formatHarga(harga);
                if (feeEl) feeEl.textContent = formatRupiah(adminFee);
                if (totalEl) totalEl.textContent = formatHarga(total);

                // Show/hide diskon row
                if (rowDiskon) {
                    if (discountAmount > 0) {
                        rowDiskon.style.display = 'flex';
                        rowDiskon.style.setProperty('display', 'flex', 'important');
                        if (nilaiDiskon) nilaiDiskon.textContent = '- ' + formatRupiah(discountAmount);
                    } else {
                        rowDiskon.style.display = 'none';
                        rowDiskon.style.setProperty('display', 'none', 'important');
                    }
                }
            }

            hargaRadios.forEach(function (radio) {
                radio.addEventListener('change', function () {
                    togglePromoSection();
                    updateTotal();
                });
            });

            methodRadios.forEach(function (radio) {
                radio.addEventListener('change', updateTotal);
            });

            // Allow Enter key to apply promo code
            const promoInput = document.getElementById('promo_code_input');
            if (promoInput) {
                promoInput.addEventListener('keypress', function (e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        applyPromoCode();
                    }
                });
            }

            // Initial setup
            togglePromoSection();
            updateTotal();
        });
    </script>
@endsection