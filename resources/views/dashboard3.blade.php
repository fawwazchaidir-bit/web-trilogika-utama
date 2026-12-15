@extends('layouts.admin.main')
@section('content')
    {{-- Nominal rupiah tidak boleh pecah di tengah angka pada layar HP (col-6 hanya ~96px) --}}
    <style>
        .kartu-nominal { white-space: nowrap; font-size: clamp(.8rem, 4vw, 1.5rem); }
    </style>
    <div class="page-content">

        <div class="page-heading">
            <div class="col-12">
                <div class="row">
                    <div class="col-12 col-lg-6 mb-4">
                        {{-- <h3 class="text-capitalize">{{ Auth::user()->name }} // Dashboard</h3> --}}

                        <h3 class="text-capitalize">Dashboard</h3>
                    </div>

                    {{-- Profile Card di kanan atas --}}
                    <div class="col-12 col-lg-6 mb-4">
                        @role('admin|super-admin')
                            {{-- Filter periode: cukup lewat query string ?periode= --}}
                            <div class="d-flex flex-wrap align-items-center justify-content-lg-end gap-2 mb-2">
                                <div class="btn-group btn-group-sm" role="group" aria-label="Filter periode">
                                    @foreach($periodeOpsi as $kunci => $nama)
                                        <a href="{{ route('dashboard', ['periode' => $kunci]) }}"
                                            class="btn {{ $periode === $kunci ? 'btn-primary' : 'btn-outline-primary' }}">{{ $nama }}</a>
                                    @endforeach
                                </div>
                                <small class="text-muted">{{ $rentang['start']->copy()->locale('id')->translatedFormat('d M Y') }}
                                    - {{ $rentang['end']->copy()->locale('id')->translatedFormat('d M Y') }}</small>
                            </div>
                        @endrole
                        <div class="card mb-4">
                            <div class="card-body py-3 px-4">
                                <div class="d-flex align-items-center">
                                    <div class="avatar bg-primary avatar-xl me-3">
                                        <span class="avatar-content fs-3">{{ Str::substr(Auth::user()->name, 0, 2) }}</span>
                                    </div>
                                    <div class="ms-3 name flex-grow-1">
                                        <h5 class="font-bold mb-1">{{ Auth::user()->name }}</h5>
                                        <span
                                            class="badge bg-light-primary">{{ Auth::user()->roles->first()->name ?? 'User' }}</span>
                                    </div>
                                    <div class="dropdown">
                                        <button class="btn btn-sm btn-light-secondary dropdown-toggle" type="button"
                                            id="profileDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                                            <i class="bi bi-gear"></i>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="profileDropdown">
                                            <li><a class="dropdown-item" href="{{ route('profile.edit') }}"><i class="bi bi-person me-2"></i>Edit
                                                    Profile</a></li>
                                            <li>
                                                <form action="{{ route('logout') }}" method="post">
                                                    @csrf
                                                    <button type="submit" class="dropdown-item text-danger"><i
                                                            class="bi bi-box-arrow-left me-2"></i>Logout</button>
                                                </form>
                                            </li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

        </div>
        <div class="page-content">

            <section class="row">
                {{-- Full width row for all widgets --}}
                <div class="col-12">
                    <div class="row">
                        {{--
                        @role('guest')
                        <div class="col-6 col-lg-3 col-md-6">
                            <a href="{{ route('form.app') }}">
                                <div class="card">
                                    <div class="card-body px-4 py-4-5">
                                        <div class="row">
                                            <div
                                                class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                                                <span class="btn btn-lg icon mb-2 text-white"
                                                    style="background-color: var(--bs-purple)"><i
                                                        class="bi bi-pencil"></i></span>
                                            </div>
                                            <div class="col-md-8 col-lg-12 col-xl-12 col-xxl-7">
                                                <h6 class="font-extrabold mb-0">Form</h6>
                                                <h6 class="text-muted font-semibold">Form Aplication</h6>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </a>
                        </div>

                        <div class="col-6 col-lg-3 col-md-6">
                            <a href="{{ route('bukti.persyaratan') }}">
                                <div class="card">
                                    <div class="card-body px-4 py-4-5">
                                        <div class="row">
                                            <div
                                                class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                                                <span class="btn btn-lg icon btn-success mb-2"><i
                                                        class="bi bi-pc-display"></i></span>
                                            </div>
                                            <div class="col-md-8 col-lg-12 col-xl-12 col-xxl-7">
                                                <h6 class="font-extrabold mb-0">Bukti</h6>
                                                <h6 class="text-muted font-semibold">Persyaratan</h6>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </a>
                        </div>

                        <div class="col-6 col-lg-3 col-md-6">
                            <a href="{{ route('all.sertifikasi') }}">
                                <div class="card">
                                    <div class="card-body px-4 py-4-5">
                                        <div class="row">
                                            <div
                                                class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                                                <span class="btn btn-lg icon btn-warning mb-2"><i
                                                        class="bi bi-folder"></i></span>
                                            </div>
                                            <div class="col-md-8 col-lg-12 col-xl-12 col-xxl-7">
                                                <h6 class="font-extrabold mb-0">Pendaftaran</h6>
                                                <h6 class="text-muted font-semibold">Daftar Sertifikasi</h6>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </a>
                        </div>
                        <div class="col-6 col-lg-3 col-md-6">
                            <a href="#">
                                <div class="card">
                                    <div class="card-body px-4 py-4-5">
                                        <div class="row">
                                            <div
                                                class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                                                <span class="btn btn-lg icon btn-success mb-2"><i
                                                        class="bi bi-pc-display"></i></span>
                                            </div>
                                            <div class="col-md-8 col-lg-12 col-xl-12 col-xxl-7">
                                                <h6 class="font-extrabold mb-0">CBT</h6>
                                                <h6 class="text-muted font-semibold">Computer Base Test</h6>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </a>
                        </div>
                        @endrole
                        --}}
                        @role('admin|super-admin')
                        {{-- Kartu ringkasan: omzet dan rata-rata transaksi hanya untuk super-admin; Piutang DP untuk admin dan super-admin --}}
                        {{-- Peringatan: pesanan batal yang masih tercatat menerima uang (uang kembali lewat refund super-admin).
                             Admin biasa hanya melihat jumlah; nominal dan kaitannya dengan omzet hanya untuk super-admin. --}}
                        @if (($metrik['batal_berbayar']['jumlah'] ?? 0) > 0)
                            <div class="col-12 mb-3">
                                <div class="alert alert-warning mb-0" role="alert" data-peringatan-batal-berbayar>
                                    <i class="bi bi-exclamation-triangle me-1"></i>
                                    {{ $metrik['batal_berbayar']['jumlah'] }} pesanan batal masih tercatat menerima uang{{ $superAdmin ? ' (total Rp '.number_format($metrik['batal_berbayar']['nominal'], 0, ',', '.').', masih terhitung di omzet)' : '' }}. Bila uangnya sudah dikembalikan ke peserta, super-admin mencatat refund di halaman detail pesanan.
                                </div>
                            </div>
                        @endif
                        @if ($superAdmin)
                            <div class="col-6 col-lg-3 col-md-6 mb-4">
                                <div class="card h-100">
                                    <div class="card-body px-4 py-4-5">
                                        <h6 class="text-muted font-semibold" title="Uang yang diterima menurut tanggal bayar (refund mengurangi, pembayaran yang dibatalkan tidak dihitung, biaya layanan tidak ikut)">Omzet {{ Str::lower($rentang['label']) }}</h6>
                                        <h4 class="font-extrabold mb-1 kartu-nominal">Rp {{ number_format($metrik['omzet']['total'], 0, ',', '.') }}</h4>
                                        @if ($metrik['omzet']['persen'] === null)
                                            <small class="text-muted">Belum ada pembanding</small>
                                        @else
                                            <small class="{{ $metrik['omzet']['persen'] >= 0 ? 'text-success' : 'text-danger' }}">
                                                <i class="bi {{ $metrik['omzet']['persen'] >= 0 ? 'bi-arrow-up' : 'bi-arrow-down' }}"></i>
                                                {{ number_format(abs($metrik['omzet']['persen']), 1, ',', '.') }}%
                                            </small>
                                            <small class="text-muted">vs {{ $rentang['prev_start']->copy()->locale('id')->translatedFormat('d M') }} - {{ $rentang['prev_end']->copy()->locale('id')->translatedFormat('d M Y') }}</small>
                                        @endif
                                        @if ($metrik['omzet']['tanpa_pembayaran'] > 0)
                                            <small class="text-danger d-block mt-1">{{ $metrik['omzet']['tanpa_pembayaran'] }} pesanan lunas belum punya catatan pembayaran (jalankan <code>php artisan pembayaran:backfill</code>), tidak terhitung di omzet.</small>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endif
                        <div class="col-6 col-lg-3 col-md-6 mb-4">
                            <div class="card h-100">
                                <div class="card-body px-4 py-4-5">
                                    <h6 class="text-muted font-semibold">Transaksi lunas {{ Str::lower($rentang['label']) }}</h6>
                                    <h4 class="font-extrabold mb-1">{{ number_format($metrik['lunas']['jumlah'], 0, ',', '.') }}</h4>
                                    <small class="text-muted">termasuk {{ $metrik['lunas']['dp'] }} DP; tidak termasuk gratis</small>
                                </div>
                            </div>
                        </div>
                        @unless ($superAdmin)
                            {{-- Admin biasa: angka status di baris atas (tanpa kartu nominal) --}}
                            <div class="col-6 col-lg-3 col-md-6 mb-4">
                                <div class="card h-100">
                                    <div class="card-body px-4 py-4-5">
                                        <h6 class="text-muted font-semibold">Gratis {{ Str::lower($rentang['label']) }}</h6>
                                        <h4 class="font-extrabold mb-1">{{ number_format($metrik['gratis'], 0, ',', '.') }}</h4>
                                        <small class="text-muted">pesanan Rp0, tidak masuk lunas</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-lg-3 col-md-6 mb-4">
                                <div class="card h-100">
                                    <div class="card-body px-4 py-4-5">
                                        <h6 class="text-muted font-semibold">Menunggu bayar</h6>
                                        <h4 class="font-extrabold mb-1">{{ number_format($metrik['menunggu_aktif'], 0, ',', '.') }}</h4>
                                        <small class="text-muted">dibuat dalam {{ $jamAktif }} jam, perlu di-follow-up</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-lg-3 col-md-6 mb-4">
                                <div class="card h-100">
                                    <div class="card-body px-4 py-4-5">
                                        <h6 class="text-muted font-semibold">Menggantung</h6>
                                        <h4 class="font-extrabold mb-1 text-secondary">{{ number_format($metrik['menggantung'], 0, ',', '.') }}</h4>
                                        <small class="text-muted">lewat {{ $jamAktif }} jam, tidak disinkronkan lagi</small>
                                    </div>
                                </div>
                            </div>
                        @endunless
                        @if ($superAdmin)
                            <div class="col-6 col-lg-3 col-md-6 mb-4">
                                <div class="card h-100">
                                    <div class="card-body px-4 py-4-5">
                                        <h6 class="text-muted font-semibold">Rata-rata nilai transaksi</h6>
                                        <h4 class="font-extrabold mb-1 kartu-nominal">Rp {{ number_format($metrik['omzet']['rata_rata'], 0, ',', '.') }}</h4>
                                        <small class="text-muted d-block">{{ $rentang['label'] }}</small>
                                        {{-- Beda dengan kartu "Transaksi lunas" (menghitung pesanan menurut status dan paid_at): satu pesanan DP lalu
                                             pelunasan menjadi dua pembayaran di sini, jadi angka ini bukan omzet dibagi jumlah pesanan lunas.
                                             Teks yang terlihat sengaja pendek: kalimat penuh membungkus tujuh baris pada 390 px (kartu dua kolom,
                                             151 px) dan membuat kartu jauh lebih tinggi dari tetangganya; rinciannya ada di tooltip. --}}
                                        <small class="text-muted d-block" title="Omzet dibagi jumlah pembayaran masuk. DP dan pelunasan dihitung terpisah, jadi angka ini bukan omzet dibagi jumlah pesanan lunas.">omzet / jumlah pembayaran masuk</small>
                                    </div>
                                </div>
                            </div>
                        @endif
                        {{-- Piutang DP: sisa tagihan nyata pesanan paid_dp (menggantikan estimasi). Admin dan super-admin.
                             Definisi sama dengan filter "Ada sisa tagihan" di daftar pendaftar yang dituju tautan. --}}
                        <div class="col-6 col-lg-3 col-md-6 mb-4">
                            <div class="card h-100">
                                <div class="card-body px-4 py-4-5">
                                    <h6 class="text-muted font-semibold" title="Sisa tagihan pesanan DP yang belum lunas (tanpa pesanan batal dan terhapus), posisi hari ini">Piutang DP</h6>
                                    <h4 class="font-extrabold mb-1 kartu-nominal">Rp {{ number_format($metrik['piutang_dp']['nominal'], 0, ',', '.') }}</h4>
                                    <small class="text-muted d-block">dari {{ $metrik['piutang_dp']['jumlah'] }} pesanan DP belum lunas, posisi hari ini</small>
                                    <a href="{{ route('admin.pesan-program.index', ['ada_sisa' => 1]) }}" class="small">Lihat daftar pendaftar</a>
                                    @if ($metrik['piutang_dp']['belum_dimigrasi'] > 0)
                                        <small class="text-warning d-block mt-1">{{ $metrik['piutang_dp']['belum_dimigrasi'] }} pesanan lama belum dimigrasi ke riwayat pembayaran; angkanya perkiraan sampai <code>php artisan pembayaran:backfill</code> dijalankan.</small>
                                    @endif
                                </div>
                            </div>
                        </div>

                        {{-- Widget 1: Pendaftaran Langsung --}}
                        <div class="col-12 col-lg-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h5 class="mb-0"><i class="bi bi-person-lines-fill text-warning me-2"></i>Pendaftaran
                                        Langsung</h5>
                                    <a href="{{ route('admin.pesan-program.index') }}"
                                        class="btn btn-sm btn-outline-primary">Lihat Semua</a>
                                </div>
                                <div class="card-body">
                                    {{-- Status Summary --}}
                                    <div class="d-flex flex-wrap gap-2 mb-2">
                                        <span class="badge bg-warning text-dark" title="Belum bayar, dibuat dalam {{ $jamAktif }} jam terakhir">Menunggu bayar (aktif): {{ $metrik['menunggu_aktif'] }}</span>
                                        <span class="badge bg-success" title="Periode: {{ $rentang['label'] }}">Lunas: {{ $metrik['lunas']['jumlah'] }}</span>
                                        <span class="badge bg-info" title="Pesanan Rp0, periode: {{ $rentang['label'] }}">Gratis: {{ $metrik['gratis'] }}</span>
                                        <span class="badge bg-danger" title="Dibuat pada periode: {{ $rentang['label'] }}">Batal: {{ $metrik['batal'] }}</span>
                                    </div>
                                    {{-- Menggantung: ditinggal, tidak lagi disinkronkan, bukan "perlu tindakan" --}}
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                        <span class="badge bg-secondary" title="Belum bayar lebih dari {{ $jamAktif }} jam, tidak disinkronkan lagi">Menggantung (&gt; {{ $jamAktif }} jam): {{ $metrik['menggantung'] }}</span>
                                        @if (($metrik['perlu_dicek'] ?? 0) > 0)
                                            <span class="badge bg-warning text-dark" title="Belum lunas di sistem tetapi Midtrans sudah menerima uangnya (mis. nominal tidak cocok); cek manual, tidak ikut Tandai batal">Perlu dicek (uang masuk): {{ $metrik['perlu_dicek'] }}</span>
                                        @endif
                                        @if ($superAdmin && $metrik['menggantung'] > 0)
                                            <form action="{{ route('admin.dashboard.tandai-batal-menggantung') }}" method="POST"
                                                class="d-inline"
                                                onsubmit="return confirm(@js('Tandai batal semua pesanan menggantung (belum dibayar lebih dari '.$jamAktif.' jam dan belum ada uang masuk di Midtrans)? Setiap pesanan dicek dulu ke Midtrans; yang ternyata sudah dibayar tidak dibatalkan. Bila pesanannya banyak, pembatalan dilakukan bertahap: tekan tombol ini lagi sampai selesai. Jumlahnya dihitung saat Anda menekan OK, bisa berbeda dari angka di dashboard yang disegarkan berkala. Hanya status yang berubah menjadi batal, data pesanan tidak dihapus.'));">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-secondary py-0">Tandai batal</button>
                                            </form>
                                        @endif
                                    </div>
                                    {{-- Belum bayar (manual): pesanan yang diinput admin untuk peserta yang bayar langsung dan belum
                                         melunasi. Daftar tagihan untuk admin; tidak pernah menggantung dan tidak ikut Tandai batal.
                                         Tautan ke daftar pendaftar yang difilter (sumber manual + belum bayar). Sengaja bukan kartu
                                         sendiri: kartu ke-5 di baris KPI menggeser pasangan widget di bawahnya (kolom kosong). --}}
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3" data-belum-bayar-manual-baris>
                                        <span class="badge bg-light-primary border" title="Pesanan manual (diinput admin) yang belum dibayar, berapa pun umurnya">Belum bayar (manual): <span data-belum-bayar-manual>{{ number_format($metrik['belum_bayar_manual']['jumlah'], 0, ',', '.') }}</span></span>
                                        <small class="text-muted">tagihan Rp {{ number_format($metrik['belum_bayar_manual']['nominal'], 0, ',', '.') }}</small>
                                        <small>
                                            <a href="{{ route('admin.pesan-program.index', ['sumber' => 'manual', 'belum_bayar' => 1]) }}">Daftar PBK</a>
                                            <span class="text-muted">&middot;</span>
                                            <a href="{{ route('admin.pesan-webinar.index', ['sumber' => 'manual', 'belum_bayar' => 1]) }}">Webinar</a>
                                        </small>
                                    </div>
                                    {{-- List --}}
                                    @if(isset($pendaftaranNeedAction) && $pendaftaranNeedAction->count() > 0)
                                        <div class="table-responsive">
                                            <table class="table table-sm table-hover mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>Nama</th>
                                                        <th>Program</th>
                                                        <th>Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($pendaftaranNeedAction as $pendaftar)
                                                        <tr>
                                                            <td>
                                                                <a href="{{ route('admin.pesan-program.show', $pendaftar->id) }}">
                                                                    {{ Str::limit($pendaftar->nama ?? $pendaftar->name ?? '-', 20) }}
                                                                </a>
                                                            </td>
                                                            <td>{{ Str::limit($pendaftar->program->title ?? '-', 15) }}</td>
                                                            <td>
                                                                <span class="badge {{ $pendaftar->kelas_status }}">{{ $pendaftar->label_status }}</span>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @else
                                        <p class="text-muted mb-0">Tidak ada data pendaftaran yang perlu ditindaklanjuti.</p>
                                    @endif
                                </div>
                            </div>
                        </div>

                        {{-- Widget 2: Programs Aktif Minggu Ini (open dan closed) --}}
                        <div class="col-12 col-lg-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h5 class="mb-0"><i class="bi bi-calendar-check text-info me-2"></i>Program Minggu Ini
                                    </h5>
                                    <a href="{{ route('admin.program.index') }}"
                                        class="btn btn-sm btn-outline-primary">Lihat Semua</a>
                                </div>
                                <div class="card-body">
                                    @if(isset($programsThisWeek) && $programsThisWeek->count() > 0)
                                        <div class="table-responsive">
                                            <table class="table table-sm table-hover mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>Program</th>
                                                        <th>Jadwal</th>
                                                        <th>Peserta lunas</th>
                                                        <th>Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {{-- Tampil 5 baris; sisanya diringkas "+N jadwal lainnya" di bawah tabel --}}
                                                    @foreach($programsThisWeek->take(5) as $schedule)
                                                        <tr>
                                                            <td>{{ Str::limit($schedule->program->title ?? '-', 20) }}</td>
                                                            <td>
                                                                <small class="text-info">
                                                                    {{-- translatedFormat + locale id, sama dengan label grafik ("07 Des"); format('d M') selalu Inggris --}}
                                                                    {{ $schedule->start_time ? $schedule->start_time->copy()->locale('id')->translatedFormat('d M') : '-' }}
                                                                    @if($schedule->end_time)
                                                                        - {{ $schedule->end_time->copy()->locale('id')->translatedFormat('d M') }}
                                                                    @endif
                                                                </small>
                                                            </td>
                                                            <td>
                                                                {{ $schedule->peserta_lunas }}
                                                                @if ($schedule->peserta_gratis > 0)
                                                                    <small class="text-muted">(+{{ $schedule->peserta_gratis }} gratis)</small>
                                                                @endif
                                                            </td>
                                                            <td><span class="badge {{ $schedule->kelas_status }}"
                                                                    title="{{ $schedule->status === 'open' ? 'Pendaftaran masih dibuka' : 'Pendaftaran sudah ditutup, kelas berjalan' }}">{{ $schedule->label_status }}</span></td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                        @if ($programsThisWeek->count() > 5)
                                            <p class="text-muted small mb-0 mt-2">+{{ $programsThisWeek->count() - 5 }} jadwal lainnya minggu ini.
                                                <a href="{{ route('admin.program.index') }}">Lihat semua program</a></p>
                                        @endif
                                    @else
                                        <p class="text-muted mb-0">Tidak ada kelas berjadwal minggu ini. Program belajar mandiri (self-paced) tidak dihitung.</p>
                                    @endif
                                </div>
                            </div>
                        </div>

                        {{-- Widget 3: FB Ads Form (lead terbanyak 30 hari terakhir) --}}
                        <div class="col-12 col-lg-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h5 class="mb-0"><i class="bi bi-megaphone text-primary me-2"></i>FB Ads Form
                                        <small class="text-muted">30 hari terakhir</small></h5>
                                    <a href="{{ route('admin.fbAds.index') }}" class="btn btn-sm btn-outline-primary">Lihat
                                        Semua</a>
                                </div>
                                <div class="card-body">
                                    @if(count($metrik['fb_ads']) > 0)
                                        <div class="table-responsive">
                                            <table class="table table-sm table-hover mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>Form</th>
                                                        <th>Lead masuk</th>
                                                        <th>Aksi</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($metrik['fb_ads'] as $fb)
                                                        <tr>
                                                            <td>{{ Str::limit($fb['title'] ?? '-', 25) }}</td>
                                                            <td>
                                                                <span class="badge bg-info">{{ $fb['lead'] }}
                                                                    lead</span>
                                                            </td>
                                                            <td>
                                                                <a href="{{ route('admin.fbAds.show', $fb['id']) }}"
                                                                    class="btn btn-xs btn-outline-primary">
                                                                    <i class="bi bi-eye"></i>
                                                                </a>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @else
                                        <p class="text-muted mb-0">Belum ada lead FB Ads dalam 30 hari terakhir.</p>
                                    @endif
                                </div>
                            </div>
                        </div>

                        {{-- Widget 4: E-Sertifikat dan Sertifikat Kompetensi --}}
                        <div class="col-12 col-lg-6 mb-4">
                            <div class="card h-100">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h5 class="mb-0"><i class="bi bi-award text-success me-2"></i>E-Sertifikat</h5>
                                    <a href="{{ route('admin.esertif.index') }}" class="btn btn-sm btn-outline-primary">Lihat
                                        Semua</a>
                                </div>
                                <div class="card-body">
                                    {{-- Status Summary --}}
                                    <div class="row mb-3">
                                        <div class="col-4 text-center">
                                            <h3 class="text-warning mb-0">{{ $metrik['esertif']['draft'] }}</h3>
                                            <small class="text-muted">Draft/Pending</small>
                                        </div>
                                        <div class="col-4 text-center">
                                            <h3 class="text-success mb-0">{{ $metrik['esertif']['published'] }}</h3>
                                            <small class="text-muted">Terbit</small>
                                        </div>
                                        <div class="col-4 text-center">
                                            <h3 class="text-primary mb-0">{{ $metrik['esertif']['total'] }}</h3>
                                            <small class="text-muted">Total</small>
                                        </div>
                                    </div>
                                    {{-- Sertifikat kompetensi: draft = antrean ACC super-admin --}}
                                    <div class="d-flex justify-content-between align-items-center border rounded px-3 py-2 mb-3">
                                        <span><i class="bi bi-patch-check me-1"></i>Sertifikat Kompetensi</span>
                                        <span>
                                            <span class="badge bg-warning text-dark" title="Antrean ACC super-admin">Draft: {{ $metrik['kompetensi']['draft'] }}</span>
                                            <span class="badge bg-success">Terbit: {{ $metrik['kompetensi']['published'] }}</span>
                                            <a href="{{ route('admin.sertifikat-kompetensi.index') }}" class="btn btn-xs btn-outline-primary ms-1">Lihat</a>
                                        </span>
                                    </div>
                                    {{-- Draft List --}}
                                    @if(isset($latestDraftSertif) && $latestDraftSertif->count() > 0)
                                        <h6 class="text-muted"><i class="bi bi-clock me-1"></i>Menunggu ACC:</h6>
                                        <ul class="list-unstyled mb-0">
                                            @foreach($latestDraftSertif as $sertif)
                                                <li class="d-flex justify-content-between align-items-center py-1 border-bottom">
                                                    <span>{{ Str::limit($sertif->peserta->nama ?? '-', 20) }}</span>
                                                    <a href="{{ route('admin.esertif.show', $sertif->id) }}"
                                                        class="btn btn-xs btn-warning">
                                                        <i class="bi bi-check2"></i> ACC
                                                    </a>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <p class="text-muted mb-0">Tidak ada sertifikat yang menunggu ACC.</p>
                                    @endif
                                </div>
                            </div>
                        </div>
                        {{-- Widget 5: Line Chart - Pendaftaran masuk vs lunas --}}
                        <div class="col-12 col-lg-8 mb-4">
                            <div class="card h-100">
                                <div class="card-header">
                                    <h5 class="mb-0"><i class="bi bi-graph-up text-primary me-2"></i>Pendaftaran vs Lunas
                                        ({{ $rentang['label'] }})</h5>
                                    <small class="text-muted">Pendaftaran masuk dihitung unik per email + program per hari;
                                        selisih dua garis = pendaftar yang belum atau tidak membayar.</small>
                                </div>
                                <div class="card-body">
                                    <div id="chart-pendaftaran"></div>
                                </div>
                            </div>
                        </div>

                        {{-- Widget 6: Bar Chart - Program Paling Diminati --}}
                        <div class="col-12 col-lg-4 mb-4">

                            {{-- Bar Chart --}}
                            <div class="card h-100">
                                <div class="card-header">
                                    <h5 class="mb-0"><i class="bi bi-bar-chart-fill text-success me-2"></i>Program Favorit
                                    </h5>
                                    <small class="text-muted">{{ $superAdmin ? 'Uang diterima 90 hari terakhir, urut omzet (jumlah = pesanan lunas)' : 'Transaksi lunas 90 hari terakhir' }}</small>
                                </div>
                                <div class="card-body">
                                    <div id="chart-program"></div>
                                </div>
                            </div>
                        </div>
                        {{-- Widget 7: omzet per hari (per bulan untuk Tahun ini); hanya super-admin --}}
                        @if ($superAdmin)
                            <div class="col-12 mb-4">
                                <div class="card h-100">
                                    <div class="card-header">
                                        <h5 class="mb-0"><i class="bi bi-cash-stack text-success me-2"></i>Omzet per {{ $rentang['bucket'] === 'bulan' ? 'bulan' : 'hari' }}
                                            ({{ $rentang['label'] }})</h5>
                                        <small class="text-muted">Uang diterima menurut tanggal bayar; jumlahnya sama dengan kartu Omzet.</small>
                                    </div>
                                    <div class="card-body">
                                        <div id="chart-omzet"></div>
                                    </div>
                                </div>
                            </div>
                        @endif
                        @endrole

                    </div>
                    {{-- row profile visit --}}
                </div>


            </section>


        </div>

    </div>
@endsection
@section('script')
    @if(Auth::user()->hasRole('admin') || Auth::user()->hasRole('super-admin'))
        {{-- Footer admin tidak memuat ApexCharts (tag-nya dikomentari), jadi dimuat di halaman ini. --}}
        <script src="{{ asset('mazer/assets/extensions/apexcharts/apexcharts.min.js') }}"></script>
    @endif
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            {{-- Pesan flash masuk ke konteks JavaScript: pakai json (bukan escape HTML di dalam tanda kutip) --}}
            if (@json(session('success'))) {
                Toastify({
                    text: @json(session('success')),
                    {{-- Pesan hasil yang panjang (mis. hasil Tandai batal dengan rincian) perlu waktu baca lebih lama --}}
                    duration: {{ strlen((string) session('success')) > 100 ? 15000 : 3000 }}, // Durasi toast dalam milidetik
                    close: true, // Menampilkan tombol tutup
                    gravity: "top", // Posisi toast (top, center, bottom)
                    position: "right", // Posisi horizontal toast (left, center, right)
                }).showToast();
            }

            @if(Auth::user()->hasRole('admin') || Auth::user()->hasRole('super-admin'))
                // Line Chart - Pendaftaran masuk vs lunas
                var chartPendaftaran = new ApexCharts(document.querySelector("#chart-pendaftaran"), {
                    chart: {
                        type: 'line',
                        height: 300,
                        toolbar: { show: false },
                        zoom: { enabled: false }
                    },
                    series: [
                        { name: 'Pendaftaran masuk', data: @json($chartMasuk ?? []) },
                        { name: 'Lunas', data: @json($chartLunas ?? []) }
                    ],
                    xaxis: {
                        categories: @json($chartDates ?? []),
                        labels: {
                            rotate: -45,
                            style: { fontSize: '10px' }
                        }
                    },
                    yaxis: {
                        min: 0,
                        forceNiceScale: true,
                        labels: { formatter: function (val) { return Math.round(val); } }
                    },
                    colors: ['#435ebe', '#198754'],
                    stroke: { curve: 'smooth', width: 2 },
                    dataLabels: { enabled: false },
                    legend: { position: 'top' },
                    tooltip: {
                        y: { formatter: function (val) { return val + ' pendaftar'; } }
                    }
                });
                chartPendaftaran.render();

                // Bar Chart - Program Favorit (90 hari, transaksi lunas)
                var programTransaksi = @json($programTransaksi ?? []);
                var programLabels = @json($programLabels ?? []);
                var chartProgram = new ApexCharts(document.querySelector("#chart-program"), {
                    chart: {
                        type: 'bar',
                        height: 300,
                        toolbar: { show: false }
                    },
                    series: [{
                        name: @json($superAdmin ? 'Omzet' : 'Transaksi lunas'),
                        data: @json($programData ?? [])
                    }],
                    xaxis: {
                        categories: programLabels,
                        labels: {
                            style: { fontSize: '10px' },
                            trim: true,
                            maxHeight: 80
                        }
                    },
                    yaxis: {
                        min: 0,
                        forceNiceScale: true,
                        labels: {
                            formatter: function (val) {
                                @if ($superAdmin)
                                    return 'Rp ' + Math.round(val).toLocaleString('id-ID');
                                @else
                                    return Math.round(val);
                                @endif
                            }
                        }
                    },
                    colors: ['#198754'],
                    plotOptions: {
                        bar: {
                            borderRadius: 4,
                            horizontal: false,
                            columnWidth: '60%',
                        }
                    },
                    dataLabels: { enabled: false },
                    tooltip: {
                        // ApexCharts menyisipkan judul tooltip lewat innerHTML: escape agar judul program tidak jadi markup.
                        x: {
                            formatter: function (val, opts) {
                                var el = document.createElement('div');
                                el.textContent = programLabels[opts.dataPointIndex] || '';
                                return el.innerHTML;
                            }
                        },
                        y: {
                            formatter: function (val, opts) {
                                var trx = programTransaksi[opts.dataPointIndex];
                                @if ($superAdmin)
                                    return 'Rp ' + Math.round(val).toLocaleString('id-ID') + ' (' + trx + ' pesanan lunas)';
                                @else
                                    return trx + ' transaksi';
                                @endif
                            }
                        }
                    }
                });
                chartProgram.render();

                @if ($superAdmin)
                    // Bar Chart - Omzet per hari/bulan (basis kas)
                    var rupiah = function (val) { return 'Rp ' + Math.round(val).toLocaleString('id-ID'); };
                    new ApexCharts(document.querySelector("#chart-omzet"), {
                        chart: { type: 'bar', height: 280, toolbar: { show: false } },
                        series: [{ name: 'Omzet', data: @json($chartOmzet ?? []) }],
                        xaxis: { categories: @json($chartOmzetLabels ?? []), labels: { rotate: -45, style: { fontSize: '10px' } } },
                        yaxis: { forceNiceScale: true, labels: { formatter: rupiah } },
                        colors: ['#198754'],
                        plotOptions: { bar: { borderRadius: 4, columnWidth: '60%' } },
                        dataLabels: { enabled: false },
                        tooltip: { y: { formatter: rupiah } }
                    }).render();
                @endif
            @endif
        });
    </script>
@endsection