@extends('layouts.front.main')
@php
    // Meta Pixel: PageView untuk halaman tentang kami
    $metaPixelEvent = 'PageView';
    $metaPixelData = [
        'page_type' => 'about',
        'page_title' => 'Visi & Misi',
    ];
@endphp

@section('content')

<style>
.vm-title {
    text-align: center;
    margin-bottom: 48px;
}

.vm-title h1,
.vm-title h2 {
    font-weight: 700;
}

.vm-divider {
    width: 60px;
    height: 3px;
    background: #c5161d;
    margin: 12px auto 0;
    border-radius: 2px;
}

/* Red Cards */
.vm-red-card {
    background: linear-gradient(135deg, #8C1007, #430602);
    color: #fff;
    border-radius: 16px;
    padding: 60px;
    margin-bottom: 24px;
}

.vm-red-card-2 {
    background: linear-gradient(135deg, #430602, #8C1007);
    color: #fff;
    border-radius: 16px;
    padding: 60px;
    margin-bottom: 24px;
}

.vm-red-card p {
    font-size: 20px;
    font-weight: 500;
    font-family: 'Montserrat', sans-serif;

}

.vm-red-card-2 li {
    font-size: 20px;
    font-weight: 500;
   font-family: 'Montserrat', sans-serif;
}



.vm-red-card h3 {
    font-size: 24px;
    font-weight: 700;
    margin-bottom: 12px;
    color: #fff
}


.vm-red-card-2 h3 {
    font-size: 24px;
    font-weight: 700;
    margin-bottom: 12px;
    color: #fff
}

/* Gray Placeholder */
.vm-gray-box {
    background: #e0e0e0;
    border-radius: 12px;
    height: 200px;
}

/* White Info Card */
.vm-white-card {
    background: #fff;
    border-radius: 16px;
    padding: 32px;
    border: 1px solid #eee;
    box-shadow: 0 4px 12px rgba(0,0,0,.05);
}
</style>

<main class="main">

    <!-- Page Title -->
    <div class="page-title" data-aos="fade">
        <div class="container d-lg-flex justify-content-between align-items-center">
            <nav class="breadcrumbs">
                <ol>
                    <li><a href="{{ route('page.home') }}">Home</a></li>
                    <li class="current">Visi Misi</li>
                </ol>
            </nav>
        </div>
    </div>

    <!-- Visi Misi Section -->
    <section class="section">
    <div class="container">

        <!-- TITLE -->
        <div class="vm-title" data-aos="fade-up">
            <h1>Visi & Misi</h1>
            <div class="vm-divider"></div>
        </div>

        <!-- VISI -->
        <div class="vm-red-card" data-aos="fade-up">
            <h3>Visi</h3>
            <p class="mb-0">
                Lembaga yang kredibel sebagai partner dalam meningkatkan kualitas
                Sumber Daya Manusia Indonesia berbasis kompetensi secara komprehensif.
            </p>
        </div>

        <!-- MISI -->
        <div class="vm-red-card-2" data-aos="fade-up" data-aos-delay="100">
            <h3>Misi</h3>
            <ol class="mb-0 ps-3">
                <li>
                    Menyelenggarakan berbagai studi, pelatihan (bimtek), vokasi dan
                    pemagangan dalam sumber daya manusia dan produktivitas.
                </li>
                <li>
                    Merencanakan, memasarkan, menyelenggarakan, hingga mengevaluasi
                    program pengembangan sumber daya manusia.
                </li>
                <li>
                    Memberikan layanan terbaik dengan fokus pada pemecahan masalah
                    sumber daya manusia.
                </li>
            </ol>
        </div>

        <!-- GRAY BOXES -->
        <div class="row g-4 my-4">
            <div class="col-md-6" data-aos="fade-up">
                {{-- <div class="vm-gray-box"></div> --}}
                <div class="ratio ratio-16x9 rounded-4 overflow-hidden shadow-sm">
                        <iframe src="https://www.youtube.com/embed/wTq7wdlWGWs?si=gwh5vNHQUFAHjCe0"
                                title="YouTube video" allowfullscreen></iframe>
                </div>
            </div>
            <div class="col-md-6" data-aos="fade-up" data-aos-delay="100">
                {{-- <div class="vm-gray-box"></div> --}}
                <div class="ratio ratio-16x9 rounded-4 overflow-hidden shadow-sm">
                        <iframe src="https://www.youtube.com/embed/KJWs7Y8KYko?si=QCqeEy6L5tyXZpCz"
                                title="YouTube video" allowfullscreen></iframe>
                </div>
            </div>
        </div>

        <!-- WHY CERTIFICATION -->
        <div class="vm-white-card" data-aos="fade-up">
            <h3 class="fw-bold mb-3">Mengapa Perlu Sertifikasi?</h3>
            <p class="mb-0">
                Dalam rangka Masyarakat Ekonomi ASEAN, Trilogika Edutama Yogyakarta
                sebagai lembaga Pendidikan Vokasi dan Pelatihan Ketenagakerjaan
                menyediakan berbagai skema sertifikasi profesi. Sertifikasi
                kompetensi membuktikan bahwa seseorang telah memiliki kemampuan
                dan keahlian dalam pengetahuan, keterampilan, serta sikap kerja
                yang sesuai dengan tuntutan pekerjaannya.
            </p>
        </div>

    </div>
</section>


</main>
@endsection
