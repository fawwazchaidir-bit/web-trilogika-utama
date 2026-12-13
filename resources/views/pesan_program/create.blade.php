@extends('layouts.admin.main')

@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection

@section('style')
    <link rel="stylesheet" href="{{ asset('mazer') }}/assets/extensions/sweetalert2/sweetalert2.min.css">
    <style>
        /* Ringkasan total: baris label dan nilai yang tetap terbaca di layar sempit (nilai turun ke baris bawah bila perlu) */
        .ringkasan-manual .baris { display: flex; flex-wrap: wrap; justify-content: space-between; gap: .25rem 1rem; padding: .25rem 0; }
        .ringkasan-manual .baris[hidden] { display: none; }
        .ringkasan-manual .baris .nilai { font-weight: 600; text-align: right; margin-left: auto; }
        .ringkasan-manual .total { border-top: 1px solid var(--bs-border-color, #dee2e6); margin-top: .25rem; padding-top: .5rem; font-size: 1.1rem; }
        /* Dialog konfirmasi Simpan: daftar ringkasan rata kiri, nilai panjang (nama, program) boleh turun baris */
        .konfirmasi-manual { text-align: left; margin: 0; }
        .konfirmasi-manual dt { font-weight: 600; margin-top: .5rem; }
        .konfirmasi-manual dd { margin: 0; overflow-wrap: anywhere; }
    </style>
@endsection

@section('content')
@php
    use App\Http\Requests\StoreManualRegistrationRequest as Aturan;
    use App\Models\PembayaranPesanan;

    $hariIni = now()->toDateString();
    $jenisBayarLama = old('jenis_bayar', 'FULL');
    $statusBayarLama = old('status_bayar', 'sudah');
    $adaDuplikat = $errors->has('konfirmasi_duplikat');
    $daftarKembali = $webinar ? route('admin.pesan-webinar.index') : route('admin.pesan-program.index');
@endphp
<div class="card">
    <div class="card-header">
        <h3>Tambah Pendaftar Manual{{ $webinar ? ' (Webinar)' : '' }}</h3>
        <p class="text-muted mb-0">
            Untuk peserta yang mendaftar dan membayar langsung di kantor atau lokasi (tunai, transfer langsung, EDC).
            Pendaftaran ini tidak melewati Midtrans dan tanpa biaya admin.
        </p>
    </div>
    <div class="card-body">
        @if ($errors->any())
            <div class="alert alert-danger" role="alert" data-galat-form>
                <strong>Pendaftar belum disimpan.</strong> Periksa isian berikut:
                <ul class="mb-0">
                    @foreach ($errors->all() as $galat)
                        <li>{{ $galat }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form id="form-manual" action="{{ route('admin.pesan-program.store') }}" method="POST" enctype="multipart/form-data" data-cegah-ganda novalidate>
            @csrf

            {{-- Bagian A: data peserta (urutan sama dengan form publik) --}}
            <h5 class="border-bottom pb-2 mb-3">A. Data peserta</h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="nama" class="form-label">Nama Lengkap <span class="text-danger">*</span></label>
                    <input type="text" name="nama" id="nama" maxlength="255" class="form-control @error('nama') is-invalid @enderror" value="{{ old('nama') }}" required>
                    @error('nama')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="tempat_lahir" class="form-label">Tempat Lahir <span class="text-danger">*</span></label>
                    <input type="text" name="tempat_lahir" id="tempat_lahir" maxlength="255" class="form-control @error('tempat_lahir') is-invalid @enderror" value="{{ old('tempat_lahir') }}" required>
                    @error('tempat_lahir')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="tgl_lahir" class="form-label">Tanggal Lahir <span class="text-danger">*</span></label>
                    <input type="date" name="tgl_lahir" id="tgl_lahir" min="1940-01-02" max="{{ now()->subDay()->toDateString() }}" class="form-control @error('tgl_lahir') is-invalid @enderror" value="{{ old('tgl_lahir') }}" required>
                    @error('tgl_lahir')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="jenis_kelamin" class="form-label">Jenis Kelamin <span class="text-danger">*</span></label>
                    <select name="jenis_kelamin" id="jenis_kelamin" class="form-select @error('jenis_kelamin') is-invalid @enderror" required>
                        <option value="">Pilih...</option>
                        @foreach (Aturan::JENIS_KELAMIN as $nilai => $label)
                            <option value="{{ $nilai }}" @selected(old('jenis_kelamin') === $nilai)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('jenis_kelamin')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="email" class="form-label">Email <span class="text-danger">*</span></label>
                    <input type="email" name="email" id="email" maxlength="255" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" aria-describedby="bantuan-email" required>
                    @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="bantuan-email">Format email diperiksa, tetapi domainnya tidak dicek (input di lokasi bisa offline). Pastikan penulisannya benar.</div>
                </div>
                <div class="col-md-6">
                    <label for="no_hp" class="form-label">Nomor Telepon <span class="text-danger">*</span></label>
                    <input type="tel" name="no_hp" id="no_hp" maxlength="255" inputmode="numeric" class="form-control @error('no_hp') is-invalid @enderror" value="{{ old('no_hp') }}" required>
                    @error('no_hp')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label for="alamat_ktp" class="form-label">Alamat KTP <span class="text-danger">*</span></label>
                    <textarea name="alamat_ktp" id="alamat_ktp" rows="2" maxlength="255" class="form-control @error('alamat_ktp') is-invalid @enderror" required>{{ old('alamat_ktp') }}</textarea>
                    @error('alamat_ktp')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label for="alamat_domisili" class="form-label">Alamat Saat Ini / Domisili <span class="text-danger">*</span></label>
                    <textarea name="alamat_domisili" id="alamat_domisili" rows="2" maxlength="255" class="form-control @error('alamat_domisili') is-invalid @enderror" required>{{ old('alamat_domisili') }}</textarea>
                    @error('alamat_domisili')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="pendidikan" class="form-label">Pendidikan Terakhir <span class="text-danger">*</span></label>
                    <select name="pendidikan" id="pendidikan" class="form-select @error('pendidikan') is-invalid @enderror" required>
                        <option value="">Pilih...</option>
                        @foreach (Aturan::PENDIDIKAN as $pendidikan)
                            <option value="{{ $pendidikan }}" @selected(old('pendidikan') === $pendidikan)>{{ $pendidikan }}</option>
                        @endforeach
                    </select>
                    @error('pendidikan')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="nama_sekolah" class="form-label">Sekolah / Universitas <span class="text-danger">*</span></label>
                    <input type="text" name="nama_sekolah" id="nama_sekolah" maxlength="255" class="form-control @error('nama_sekolah') is-invalid @enderror" value="{{ old('nama_sekolah') }}" required>
                    @error('nama_sekolah')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="profesi" class="form-label">Profesi / Jabatan <span class="text-danger">*</span></label>
                    <input type="text" name="profesi" id="profesi" maxlength="255" class="form-control @error('profesi') is-invalid @enderror" value="{{ old('profesi') }}" required>
                    @error('profesi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="instansi" class="form-label">Perusahaan / Organisasi <span class="text-danger">*</span></label>
                    <input type="text" name="instansi" id="instansi" maxlength="255" class="form-control @error('instansi') is-invalid @enderror" value="{{ old('instansi') }}" required>
                    @error('instansi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>

            {{-- Bagian B: program, lalu jadwal program itu (dimuat dari route admin.program.schedules.json) --}}
            <h5 class="border-bottom pb-2 mb-3">B. Program</h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="id_program" class="form-label">Program <span class="text-danger">*</span></label>
                    <select name="id_program" id="id_program" class="form-select @error('id_program') is-invalid @enderror" required>
                        <option value="">Pilih program</option>
                        @foreach ($programs as $program)
                            <option value="{{ $program['id'] }}" @selected((string) old('id_program') === (string) $program['id'])>{{ $program['title'] }}</option>
                        @endforeach
                    </select>
                    @error('id_program')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @if ($programs->isEmpty())
                        <div class="form-text text-danger">Tidak ada program aktif{{ $webinar ? ' berkategori webinar' : '' }}.</div>
                    @endif
                </div>
                <div class="col-md-6">
                    <label for="program_schedule_id" class="form-label">Jadwal <span class="text-danger">*</span></label>
                    <select name="program_schedule_id" id="program_schedule_id" class="form-select @error('program_schedule_id') is-invalid @enderror" aria-describedby="bantuan-jadwal" required disabled>
                        <option value="">Pilih program dulu</option>
                    </select>
                    @error('program_schedule_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="bantuan-jadwal">
                        @if ($superAdmin)
                            Super-admin boleh memilih jadwal yang sudah ditutup atau lewat (input susulan); jadwal itu diberi label "Tertutup".
                        @else
                            Hanya jadwal yang masih terbuka. Untuk jadwal yang sudah ditutup, hubungi super-admin.
                        @endif
                    </div>
                    <div class="small text-warning-emphasis fw-semibold mt-1" id="peringatan-jadwal-tertutup" role="status" hidden>
                        Jadwal yang dipilih sudah ditutup atau lewat: dicatat sebagai input susulan.
                    </div>
                    <div class="small text-danger mt-1" id="galat-jadwal" role="alert" hidden>
                        <span id="teks-galat-jadwal"></span>
                        <button type="button" class="btn btn-link btn-sm p-0 align-baseline" id="ulang-jadwal">Coba lagi</button>
                    </div>
                </div>
            </div>

            {{-- Bagian C: pembayaran --}}
            <h5 class="border-bottom pb-2 mb-3">C. Pembayaran</h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <span class="form-label d-block" id="label-jenis-bayar">Jenis pembayaran <span class="text-danger">*</span></span>
                    <div role="radiogroup" aria-labelledby="label-jenis-bayar">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="jenis_bayar" id="jenis_bayar_full" value="FULL" @checked($jenisBayarLama === 'FULL')>
                            <label class="form-check-label" for="jenis_bayar_full">Full <span class="text-muted" id="nominal-full">(harga program)</span></label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="jenis_bayar" id="jenis_bayar_dp" value="DP" @checked($jenisBayarLama === 'DP')>
                            <label class="form-check-label" for="jenis_bayar_dp">DP (uang muka) <span class="text-muted" id="nominal-dp"></span></label>
                        </div>
                    </div>
                    <div class="form-text" id="info-nominal">Nominal dihitung server dari harga program; biaya admin selalu Rp 0.</div>
                    @error('jenis_bayar')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <span class="form-label d-block" id="label-status-bayar">Status pembayaran <span class="text-danger">*</span></span>
                    <div role="radiogroup" aria-labelledby="label-status-bayar">
                        @foreach (['sudah' => 'Sudah bayar', 'belum' => 'Belum bayar'] as $nilai => $label)
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="status_bayar" id="status_bayar_{{ $nilai }}" value="{{ $nilai }}" @checked($statusBayarLama === $nilai)>
                                <label class="form-check-label" for="status_bayar_{{ $nilai }}">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                    <div class="form-text">"Belum bayar" membuat tagihan manual tanpa catatan pembayaran; uangnya dicatat kemudian dari halaman detail.</div>
                    @error('status_bayar')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>

                {{-- Isian pembayaran: hanya bila sudah bayar (tanggal bawaan hari ini). Saat disembunyikan, isiannya dimatikan dan tidak terkirim. --}}
                <div class="col-12" id="blok-sudah-bayar">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="metode_bayar_manual" class="form-label">Metode <span class="text-danger">*</span></label>
                            <select name="metode_bayar_manual" id="metode_bayar_manual" class="form-select @error('metode_bayar_manual') is-invalid @enderror">
                                <option value="">Pilih metode</option>
                                @foreach (PembayaranPesanan::LABEL_METODE_MANUAL as $nilai => $label)
                                    <option value="{{ $nilai }}" @selected(old('metode_bayar_manual') === $nilai)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('metode_bayar_manual')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="tanggal_bayar" class="form-label">Tanggal bayar <span class="text-danger">*</span></label>
                            <input type="date" name="tanggal_bayar" id="tanggal_bayar" min="{{ now()->subYear()->addDay()->toDateString() }}" max="{{ $hariIni }}"
                                class="form-control @error('tanggal_bayar') is-invalid @enderror" value="{{ old('tanggal_bayar', $hariIni) }}" data-hari-ini="{{ $hariIni }}">
                            @error('tanggal_bayar')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="no_kwitansi" class="form-label">No. kwitansi</label>
                            <input type="text" name="no_kwitansi" id="no_kwitansi" maxlength="100" class="form-control @error('no_kwitansi') is-invalid @enderror" value="{{ old('no_kwitansi') }}">
                            @error('no_kwitansi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="bukti_bayar" class="form-label">Bukti pembayaran</label>
                            <input type="file" name="bukti_bayar" id="bukti_bayar" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" aria-describedby="bantuan-bukti"
                                class="form-control @error('bukti_bayar') is-invalid @enderror">
                            @error('bukti_bayar')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="invalid-feedback" id="galat-bukti"></div>
                            <div class="form-text" id="bantuan-bukti">Opsional. JPG, PNG, atau PDF, maksimal {{ \App\Services\Payment\PembayaranService::MAKS_BUKTI_KB / 1024 }} MB. Disimpan privat. Bila form kembali karena galat, pilih berkasnya lagi.</div>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <label for="catatan_admin" class="form-label">Catatan</label>
                    <textarea name="catatan_admin" id="catatan_admin" rows="2" maxlength="2000" class="form-control @error('catatan_admin') is-invalid @enderror"
                        placeholder="mis. bayar di lokasi Bandung, diterima Sdr. X">{{ old('catatan_admin') }}</textarea>
                    @error('catatan_admin')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>

                <div class="col-12 col-lg-6">
                    <label for="promo_code" class="form-label">Kode promo / referral</label>
                    <input type="hidden" name="promo_code_id" id="promo_code_id" value="{{ old('promo_code_id') }}">
                    <input type="hidden" name="referral_code_id" id="referral_code_id" value="{{ old('referral_code_id') }}">
                    <div class="input-group has-validation">
                        <input type="text" name="promo_code" id="promo_code" maxlength="100" class="form-control @error('promo_code') is-invalid @enderror" value="{{ old('promo_code') }}" autocomplete="off" aria-describedby="umpan-kode">
                        <button type="button" class="btn btn-outline-primary" id="terapkan-kode">Terapkan</button>
                        <button type="button" class="btn btn-outline-secondary" id="hapus-kode" hidden>Hapus</button>
                        @error('promo_code')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="form-text" id="umpan-kode" aria-live="polite">Hanya untuk pembayaran Full. Kode divalidasi ulang oleh server saat disimpan.</div>
                </div>

                {{-- Ringkasan total: perkiraan di browser; angka resmi dihitung ulang server saat disimpan. Biaya admin selalu Rp 0. --}}
                <div class="col-12 col-lg-6">
                    <div class="border rounded p-3 ringkasan-manual" id="ringkasan-total" aria-live="polite" aria-label="Ringkasan total pembayaran">
                        <div class="fw-semibold mb-1">Ringkasan total</div>
                        <div class="baris"><span id="ringkas-label-harga">Harga program</span><span class="nilai" id="ringkas-harga">-</span></div>
                        <div class="baris text-success" id="baris-diskon" hidden><span>Diskon promo <span id="ringkas-kode"></span></span><span class="nilai" id="ringkas-diskon"></span></div>
                        <div class="baris" id="baris-khusus" hidden><span>Harga khusus</span><span class="nilai" id="ringkas-khusus"></span></div>
                        <div class="baris"><span>Biaya admin</span><span class="nilai">Rp 0</span></div>
                        <div class="baris total"><span>Total</span><span class="nilai" id="ringkas-total">-</span></div>
                        <div class="small text-muted mt-1" id="ringkas-catatan">Pilih program untuk melihat harga.</div>
                    </div>
                </div>

                @if ($adaDuplikat || old('konfirmasi_duplikat'))
                    <div class="col-12">
                        <div class="alert alert-warning mb-0" role="alert" data-peringatan-duplikat>
                            <i class="bi bi-exclamation-triangle me-1"></i> {{ $errors->first('konfirmasi_duplikat') ?: 'Peserta dengan email ini sudah terdaftar di jadwal yang sama.' }}
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" name="konfirmasi_duplikat" id="konfirmasi_duplikat" value="1" @checked(old('konfirmasi_duplikat'))>
                                <label class="form-check-label" for="konfirmasi_duplikat">Ya, tambahkan sebagai pendaftaran baru</label>
                            </div>
                        </div>
                    </div>
                @endif
            </div>

            {{-- Bagian D: hanya super-admin. Admin biasa tidak melihatnya, dan server menolak 403 bila admin mengirim harga_khusus. --}}
            @if ($superAdmin)
                <h5 class="border-bottom pb-2 mb-3">D. Harga khusus (super-admin)</h5>
                <div class="row g-3 mb-4" data-bagian-harga-khusus>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="pakai_harga_khusus" aria-describedby="bantuan-khusus" @checked(old('harga_khusus') !== null && old('harga_khusus') !== '')>
                            <label class="form-check-label" for="pakai_harga_khusus">Pakai harga khusus</label>
                        </div>
                        <div class="form-text" id="bantuan-khusus">Menggantikan harga program (setelah promo). Wajib disertai alasan dan dicatat di Log Aktivitas. Pada DP, menggantikan nominal DP.</div>
                    </div>
                    <div class="col-md-6" id="blok-harga-khusus" hidden>
                        <label for="harga_khusus" class="form-label">Harga khusus (Rp) <span class="text-danger">*</span></label>
                        <input type="text" inputmode="numeric" name="harga_khusus" id="harga_khusus" autocomplete="off" class="form-control @error('harga_khusus') is-invalid @enderror" value="{{ old('harga_khusus') }}" disabled>
                        @error('harga_khusus')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6" id="blok-alasan-harga-khusus" hidden>
                        <label for="alasan_harga_khusus" class="form-label">Alasan <span class="text-danger">*</span></label>
                        <input type="text" name="alasan_harga_khusus" id="alasan_harga_khusus" maxlength="255" class="form-control @error('alasan_harga_khusus') is-invalid @enderror" value="{{ old('alasan_harga_khusus') }}" disabled>
                        @error('alasan_harga_khusus')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endif

            <button type="submit" class="btn btn-primary" id="tombol-simpan">Simpan</button>
            <a href="{{ $daftarKembali }}" class="btn btn-light">Batal</a>
        </form>
    </div>
</div>
@endsection

@section('script')
<script src="{{ asset('mazer') }}/assets/extensions/sweetalert2/sweetalert2.min.js"></script>
<script>
    (function () {
        var form = document.getElementById('form-manual');
        var program = document.getElementById('id_program');
        var jadwal = document.getElementById('program_schedule_id');
        var galatJadwal = document.getElementById('galat-jadwal');
        var blokBayar = document.getElementById('blok-sudah-bayar');
        var jenisFull = document.getElementById('jenis_bayar_full');
        var jenisDp = document.getElementById('jenis_bayar_dp');
        var statusSudah = document.getElementById('status_bayar_sudah');
        var metode = document.getElementById('metode_bayar_manual');
        var tanggal = document.getElementById('tanggal_bayar');
        var bukti = document.getElementById('bukti_bayar');
        var galatBukti = document.getElementById('galat-bukti');
        var tombolKode = document.getElementById('terapkan-kode');
        var tombolHapusKode = document.getElementById('hapus-kode');
        var kode = document.getElementById('promo_code');
        var umpanKode = document.getElementById('umpan-kode');
        var idPromo = document.getElementById('promo_code_id');
        var idReferral = document.getElementById('referral_code_id');
        var pakaiKhusus = document.getElementById('pakai_harga_khusus'); // hanya ada bagi super-admin
        var hargaKhusus = document.getElementById('harga_khusus');
        var alasanKhusus = document.getElementById('alasan_harga_khusus');

        var superAdmin = @json($superAdmin);
        var urlJadwal = @json(route('admin.program.schedules.json', ['program' => '__PROGRAM__']));
        var urlKode = @json(route('promo-code.validate'));
        var tokenCsrf = @json(csrf_token());
        var jadwalLama = @json((string) old('program_schedule_id', ''));
        var MAKS_BUKTI = {{ \App\Services\Payment\PembayaranService::MAKS_BUKTI_KB }} * 1024;

        var daftarProgram = {};
        @json($programs).forEach(function (p) { daftarProgram[String(p.id)] = p; });

        // Kode yang sudah diterapkan: { tipe: 'promo'|'referral', kode, diskon, cashback, programId } atau null
        var kodeTerapan = null;
        var urutanMuat = 0;

        function rp(n) { return 'Rp ' + Number(n).toLocaleString('id-ID'); }
        function programTerpilih() { return daftarProgram[program.value] || null; }
        function isDp() { return jenisDp.checked; }
        function sudahBayar() { return statusSudah.checked; }
        function teksOpsi(select) { var o = select.options[select.selectedIndex]; return o && o.value !== '' ? o.text : ''; }

        // ---------- Jadwal: dimuat dari route admin.program.schedules.json setelah program dipilih ----------
        function setJadwalKosong(teks, nonaktif) {
            jadwal.innerHTML = '';
            var o = document.createElement('option');
            o.value = '';
            o.textContent = teks;
            jadwal.appendChild(o);
            jadwal.disabled = nonaktif !== false;
            perbaruiPeringatanJadwal();
        }

        // Label opsi terpotong di kotak pilihan yang sudah terpilih (kolom sempit); peringatan jadwal tertutup ditulis utuh di bawahnya.
        function perbaruiPeringatanJadwal() {
            var o = jadwal.options[jadwal.selectedIndex];
            document.getElementById('peringatan-jadwal-tertutup').hidden = !(o && o.dataset.tertutup === '1');
        }

        function tampilGalatJadwal(pesan, bisaUlang) {
            document.getElementById('teks-galat-jadwal').textContent = pesan + ' ';
            document.getElementById('ulang-jadwal').hidden = !bisaUlang;
            galatJadwal.hidden = false;
        }

        function muatJadwal() {
            var dipilih = program.value;
            var nomor = ++urutanMuat;
            galatJadwal.hidden = true;

            if (dipilih === '') { setJadwalKosong('Pilih program dulu'); return Promise.resolve(); }

            setJadwalKosong('Memuat jadwal...');
            return fetch(urlJadwal.replace('__PROGRAM__', encodeURIComponent(dipilih)) + '?untuk=pendaftaran', {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin'
            }).then(function (res) {
                if (!res.ok) { throw new Error('http ' + res.status); }
                return res.json();
            }).then(function (hasil) {
                if (nomor !== urutanMuat) { return; } // program sudah diganti selagi menunggu
                var daftar = (hasil && hasil.data) || [];
                // Admin biasa tidak menerima jadwal tertutup dari server; penyaringan ini hanya lapisan kedua.
                daftar = daftar.filter(function (j) { return superAdmin || !j.tertutup; });

                if (daftar.length === 0) {
                    setJadwalKosong('Tidak ada jadwal untuk program ini');
                    tampilGalatJadwal(superAdmin ? 'Program ini belum punya jadwal.' : 'Tidak ada jadwal terbuka untuk program ini. Hubungi super-admin untuk input susulan.', false);
                    return;
                }

                setJadwalKosong('Pilih jadwal', false);
                daftar.forEach(function (j) {
                    var o = document.createElement('option');
                    o.value = String(j.id);
                    o.textContent = (j.label_waktu || j.label) + (j.tertutup ? ' (Tertutup, input susulan)' : '');
                    if (j.tertutup) { o.dataset.tertutup = '1'; }
                    jadwal.appendChild(o);
                });
                if (jadwalLama !== '') { jadwal.value = jadwalLama; }
                perbaruiPeringatanJadwal();
                jadwalLama = ''; // isian lama hanya dipulihkan sekali
            }).catch(function () {
                if (nomor !== urutanMuat) { return; }
                setJadwalKosong('Jadwal gagal dimuat');
                tampilGalatJadwal('Jadwal gagal dimuat. Periksa koneksi, lalu', true);
            });
        }

        // ---------- Kode promo / referral: endpoint cek kode yang sama dengan form publik (server memvalidasi ulang) ----------
        function setUmpanKode(teks, galat) {
            umpanKode.textContent = teks;
            umpanKode.classList.toggle('text-danger', galat === true);
            umpanKode.classList.toggle('text-success', galat === false);
        }

        function resetKode(pesan) {
            kodeTerapan = null;
            idPromo.value = idReferral.value = '';
            kode.classList.remove('is-valid', 'is-invalid');
            tombolHapusKode.hidden = true;
            if (pesan) { setUmpanKode(pesan, null); }
        }

        function terapkanKode() {
            var data = programTerpilih();
            resetKode();

            if (isDp()) { setUmpanKode('Kode promo/referral hanya berlaku untuk pembayaran Full.', true); perbarui(); return Promise.resolve(); }
            if (!data) { setUmpanKode('Pilih program lebih dulu.', true); return Promise.resolve(); }
            if (kode.value.trim() === '') { setUmpanKode('Isi kode terlebih dahulu.', true); return Promise.resolve(); }

            tombolKode.disabled = true;
            setUmpanKode('Memeriksa kode...', null);
            return fetch(urlKode, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': tokenCsrf },
                credentials: 'same-origin',
                body: JSON.stringify({ code: kode.value.trim(), price: data.harga, program_id: data.id })
            }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (hasil) { return { status: res.status, hasil: hasil }; });
            }).then(function (r) {
                var hasil = r.hasil || {};
                if (r.status === 429) {
                    kode.classList.add('is-invalid');
                    setUmpanKode('Terlalu banyak percobaan kode. Tunggu sebentar, lalu coba lagi.', true);
                } else if (r.status === 419 || r.status === 401) {
                    setUmpanKode('Sesi habis. Muat ulang halaman (isian form bisa hilang, salin dulu bila perlu), lalu coba lagi.', true);
                } else if (r.status >= 500) {
                    setUmpanKode('Server sedang bermasalah saat memeriksa kode. Coba lagi sebentar lagi.', true);
                } else if (hasil.valid === true) {
                    var promo = hasil.type === 'promo';
                    if (promo) { idPromo.value = hasil.promo.id; } else { idReferral.value = hasil.referral.id; }
                    kodeTerapan = {
                        tipe: promo ? 'promo' : 'referral',
                        kode: kode.value.trim().toUpperCase(),
                        diskon: promo ? Number(hasil.discount_amount) || 0 : 0,
                        cashback: promo ? 0 : Number(hasil.cashback_amount) || 0,
                        programId: data.id
                    };
                    kode.classList.add('is-valid');
                    tombolHapusKode.hidden = false;
                    setUmpanKode(promo ? 'Kode promo berlaku. ' + (hasil.message || '') : 'Kode referral berlaku' + (kodeTerapan.cashback ? ' (cashback ' + rp(kodeTerapan.cashback) + ' untuk pemilik kode, harga tidak berubah).' : '.'), false);
                } else {
                    kode.classList.add('is-invalid');
                    setUmpanKode(hasil.message || 'Kode tidak valid.', true);
                }
            }).catch(function () {
                kode.classList.add('is-invalid');
                setUmpanKode('Kode belum bisa diperiksa (koneksi terputus atau server tidak menjawab). Coba lagi.', true);
            }).then(function () { tombolKode.disabled = isDp(); perbarui(); });
        }

        // ---------- Ringkasan total (perkiraan; server menghitung ulang) ----------
        function angkaKhusus() {
            if (!pakaiKhusus || !pakaiKhusus.checked || !hargaKhusus) { return null; }
            var digit = hargaKhusus.value.replace(/[^0-9]/g, '');
            return digit === '' ? null : parseInt(digit, 10);
        }

        function hitung() {
            var data = programTerpilih();
            var dp = isDp();
            var dasar = data ? (dp ? data.harga_dp : data.harga) : null;
            var diskon = 0;
            if (dasar !== null && kodeTerapan && kodeTerapan.tipe === 'promo' && !dp && kodeTerapan.programId === data.id) {
                diskon = Math.min(kodeTerapan.diskon, dasar);
            }
            var khusus = angkaKhusus();
            var total = dasar === null ? null : (khusus !== null ? khusus : dasar - diskon);
            return { data: data, dp: dp, dasar: dasar, diskon: diskon, khusus: khusus, total: total };
        }

        function tglIndonesia(iso) {
            var b = iso.split('-');
            if (b.length !== 3) { return iso; }
            return new Date(Number(b[0]), Number(b[1]) - 1, Number(b[2])).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
        }

        function statusRingkas(h) {
            // Total Rp0 diperiksa SEBELUM status: server mencatatnya sebagai gratis dan lunas (paid_at hari ini, tanpa baris
            // pembayaran) apa pun pilihan status; tanggal dan metode bayar yang diisi tidak dipakai.
            if (h.total === 0) {
                if (h.dp) { return 'Tidak bisa disimpan: harga khusus DP harus lebih dari Rp 0'; } // server menolak (min Rp1)
                return sudahBayar()
                    ? 'Gratis (Rp 0): dicatat lunas hari ini tanpa pembayaran manual (metode dan tanggal bayar tidak dipakai)'
                    : 'Gratis (Rp 0): dicatat lunas tanpa pembayaran manual';
            }
            if (!sudahBayar()) { return 'Belum bayar (tagihan ' + (h.dp ? 'DP' : 'Full') + ')'; }
            var rincian = [teksOpsi(metode), tanggal.value ? tglIndonesia(tanggal.value) : ''].filter(Boolean).join(', ');
            return (h.dp ? 'Lunas DP' : 'Lunas Penuh') + (rincian ? ' (' + rincian + ')' : '');
        }

        // DP: server menolak harga khusus di luar Rp 1 sampai harga program. Diblokir juga di browser (kotak isian ditandai
        // tidak valid) supaya DP dengan harga khusus Rp 0 tidak tampil sebagai "Gratis" lalu ditolak setelah konfirmasi.
        function periksaKhususDp(h) {
            if (!hargaKhusus) { return; }
            var salah = h.dp && h.khusus !== null && h.data && (h.khusus < 1 || h.khusus > h.data.harga);
            hargaKhusus.setCustomValidity(salah ? 'Harga khusus untuk DP harus lebih dari Rp 0 dan tidak boleh melebihi harga program (' + rp(h.data.harga) + ').' : '');
        }

        function perbaruiRingkasan() {
            var h = hitung();
            periksaKhususDp(h);
            var set = function (id, teks) { document.getElementById(id).textContent = teks; };

            set('ringkas-label-harga', h.dp ? 'Nominal DP' : 'Harga program');
            set('ringkas-harga', h.dasar === null ? '-' : rp(h.dasar));

            document.getElementById('baris-diskon').hidden = h.diskon <= 0;
            set('ringkas-kode', kodeTerapan ? '(' + kodeTerapan.kode + ')' : '');
            set('ringkas-diskon', '- ' + rp(h.diskon));

            document.getElementById('baris-khusus').hidden = h.khusus === null;
            set('ringkas-khusus', h.khusus === null ? '' : rp(h.khusus));

            set('ringkas-total', h.total === null ? '-' : rp(h.total));

            var catatan = 'Pilih program untuk melihat harga.';
            if (h.data) {
                if (h.total === 0 && h.dp) { catatan = 'Harga khusus untuk DP harus lebih dari Rp 0. Ubah harga khusus atau pilih pembayaran Full.'; }
                else if (h.total === 0) { catatan = 'Total Rp 0: dicatat sebagai pendaftaran gratis, tanpa pembayaran manual.'; }
                else if (kodeTerapan && kodeTerapan.tipe === 'referral' && !h.dp) { catatan = 'Kode referral tidak memotong harga. Angka ini perkiraan; server menghitung ulang saat disimpan.'; }
                else { catatan = 'Angka ini perkiraan; server menghitung ulang saat disimpan.'; }
            }
            set('ringkas-catatan', catatan);
        }

        // ---------- Status isian yang bergantung pilihan ----------
        function perbaruiJenis() {
            var data = programTerpilih();
            document.getElementById('nominal-full').textContent = data ? '(' + rp(data.harga) + ')' : '(harga program)';
            document.getElementById('nominal-dp').textContent = data ? (data.dp_tersedia ? '(' + rp(data.harga_dp) + ')' : '(tidak tersedia untuk program ini)') : '';
            jenisDp.disabled = data ? !data.dp_tersedia : false;
            if (jenisDp.disabled && jenisDp.checked) { jenisFull.checked = true; }

            document.getElementById('info-nominal').textContent = data
                ? 'Nominal diambil dari harga program; biaya admin Rp 0. Server menghitung ulang saat disimpan.'
                : 'Nominal dihitung server dari harga program; biaya admin selalu Rp 0.';
        }

        function perbaruiBagianBayar() {
            var sudah = sudahBayar();
            blokBayar.hidden = !sudah;
            Array.prototype.forEach.call(blokBayar.querySelectorAll('input, select'), function (el) { el.disabled = !sudah; });
            metode.required = sudah;
            tanggal.required = sudah;
            if (sudah && tanggal.value === '') { tanggal.value = tanggal.dataset.hariIni; } // bawaan hari ini
        }

        function perbaruiKode() {
            var dp = isDp();
            kode.disabled = dp;
            tombolKode.disabled = dp;
            if (dp) {
                if (kodeTerapan || kode.value.trim() !== '') { kode.value = ''; resetKode(); }
                setUmpanKode('Kode promo/referral hanya berlaku untuk pembayaran Full.', null);
            } else if (umpanKode.textContent.indexOf('hanya berlaku') !== -1 && !kodeTerapan) {
                setUmpanKode('Hanya untuk pembayaran Full. Kode divalidasi ulang oleh server saat disimpan.', null);
            }
        }

        function perbaruiKhusus() {
            if (!pakaiKhusus) { return; }
            var aktif = pakaiKhusus.checked;
            document.getElementById('blok-harga-khusus').hidden = document.getElementById('blok-alasan-harga-khusus').hidden = !aktif;
            hargaKhusus.disabled = alasanKhusus.disabled = !aktif;
            hargaKhusus.required = alasanKhusus.required = aktif;
        }

        function perbarui() {
            perbaruiJenis();
            perbaruiBagianBayar();
            perbaruiKode();
            perbaruiKhusus();
            perbaruiRingkasan();
        }

        // ---------- Peristiwa ----------
        program.addEventListener('change', function () {
            // Kode berlaku per program: ganti program membatalkan kode yang sudah diterapkan
            if (kodeTerapan) { resetKode('Program berubah. Terapkan ulang kode bila perlu.'); }
            jadwalLama = '';
            muatJadwal();
            perbarui();
        });
        jadwal.addEventListener('change', perbaruiPeringatanJadwal);
        document.getElementById('ulang-jadwal').addEventListener('click', muatJadwal);
        document.querySelectorAll('input[name="status_bayar"], input[name="jenis_bayar"]').forEach(function (r) { r.addEventListener('change', perbarui); });
        metode.addEventListener('change', perbaruiRingkasan);
        tanggal.addEventListener('change', perbaruiRingkasan);
        tombolKode.addEventListener('click', terapkanKode);
        tombolHapusKode.addEventListener('click', function () { kode.value = ''; resetKode('Kode dilepas.'); perbarui(); });
        kode.addEventListener('input', function () { if (kodeTerapan) { resetKode('Kode diubah. Tekan Terapkan untuk memeriksa ulang.'); perbarui(); } });
        kode.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); terapkanKode(); } });

        if (pakaiKhusus) {
            pakaiKhusus.addEventListener('change', perbarui);
            hargaKhusus.addEventListener('input', perbaruiRingkasan);
            // Tampilan ribuan "1.500.000" saat selesai mengetik; server menerima bentuk ini.
            hargaKhusus.addEventListener('blur', function () {
                var angka = angkaKhusus();
                if (angka !== null) { hargaKhusus.value = angka.toLocaleString('id-ID'); }
                perbaruiRingkasan();
            });
        }

        // Bukti bayar: periksa ukuran di browser supaya galatnya jelas (server tetap memeriksa isi dan ukuran)
        bukti.addEventListener('change', function () {
            var berkas = bukti.files && bukti.files[0];
            var pesan = berkas && berkas.size > MAKS_BUKTI ? 'Ukuran berkas ' + (berkas.size / 1048576).toFixed(1).replace('.', ',') + ' MB melebihi batas ' + (MAKS_BUKTI / 1048576) + ' MB.' : '';
            bukti.setCustomValidity(pesan);
            galatBukti.textContent = pesan;
            bukti.classList.toggle('is-invalid', pesan !== '');
        });

        // ---------- Simpan: konfirmasi ringkasan (SweetAlert) lalu kirim ----------
        function ringkasanKonfirmasi() {
            var h = hitung();
            var baris = [
                ['Nama', document.getElementById('nama').value.trim()],
                ['Program', teksOpsi(program)],
                ['Jadwal', teksOpsi(jadwal)],
                ['Total', h.total === null ? '-' : rp(h.total) + (h.total === 0 ? ' (gratis)' : '')],
                ['Status', statusRingkas(h)]
            ];
            // DOM (textContent), bukan string HTML: isian pengguna tidak pernah ditafsirkan sebagai markup
            var dl = document.createElement('dl');
            dl.className = 'konfirmasi-manual';
            baris.forEach(function (b) {
                var dt = document.createElement('dt'); dt.textContent = b[0];
                var dd = document.createElement('dd'); dd.textContent = b[1] || '-';
                dl.appendChild(dt); dl.appendChild(dd);
            });
            return dl;
        }

        function konfirmasi() {
            // Pustaka konfirmasi gagal dimuat: kirim saja, server tetap memvalidasi semuanya.
            if (typeof Swal === 'undefined') { return Promise.resolve(true); }

            return Swal.fire({
                title: 'Simpan pendaftar manual?',
                html: ringkasanKonfirmasi(),
                showCancelButton: true,
                confirmButtonText: 'Ya, simpan',
                cancelButtonText: 'Periksa lagi'
            }).then(function (hasil) { return hasil.isConfirmed === true; });
        }

        form.addEventListener('submit', function (event) {
            if (form.dataset.dikonfirmasi === '1') { return; } // sudah dikonfirmasi: lanjut (pencegah kirim ganda di bawah ikut berjalan)

            event.preventDefault();
            if (!form.checkValidity()) { form.reportValidity(); return; }
            if (jadwal.value === '') { jadwal.setCustomValidity('Pilih jadwal.'); form.reportValidity(); jadwal.setCustomValidity(''); return; }

            konfirmasi().then(function (lanjut) {
                if (!lanjut) { return; }
                form.dataset.dikonfirmasi = '1';
                // Ditunda satu putaran: bila pustaka konfirmasi tidak ada, janji ini selesai SELAGI peristiwa submit pertama
                // masih berjalan, dan requestSubmit() yang dipanggil saat itu diabaikan peramban.
                setTimeout(function () { if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); } }, 0);
            });
        });
        window.addEventListener('pageshow', function (event) { if (event.persisted) { delete form.dataset.dikonfirmasi; } });

        // ---------- Awal: pulihkan isian lama (setelah galat validasi) ----------
        perbarui();
        if (program.value !== '') { muatJadwal(); }
        // Kode yang tadinya sudah diterapkan diperiksa ulang supaya diskon di ringkasan kembali
        if (kode.value.trim() !== '' && (idPromo.value !== '' || idReferral.value !== '') && !isDp()) { terapkanKode(); }
    })();
</script>
@include('pesan_program.partials.cegah-kirim-ganda')
@endsection
