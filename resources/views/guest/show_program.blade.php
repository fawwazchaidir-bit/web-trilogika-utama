@extends('layouts.front.main')
@section('style')
    <style>
        ul.custom-list {
            list-style: none;
            /* Hilangkan bullet bawaan */
            padding-left: 0;
        }

        ul.custom-list li {
            position: relative;
            padding-left: 30px;
            /* Spasi untuk ikon */
            margin-bottom: 5px;
            margin-top: 5px;
        }

        ul.custom-list li::before {
            content: "\F26B";
            /* Unicode untuk bi-check-circle */
            font-family: "bootstrap-icons";
            position: absolute;
            left: 0;
            font-size: 1.2rem;
            /* Ukuran ikon */
        }

        /* Styling konten seperti Blogspot */
        .program-content {
            font-size: 16px;
            line-height: 1.8;
            color: #333;
            word-wrap: break-word;
        }

        /* Styling untuk gambar dalam konten */
        .program-content img {
            max-width: 100% !important;
            height: auto !important;
            display: block;
            margin: 20px auto;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }

        /* Styling paragraf */
        .program-content p {
            margin-bottom: 1.2em;
            text-align: justify;
        }

        /* Styling heading */
        .program-content h1,
        .program-content h2,
        .program-content h3,
        .program-content h4,
        .program-content h5,
        .program-content h6 {
            margin-top: 1.5em;
            margin-bottom: 0.8em;
            font-weight: 600;
            line-height: 1.3;
            color: #222;
        }

        /* Styling list */
        .program-content ul,
        .program-content ol {
            margin: 1em 0;
            padding-left: 2em;
        }

        .program-content li {
            margin-bottom: 0.5em;
        }

        /* Styling blockquote */
        .program-content blockquote {
            border-left: 4px solid #0d6efd;
            padding-left: 1em;
            margin: 1.5em 0;
            font-style: italic;
            color: #555;
        }

        /* Styling link */
        .program-content a {
            color: #0d6efd;
            text-decoration: none;
        }

        .program-content a:hover {
            text-decoration: underline;
        }

        /* Styling video embed */
        .program-content iframe {
            max-width: 100%;
            display: block;
            margin: 20px auto;
            border-radius: 8px;
        }

        /* Styling code */
        .program-content code {
            background-color: #f5f5f5;
            padding: 2px 6px;
            border-radius: 3px;
            font-family: 'Courier New', monospace;
            font-size: 0.9em;
        }

        .program-content pre {
            background-color: #f5f5f5;
            padding: 15px;
            border-radius: 5px;
            overflow-x: auto;
            margin: 1.5em 0;
        }

        /* Styling table jika ada */
        .program-content table {
            width: 100%;
            border-collapse: collapse;
            margin: 1.5em 0;
        }

        .program-content table th,
        .program-content table td {
            border: 1px solid #ddd;
            padding: 8px 12px;
            text-align: left;
        }

        .program-content table th {
            background-color: #f8f9fa;
            font-weight: 600;
        }

        /* Responsive untuk mobile */
        @media (max-width: 768px) {
            .program-content {
                font-size: 15px;
            }

            .program-content img {
                margin: 15px auto;
            }
        }

        #jadwal .btn-primary-2 {
            box-shadow: 0 6px 18px rgba(140,16,7,0.25);
        }

        /* Buuton */
    .btn-daftar {
        color: white;
        border: none;
        background: rgb(60, 156, 246);
        padding: 15px;
        font-size: 1rem;
        text-align: center;
        cursor: pointer;
        border-radius: 20px;

        box-shadow:
            0 0 20px #bdb;

    }


    .btn-daftar:hover {

        transform: scale(1.05);
        border: none;
        background: gray;
        padding: 15px;
        /* font-size: 14px; */
         font-size: 1rem;
        text-align: center;
        cursor: pointer;
        border-radius: 20px;


        background: linear-gradient(110deg, #ff2400, #e81d1d,
                #e8b71d, #e3e81d, #1de840, #2b1de8, #1ddde8, #dd00f3, #dd00f3);

        background-size: 1800% 1800%;

        -webkit-animation: rainbow 14s ease infinite;
        -z-animation: rainbow 14s ease infinite;
        -o-animation: rainbow 14s ease infinite;
        animation: rainbow 14s ease infinite;

    }


    @-webkit-keyframes rainbow {
        0% {
            background-position: 0% 82%
        }

        50% {
            background-position: 100% 19%
        }

        100% {
            background-position: 0% 82%
        }
    }

    @-moz-keyframes rainbow {
        0% {
            background-position: 0% 82%
        }

        50% {
            background-position: 100% 19%
        }

        100% {
            background-position: 0% 82%
        }
    }

    @-o-keyframes rainbow {
        0% {
            background-position: 0% 82%
        }

        50% {
            background-position: 100% 19%
        }

        100% {
            background-position: 0% 82%
        }
    }

    @keyframes rainbow {
        0% {
            background-position: 0% 82%
        }

        50% {
            background-position: 100% 19%
        }

        100% {
            background-position: 0% 82%
        }

    }

    .btn-daftar-dis {
        color: white;
        border: none;
        background: rgb(70, 70, 70);
        padding: 15px;
        font-size: 1rem;
        text-align: center;
        cursor: pointer;
        border-radius: 20px;

        box-shadow:
            0 0 20px #bdb;

    }

    /* Close Button */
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
                        <li class="current">Program Details</li>
                    </ol>
                </nav>
            </div>
        </div>
        <!-- End Page Title -->

        <!-- Starter Section Section -->
        <section id="starter-section" class="starter-section section ">
            <div class="container-fluid">

                @if ($program->status !== 'active')
                    <div class="row px-4 mb-4">
                        <div class="col-12 col-lg-9 mx-auto">
                            <div class="alert alert-warning d-flex align-items-center" role="alert">
                                <i class="bi bi-exclamation-triangle-fill fs-3 me-3"></i>
                                <div>
                                    <strong>Program Tidak Aktif</strong><br>
                                    Pendaftaran untuk program ini saat ini sudah ditutup. Silakan hubungi kami untuk
                                    informasi lebih lanjut.
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                <div class="row gy-4 px-0 px-md-4">

                    <!-- IMAGE -->
                    <div class="col-12 col-lg-3 mb-3 mb-lg-0">
                        <img src="{{ img_url('image/program/' . $program->image) }}" class="img-fluid rounded w-100"
                            alt="{{ filled($program->image_alt) ? $program->image_alt : $program->title }}"
                            fetchpriority="high" decoding="async">
                    </div>

                    <!-- INFO -->
                    <div class="col-12 col-lg-6 d-flex flex-column justify-content-between">
                        <div>
                            <h1 class="h3">{{ $program->title }}</h1>

                            <div class="d-flex gap-1 flex-column py-2">
                                <div>
                                    <i class="bi bi-award"></i>
                                    {{ strtoupper($program->setifikasi ?? 'pelatihan') }}
                                </div>
                                <div>
                                    <i class="bi bi-calendar3"></i>
                                    @if ($nextSchedule)
                                        {{ optional($nextSchedule->start_time)->format('d M Y') }}
                                        -
                                        {{ optional($nextSchedule->end_time)->format('d M Y') }}
                                    @else
                                        Jadwal belum tersedia
                                    @endif
                                </div>
                                <div>
                                    <i class="bi bi-people"></i>
                                    {{ $nextSchedule->quota ?? $program->quota }} Quota
                                </div>
                                <div>

                                    <i class="bi {{ $program->tipe_pelaksanaan_info['icon'] }}"></i> {{ $program->tipe_pelaksanaan_info['label'] }}

                                 
                                </div>
                            </div>
                        </div>

                        <!-- BUTTONS -->
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            <a href="#informasi" class="btn btn-outline-primary-2 flex-fill flex-md-grow-0">Informasi</a>
                            <a href="#kurikulum" class="btn btn-outline-primary-2 flex-fill flex-md-grow-0">Kurikulum</a>
                            <a href="#jadwal" class="btn btn-outline-primary-2 flex-fill flex-md-grow-0">Jadwal</a>
                            {{-- <a href="#instruktur" class="btn btn-outline-primary-2 flex-fill flex-md-grow-0">Instruktur</a> --}}
                        </div>
                    </div>

                    <!-- PRICE -->
                    <div class="col-12 col-lg-3 d-flex align-items-start">
                        <div class="card shadow w-100">
                            <div class="card-body">
                                <div class="d-flex justify-content-between mb-2">
                                    <span class="fs-4 fw-bold text-red">Harga</span>
                                    <span class="fs-4 fw-bold text-red">
                                        {{ $program->harga_label }}
                                    </span>
                                </div>

                                <p class="text-center text-secondary">
                                    Daftarkan dirimu sekarang dan dapatkan harga spesial
                                </p>

                                @if ($program->status === 'active')
                                    <a href="#jadwal" class="btn btn-primary-2 w-100">
                                        Pilih Jadwal & Daftar
                                    </a>
                                @else
                                    <button class="btn btn-secondary w-100" disabled>
                                        <i class="bi bi-lock me-2"></i>Pendaftaran Ditutup
                                    </button>
                                @endif
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </section><!-- /Starter Section Section -->

        <div data-bs-spy="scroll" data-bs-target="#navbar-example" data-bs-offset="50" class="scrollspy-example">
            <!-- informasi -->
            <section id="informasi" class="informasi section ">
                <div class="container">
                    <div class="row">
                        {{-- <div class="col-10 col-lg-10 mx-auto"> --}}
                        <div class="col-12 col-lg-10 mx-auto">
                            <h2>Informasi</h2>
                            <div class="program-content">
                                {!! demote_h1($program->content) !!}
                            </div>
                            
                            {{-- Content Images - Blogspot Style (Vertical) --}}
                            @if($program->content_images && count($program->content_images) > 0)
                                <div class="content-images-vertical mt-4">
                                    @foreach($program->content_images as $index => $imagePath)
                                        <div class="mb-4 text-center">
                                            <img src="{{ asset('storage/' . $imagePath) }}" 
                                                 alt="Gambar Program {{ $index + 1 }}" 
                                                 loading="lazy" decoding="async"
                                                 class="img-fluid rounded shadow-sm"
                                                 style="max-width: 100%; height: auto;">
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </section>
            <!-- end informasi -->

            <section id="kurikulum">
                <div class="container">
                    <div class="row">
                        <div class="col-12 col-lg-10 mx-auto">
                            <h2>Unit Kompetensi</h2>

                            @if ($program->schema && $program->schema->unitKompetensis->count() > 0)
                                {{-- Tampilkan dari Schema / Unit Kompetensi --}}
                                <div class="card shadow-sm mb-3">
                                    <div class="card-header bg-primary text-white">
                                        <strong>{{ $program->schema->nomor }} - {{ $program->schema->judul }}</strong>
                                    </div>
                                    <div class="card-body">
                                        <table class="table table-striped mb-0">
                                            <thead>
                                                <tr>
                                                    <th style="width: 20%">Kode Unit</th>
                                                    <th>Judul Unit Kompetensi</th>
                                                    <th style="width: 20%">Jenis Standar</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($program->schema->unitKompetensis as $unit)
                                                    <tr>
                                                        <td><code>{{ $unit->kode }}</code></td>
                                                        <td>{{ $unit->judul }}</td>
                                                        <td><span
                                                                class="badge bg-secondary">{{ $unit->jenis_standar ?? '-' }}</span>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            @else
                                {{-- Fallback ke kurikulum JSON lama --}}
                                @if (count($program->kurikulum_sections) > 0)
                                    <div class="accordion" id="accordionKurikulum">
                                        @foreach ($program->kurikulum_sections as $index => $section)
                                            <div class="accordion-item">
                                                <h2 class="accordion-header">
                                                    <button class="accordion-button {{ $index > 0 ? 'collapsed' : '' }}"
                                                        type="button" data-bs-toggle="collapse"
                                                        data-bs-target="#kurikulum-{{ $index }}"
                                                        aria-expanded="{{ $index === 0 ? 'true' : 'false' }}"
                                                        aria-controls="kurikulum-{{ $index }}">
                                                        {{ $section['title'] ?? 'Section ' . ($index + 1) }}
                                                    </button>
                                                </h2>
                                                <div id="kurikulum-{{ $index }}"
                                                    class="accordion-collapse collapse {{ $index === 0 ? 'show' : '' }}"
                                                    data-bs-parent="#accordionKurikulum">
                                                    <div class="accordion-body">
                                                        @if (isset($section['materi']) && is_array($section['materi']) && count($section['materi']) > 0)
                                                            <ol>
                                                                @foreach ($section['materi'] as $materi)
                                                                    <li class="border-bottom mb-3">
                                                                        <div class="d-flex justify-content-between">
                                                                            <div>{{ $materi['name'] ?? 'Materi' }}</div>
                                                                            <div class="">{{ $materi['jp'] ?? '0' }}
                                                                                JP</div>
                                                                        </div>
                                                                    </li>
                                                                @endforeach
                                                            </ol>
                                                        @else
                                                            <p class="text-muted">Belum ada materi untuk section ini.</p>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                @else
                                    <div class="alert alert-info">
                                        <i class="bi bi-info-circle"></i> Unit Kompetensi untuk program ini sedang dalam
                                        proses penyusunan.
                                    </div>
                                @endif
                            @endif
                        </div>
                    </div>
                </div>
            </section>


            <section id="jadwal" class="section mt-4">
                <div class="container">
                    <div class="row">
                        <div class="col-12 col-lg-10 mx-auto">
                            <h2>Jadwal Tersedia</h2>
                            @if ($program->activeSchedules->isEmpty())
                                <p class="text-muted">Belum ada jadwal aktif.</p>
                            @else
                                <div class="row g-3">
                                    @foreach ($program->activeSchedules as $schedule)
                                        <div class="col-md-6">
                                            <div class="card h-100 shadow-sm">
                                                <div class="card-body">
                                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                                        @if ($program->isScheduleOpenForRegistration($schedule))
                                                            <span class="badge bg-primary text-uppercase">{{ $schedule->status }}</span>
                                                        @else
                                                            <span class="badge bg-secondary text-uppercase">CLOSED</span>
                                                        @endif
                                                        <small class="text-muted">Quota: {{ $schedule->quota }}</small>
                                                    </div>
                                                    <p class="mb-2"><i class="bi bi-calendar3"></i> Jadwal:
                                                        {{ optional($schedule->start_time)->format('d M Y H:i') }} -
                                                        {{ optional($schedule->end_time)->format('d M Y H:i') }}</p>

                                                    {{-- T2: tanpa link pendaftaran route() melempar error 500, jadi tombol dikunci. --}}
                                                    @if ($program->isScheduleOpenForRegistration($schedule) && filled($program->link))
                                                        <a class="btn btn-outline-primary w-100"
                                                            href="{{ route('mendaftar.program', $program->link) }}?schedule_id={{ $schedule->id }}">
                                                            Pilih Jadwal Ini
                                                        </a>
                                                    @else
                                                        <button class="btn btn-secondary w-100" disabled>
                                                            <i class="bi bi-lock me-1"></i> Pendaftaran Ditutup
                                                        </button>
                                                    @endif

                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                {{-- CTA GLOBAL DI BAWAH JADWAL --}}
                                <div class="text-center mt-4">

                                    @if ($program->status === 'active' && $program->nearest_schedule && filled($program->link))

                                        <a href="{{ route('mendaftar.program', $program->link) }}?schedule_id={{ $program->nearest_schedule->id }}"
                                        class="btn-daftar btn-lg px-5">
                                            <i class="bi bi-check-circle me-2"></i>
                                            Daftar Sekarang
                                        </a>

                                        {{-- <div class="text-muted mt-2">
                                            Jadwal terdekat:
                                            <strong>
                                                {{ optional($program->nearest_schedule->start_time)->format('d M Y') }}
                                            </strong>
                                        </div> --}}

                                    @else

                                        <button class="btn-daftar-dis btn-secondary btn-lg px-5" disabled>
                                            <i class="bi bi-lock me-2"></i>
                                            Jadwal Belum Tersedia
                                        </button>

                                    @endif

                                </div>

                            @endif
                        </div>
                    </div>
                </div>
            </section>

            {{-- <section id="instruktur" class="instruktur">
                <div class="container">
                    <div class="row">
                        <div class="col-12 col-lg-10 mx-auto">
                    <h1 class="mb-3">Instruktur</h1>
                    <div class="card shadow mb-5">
                        <div class="card-body">
                            <div class="row">
                                <div class="col-8 col-lg-2 mb-3 text-center mx-auto">
                                    <img src="https://dummyimage.com/300x300"
                                        class="img-fluid rounded-circle"
                                        alt="">
                                </div>

                                <div class="col-12 col-lg-10">
                                    <div class="d-flex flex-column gap-1">
                                        <h3>Suparjono S.Pd</h3>
                                        <div>
                                            <i class="bi bi-briefcase fs-5"></i>
                                            Instruktur Pertama
                                        </div>
                                        <div>
                                            <i class="bi bi-clock fs-5"></i>
                                            4 tahun pengalaman
                                        </div>
                                        <div class="mt-3">
                                            <p>Lorem ipsum dolor sit amet consectetur adipisicing elit. Enim ab quas culpa cumque ad excepturi necessitatibus veritatis dignissimos est tempore?</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div>
                    </div>

                </div>
            </section> --}}
        </div>

    </main>
@endsection

@section('script')
    <script>
        // Tombol "Pilih Jadwal & Daftar" dan menu Informasi/Kurikulum/Jadwal menggulir ke section di halaman ini.
        // Gambar konten memakai loading="lazy" tanpa ukuran, jadi baru dimuat saat halaman sedang menggulir dan
        // mendorong section tujuan ke bawah (jadwal tidak tercapai). Solusinya: muat semua gambar di atas tujuan
        // lebih dulu, gulir, lalu luruskan lagi posisi setiap kali ada gambar yang selesai dimuat.
        (function () {
            var BATAS_MS = 8000;

            function gulirKe(target, perilaku) {
                target.scrollIntoView({ behavior: perilaku, block: 'start' });
            }

            function gambarTertunda(target) {
                return Array.prototype.filter.call(document.querySelectorAll('main img'), function (img) {
                    // Hanya gambar yang posisinya di atas tujuan yang bisa menggeser tujuan.
                    var sebelumTujuan = img.compareDocumentPosition(target) & Node.DOCUMENT_POSITION_FOLLOWING;
                    return sebelumTujuan && !img.complete;
                });
            }

            function menujuSection(target) {
                var tertunda = gambarTertunda(target);
                tertunda.forEach(function (img) { img.loading = 'eager'; });

                gulirKe(target, 'smooth');
                if (tertunda.length === 0) return;

                var dibatalkan = false;
                var batalkan = function () { dibatalkan = true; lepas(); };
                var acara = ['wheel', 'touchstart', 'keydown', 'mousedown'];
                function lepas() {
                    acara.forEach(function (nama) { window.removeEventListener(nama, batalkan); });
                }
                // Pengunjung menggulir sendiri: jangan dipaksa kembali ke tujuan.
                acara.forEach(function (nama) { window.addEventListener(nama, batalkan, { passive: true, once: true }); });
                setTimeout(lepas, BATAS_MS);

                var mulai = Date.now();
                tertunda.forEach(function (img) {
                    var luruskan = function () {
                        if (!dibatalkan && Date.now() - mulai < BATAS_MS) gulirKe(target, 'auto');
                    };
                    img.addEventListener('load', luruskan, { once: true });
                    img.addEventListener('error', luruskan, { once: true });
                });
            }

            document.addEventListener('click', function (e) {
                var tautan = e.target.closest('a[href^="#"]');
                if (!tautan) return;
                var id = tautan.getAttribute('href').slice(1);
                var target = id ? document.getElementById(id) : null;
                if (!target || !target.closest('main')) return;

                e.preventDefault();
                if (history.pushState) history.pushState(null, '', '#' + id);
                menujuSection(target);
            });
        })();
    </script>
@endsection
