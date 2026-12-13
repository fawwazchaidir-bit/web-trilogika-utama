@extends('layouts.admin.main')

@section('meta')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endsection

@section('content')
@php
    use App\Http\Requests\StoreManualRegistrationRequest as Aturan;
    use App\Models\PembayaranPesanan;

    // Versi fungsional: semua isian bagian A-D dengan old() dan pesan galat. Tahap UI berikutnya memoles tampilannya
    // (ringkasan total, konfirmasi SweetAlert, jadwal lewat AJAX); aturan dan nama field di sini sudah final.
    $hariIni = now()->toDateString();
    $jenisBayarLama = old('jenis_bayar', 'FULL');
    $statusBayarLama = old('status_bayar', 'sudah');
    $programLama = (string) old('id_program', '');
    $jadwalLama = (string) old('program_schedule_id', '');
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
                    <input type="email" name="email" id="email" maxlength="255" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" required>
                    @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Format email diperiksa, tetapi domainnya tidak dicek (input di lokasi bisa offline). Pastikan penulisannya benar.</div>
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

            {{-- Bagian B: program dan jadwal --}}
            <h5 class="border-bottom pb-2 mb-3">B. Program</h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="id_program" class="form-label">Program <span class="text-danger">*</span></label>
                    <select name="id_program" id="id_program" class="form-select @error('id_program') is-invalid @enderror" required>
                        <option value="">Pilih program</option>
                        @foreach ($programs as $program)
                            <option value="{{ $program['id'] }}" @selected($programLama === (string) $program['id'])>{{ $program['title'] }}</option>
                        @endforeach
                    </select>
                    @error('id_program')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @if ($programs->isEmpty())
                        <div class="form-text text-danger">Tidak ada program aktif{{ $webinar ? ' berkategori webinar' : '' }}.</div>
                    @endif
                </div>
                <div class="col-md-6">
                    <label for="program_schedule_id" class="form-label">Jadwal <span class="text-danger">*</span></label>
                    <select name="program_schedule_id" id="program_schedule_id" class="form-select @error('program_schedule_id') is-invalid @enderror" required>
                        <option value="">Pilih jadwal</option>
                        {{-- Semua jadwal tersedia tanpa JavaScript; skrip di bawah menyaring menurut program terpilih --}}
                        @foreach ($programs as $program)
                            @foreach ($program['jadwal'] as $jadwal)
                                <option value="{{ $jadwal['id'] }}" data-program="{{ $program['id'] }}" @selected($jadwalLama === (string) $jadwal['id'])>
                                    {{ $program['title'] }}: {{ $jadwal['label'] }}{{ $jadwal['tertutup'] ? ' (Tertutup, input susulan)' : '' }}
                                </option>
                            @endforeach
                        @endforeach
                    </select>
                    @error('program_schedule_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">
                        @if ($superAdmin)
                            Super-admin boleh memilih jadwal yang sudah ditutup atau lewat (input susulan); jadwal itu diberi label "Tertutup".
                        @else
                            Hanya jadwal yang masih terbuka. Untuk jadwal yang sudah ditutup, hubungi super-admin.
                        @endif
                    </div>
                </div>
            </div>

            {{-- Bagian C: pembayaran --}}
            <h5 class="border-bottom pb-2 mb-3">C. Pembayaran</h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label d-block">Jenis pembayaran <span class="text-danger">*</span></label>
                    @foreach (['FULL' => 'Full (harga program)', 'DP' => 'DP (uang muka)'] as $nilai => $label)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="jenis_bayar" id="jenis_bayar_{{ strtolower($nilai) }}" value="{{ $nilai }}" @checked($jenisBayarLama === $nilai)>
                            <label class="form-check-label" for="jenis_bayar_{{ strtolower($nilai) }}">{{ $label }}</label>
                        </div>
                    @endforeach
                    <div class="form-text" id="info-nominal">Nominal dihitung server dari harga program; biaya admin selalu Rp 0.</div>
                    @error('jenis_bayar')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label d-block">Status pembayaran <span class="text-danger">*</span></label>
                    @foreach (['sudah' => 'Sudah bayar', 'belum' => 'Belum bayar'] as $nilai => $label)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="status_bayar" id="status_bayar_{{ $nilai }}" value="{{ $nilai }}" @checked($statusBayarLama === $nilai)>
                            <label class="form-check-label" for="status_bayar_{{ $nilai }}">{{ $label }}</label>
                        </div>
                    @endforeach
                    <div class="form-text">"Belum bayar" membuat tagihan manual tanpa catatan pembayaran; uangnya dicatat kemudian dari halaman detail.</div>
                    @error('status_bayar')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>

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
                                class="form-control @error('tanggal_bayar') is-invalid @enderror" value="{{ old('tanggal_bayar', $hariIni) }}">
                            @error('tanggal_bayar')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="no_kwitansi" class="form-label">No. kwitansi</label>
                            <input type="text" name="no_kwitansi" id="no_kwitansi" maxlength="100" class="form-control @error('no_kwitansi') is-invalid @enderror" value="{{ old('no_kwitansi') }}">
                            @error('no_kwitansi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="bukti_bayar" class="form-label">Bukti pembayaran</label>
                            <input type="file" name="bukti_bayar" id="bukti_bayar" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                class="form-control @error('bukti_bayar') is-invalid @enderror">
                            @error('bukti_bayar')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">Opsional. JPG, PNG, atau PDF, maksimal {{ \App\Services\Payment\PembayaranService::MAKS_BUKTI_KB / 1024 }} MB. Disimpan privat. Bila form kembali karena galat, pilih berkasnya lagi.</div>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <label for="catatan_admin" class="form-label">Catatan</label>
                    <textarea name="catatan_admin" id="catatan_admin" rows="2" maxlength="2000" class="form-control @error('catatan_admin') is-invalid @enderror"
                        placeholder="mis. bayar di lokasi Bandung, diterima Sdr. X">{{ old('catatan_admin') }}</textarea>
                    @error('catatan_admin')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>

                <div class="col-12">
                    <label for="promo_code" class="form-label">Kode promo / referral</label>
                    <input type="hidden" name="promo_code_id" id="promo_code_id" value="{{ old('promo_code_id') }}">
                    <input type="hidden" name="referral_code_id" id="referral_code_id" value="{{ old('referral_code_id') }}">
                    <div class="input-group">
                        <input type="text" name="promo_code" id="promo_code" maxlength="100" class="form-control @error('promo_code') is-invalid @enderror" value="{{ old('promo_code') }}" autocomplete="off">
                        <button type="button" class="btn btn-outline-primary" id="terapkan-kode">Terapkan</button>
                        @error('promo_code')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="form-text" id="umpan-kode">Hanya untuk pembayaran Full. Kode divalidasi ulang oleh server saat disimpan.</div>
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
                            <input class="form-check-input" type="checkbox" id="pakai_harga_khusus" @checked(old('harga_khusus') !== null && old('harga_khusus') !== '')>
                            <label class="form-check-label" for="pakai_harga_khusus">Pakai harga khusus</label>
                        </div>
                        <div class="form-text">Menggantikan harga program (setelah promo). Wajib disertai alasan dan dicatat di Log Aktivitas.</div>
                    </div>
                    <div class="col-md-6" id="blok-harga-khusus" hidden>
                        <label for="harga_khusus" class="form-label">Harga khusus (Rp)</label>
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

            <button type="submit" class="btn btn-primary">Simpan</button>
            <a href="{{ $daftarKembali }}" class="btn btn-light">Batal</a>
        </form>
    </div>
</div>
@endsection

@section('script')
<script>
    (function () {
        var program = document.getElementById('id_program');
        var jadwal = document.getElementById('program_schedule_id');
        var blokBayar = document.getElementById('blok-sudah-bayar');
        var daftarProgram = @json($programs->keyBy('id'));

        // Jadwal: hanya yang milik program terpilih (tanpa JavaScript semua jadwal tampil; server memeriksa kecocokannya)
        function saringJadwal() {
            var dipilih = program.value;
            Array.prototype.forEach.call(jadwal.options, function (opsi) {
                if (opsi.value === '') { return; }
                var cocok = dipilih !== '' && opsi.dataset.program === dipilih;
                opsi.hidden = !cocok;
                opsi.disabled = !cocok;
                if (!cocok && opsi.selected) { jadwal.value = ''; }
            });
            infoNominal();
        }

        function infoNominal() {
            var info = document.getElementById('info-nominal');
            var data = daftarProgram[program.value];
            var dp = document.getElementById('jenis_bayar_dp');
            if (!data) { info.textContent = 'Nominal dihitung server dari harga program; biaya admin selalu Rp 0.'; return; }
            var rp = function (n) { return 'Rp ' + Number(n).toLocaleString('id-ID'); };
            info.textContent = 'Full ' + rp(data.harga) + (data.dp_tersedia ? '; DP ' + rp(data.harga_dp) : '; program ini tidak menyediakan DP') + '. Biaya admin Rp 0.';
            dp.disabled = !data.dp_tersedia;
            if (dp.disabled && dp.checked) { document.getElementById('jenis_bayar_full').checked = true; }
        }

        function bagianBayar() {
            var sudah = document.getElementById('status_bayar_sudah').checked;
            blokBayar.hidden = !sudah;
            Array.prototype.forEach.call(blokBayar.querySelectorAll('input, select'), function (el) { el.disabled = !sudah; });
        }

        program.addEventListener('change', saringJadwal);
        document.querySelectorAll('input[name="status_bayar"]').forEach(function (r) { r.addEventListener('change', bagianBayar); });
        saringJadwal();
        bagianBayar();

        // Harga khusus (hanya ada bagi super-admin)
        var pakai = document.getElementById('pakai_harga_khusus');
        if (pakai) {
            var blokHarga = document.getElementById('blok-harga-khusus');
            var blokAlasan = document.getElementById('blok-alasan-harga-khusus');
            var perbaruiKhusus = function () {
                blokHarga.hidden = blokAlasan.hidden = !pakai.checked;
                blokHarga.querySelector('input').disabled = blokAlasan.querySelector('input').disabled = !pakai.checked;
            };
            pakai.addEventListener('change', perbaruiKhusus);
            perbaruiKhusus();
        }

        // Kode promo / referral: validasi lewat endpoint yang sama dengan form publik (server memvalidasi ulang saat simpan)
        var tombol = document.getElementById('terapkan-kode');
        var kode = document.getElementById('promo_code');
        var umpan = document.getElementById('umpan-kode');
        var idPromo = document.getElementById('promo_code_id');
        var idReferral = document.getElementById('referral_code_id');

        tombol.addEventListener('click', function () {
            var data = daftarProgram[program.value];
            idPromo.value = idReferral.value = '';
            kode.classList.remove('is-valid', 'is-invalid');

            if (!data) { umpan.textContent = 'Pilih program lebih dulu.'; return; }
            if (kode.value.trim() === '') { umpan.textContent = 'Isi kode terlebih dahulu.'; return; }

            tombol.disabled = true;
            fetch(@json(route('promo-code.validate')), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
                body: JSON.stringify({ code: kode.value.trim(), price: data.harga, program_id: data.id })
            }).then(function (res) { return res.json(); }).then(function (hasil) {
                if (hasil.valid) {
                    if (hasil.type === 'promo') { idPromo.value = hasil.promo.id; } else { idReferral.value = hasil.referral.id; }
                    kode.classList.add('is-valid');
                    umpan.textContent = hasil.message;
                } else {
                    kode.classList.add('is-invalid');
                    umpan.textContent = hasil.message || 'Kode tidak valid';
                }
            }).catch(function () {
                kode.classList.add('is-invalid');
                umpan.textContent = 'Terjadi kesalahan. Silakan coba lagi.';
            }).then(function () { tombol.disabled = false; });
        });
    })();
</script>
@include('pesan_program.partials.cegah-kirim-ganda')
@endsection
