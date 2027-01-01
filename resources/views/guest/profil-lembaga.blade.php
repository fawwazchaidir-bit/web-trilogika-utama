@extends('layouts.front.main')

@php
    $metaPixelEvent = 'PageView';
    $metaPixelData = [
        'page_type' => 'about',
        'page_title' => 'Profil Lembaga',
    ];
@endphp

@section('content')

<style>
/* ===== TITLE ===== */
.page-heading {
    text-align: center;
    margin-bottom: 56px;
}
.page-heading h2 {
    font-weight: 800;
}
.page-heading .divider {
    width: 48px;
    height: 3px;
    background: #c5161d;
    margin: 12px auto 0;
    border-radius: 2px;
}

/* ===== PROFILE TEXT ===== */
.profile-text p {
    font-size: 15px;
    line-height: 1.8;
    margin-bottom: 16px;
}

/* ===== RED CARDS ===== */
.red-card {
    background: linear-gradient(135deg, #8C1007, #430602);
    color: #fff;
    border-radius: 16px;
    padding: 48px;
    margin-bottom: 24px;
}

.red-card.reverse {
    background: linear-gradient(135deg, #430602, #8C1007);
}

.red-card h3 {
    font-weight: 700;
    margin-bottom: 24px;
    color: #f2f2f2;
}

.red-card p,
.red-card li {
    font-size: 20px;
    line-height: 1.8;
    text-align: justify;
}

/* ===== VIDEO ===== */
.video-box {
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 6px 20px rgba(0,0,0,.08);
}

/* ===== WHITE INFO ===== */
.white-card {
    background: #fff;
    border-radius: 16px;
    padding: 32px;
    border: 1px solid #eee;
    box-shadow: 0 6px 20px rgba(0,0,0,.06);
}

.white-card h3 {
    font-weight: 700;
    margin-bottom: 16px;
}
.white-card p {
    font-size: 20px;
    line-height: 1.8;
    text-align: justify;
}

/* ===== SECTION SUB TITLE ===== */
.section-subtitle {
    font-size: 24px;
    font-weight: 700;
    margin-bottom: 16px;
}

/* ===== GAMBARAN UMUM ===== */
.profile-wrap {
    display: flex;
    gap: 24px;
}

.profile-accent {
    width: 6px;
    background: linear-gradient(180deg, #8C1007, #430602);
    border-radius: 6px;
}

.profile-content p {
    font-size: 18px;
    line-height: 1.8;
    margin-bottom: 16px;
    text-align: justify;
}

/* ===== VISI MISI TITLE ===== */
.vm-heading {
    text-align: center;
    margin: 64px 0 40px;
}

/* ===== KENALI KAMI ===== */
.gray-section {
    background: #f2f2f2;
    /* border-radius: 16px; */
    padding: 40px;
    margin: 56px 0;
}

.gray-section h4 {
    font-weight: 700;
    margin-bottom: 12px;
}
.gray-section p {
    font-size: 20px;
    line-height: 1.8;
    text-align: justify;
}

/* coba start */
.hero-section {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        padding: 4rem 0;
        margin-bottom: 3rem;
    }
    
    .hero-section h1 {
        font-size: 1.5rem;
        font-weight: 800;
        color: var(--heading-color);
        margin-bottom: 1rem;
    }
    
    .hero-section .lead {
        font-size: 1.3rem;
        color: var(--default-color);
        /* max-width: 700px; */
        max-width: none;
        text-align: justify;
    }
/* coba end */
</style>

<main class="main">

<!-- BREADCRUMB -->
<div class="page-title">
    <div class="container">
        <nav class="breadcrumbs">
            <ol>
                <li><a href="{{ route('page.home') }}">Home</a></li>
                <li class="current">Profil Lembaga</li>
            </ol>
        </nav>
    </div>
</div>

{{-- coba start --}}
    <section class="hero-section" data-aos="fade-up">
        <div class="container">
            <div class="row align-items-center">
                <div class="col-lg-12">
                    <h1>Gambaran Umum Lembaga</h1>
                
                    <p class="lead">
                        Trilogika Edutama adalah Lembaga Diklat Profesi yang berlokasi di Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291. Kami hadir sebagai mitra strategis dalam pengembangan kompetensi yang terukur, profesional, dan sesuai standar industri.
                    </p>

                    <p class="lead">
                        Dengan pengalaman dalam menyelenggarakan program pemberdayaan dan pelatihan bersertifikat kompetensi BNSP, kami melayani kebutuhan masyarakat, sektor swasta, hingga instansi pemerintah daerah (eksekutif dan legislatif). Layanan kami mencakup berbagai bidang penting seperti pendidikan, sosial, ekonomi, budaya, ketenagakerjaan, pemerintahan, dan politik (demokrasi).
                    </p>

                    <p class="lead">
                        Kami memiliki komitmen kuat untuk meningkatkan kualitas dan daya saing Sumber Daya Manusia (SDM). Trilogika Edutama berperan aktif mendukung pemerintah dalam mempercepat peningkatan kompetensi nasional, memperkuat hubungan antara dunia pendidikan dan industri, serta membangun jejaring usaha yang luas dan berkelanjutan.
                    </p>

                    <p class="lead">
                        Sebagai lembaga pelatihan yang terus berkembang, kami menawarkan beragam program unggulan: pendidikan dan pelatihan vokasi, pemagangan, asesmen kompetensi, hingga layanan konsultansi bagi instansi, lembaga, dan perusahaan yang ingin meningkatkan kapasitas organisasi melalui riset dan pelatihan yang tepat sasaran.
                    </p>
                </div>
            </div>
        </div>
    </section>
{{-- coba end --}}

<section class="section">
<div class="container">

    <!-- TITLE -->
    <div class="page-heading" data-aos="fade-up">
        <h2>Visi & Misi</h2>
        <div class="divider"></div>
    </div>

    <!-- VISI -->
    <div class="red-card" data-aos="fade-up">
        <h3>Visi</h3>
        <p class="mb-0">
            Lembaga yang kredibel sebagai partner dalam meningkatkan kualitas Sumber Daya Manusia Indonesia berbasis kompetensi secara komprehensif.
        </p>
    </div>

    <!-- MISI -->
    <div class="red-card reverse" data-aos="fade-up" data-aos-delay="100">
        <h3>Misi</h3>
        <ol class="ps-3 mb-0">
            <li>Menyelenggarakan berbagai studi, pelatihan (bimtek), vokasi dan pemagangan dalam sumber daya manusia dan produktivitas.</li>
            <li>Merencanakan, memasarkan, menyelenggarakan, hingga mengavaluasi program pengembangan sumber daya manusia.</li>
            <li>Memberikan layanan terbaik dengan fokus pada pemecahan masalah sumber daya manusia.</li>
        </ol>
    </div>
</div>
</section>
    
    

    {{-- coba start --}}
    <section class="gray-section" data-aos="fade-up">
        <div class="container">
            <div class="row align-items-center">
                

                <div class="col-md-6">
                    <h4>Yuk, kenali kami lebih dekat!</h4>
                    <p class="mb-5">
                        Tonton video profil kami dan temukan cerita, nilai, serta komitmen yang kami bangun untuk memberikan pelayanan terbaik.
                    </p>
                </div>

                <div class="col-md-6">
                    <div class="ratio ratio-16x9 video-box">
                        <iframe src="https://www.youtube.com/embed/wTq7wdlWGWs"
                                allowfullscreen></iframe>
                    </div>
                </div>
            </div>
        </div>
    </section>
{{-- coba end --}}

    <section class="section">
        <div class="container">
        <!-- WHY -->
            <div class="white-card" data-aos="fade-up">
                <h3 class="fw-bold mb-3">Mengapa Perlu Sertifikasi?</h3>
                <p class="mb-0">
                    Dalam rangka menyongsong Indonesia Emas 2045, Trilogika Edutama Yogyakarta sebagai Lembaga Pelatihan Kerja Berbasis Kompetensi yang telah Terakreditasi oleh Kementerian Tenaga Kerja RI menyediakan berbagai skema pengembangan kompetensi. Sertifikasi Kompetensi diperlukan untuk membuktikan bahwa seseorang telah memiliki kualifikasi yang diperlukan baik secara Knowledge, Skill, maupun Attitude sesuai standar yang telah ditetapkan yaitu Standar Kompetensi Kerja Nasional Indonesia (SKKNI) dan Standar Internasional (SI).
                </p>
            </div>

        </div>
    </section>

</main>
@endsection