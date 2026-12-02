@extends('layouts.front.main')

@section('style')
<style>
    /* Senior-friendly styles - larger fonts, better contrast */
    .kerja-sama-section {
        font-size: 1.1rem;
        line-height: 1.8;
    }
    
    .kerja-sama-section h2 {
        font-size: 2.2rem;
        font-weight: 700;
        margin-bottom: 1.5rem;
    }
    
    .kerja-sama-section p {
        margin-bottom: 1.2rem;
    }
    
    .feature-card {
        background: var(--surface-color);
        border-radius: 16px;
        padding: 2rem;
        height: 100%;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        transition: transform 0.3s ease, box-shadow 0.3s ease;
        border-left: 4px solid var(--accent-color);
    }
    
    .feature-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 8px 30px rgba(0, 0, 0, 0.12);
    }
    
    .feature-card .icon {
        width: 70px;
        height: 70px;
        background: linear-gradient(135deg, var(--accent-color), var(--accent-color-2));
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        margin-bottom: 1.5rem;
    }
    
    .feature-card .icon i {
        font-size: 2rem;
        color: #fff;
    }
    
    .feature-card h4 {
        font-size: 1.4rem;
        font-weight: 700;
        margin-bottom: 1rem;
        color: var(--heading-color);
    }
    
    .feature-card p {
        font-size: 1.05rem;
        color: var(--default-color);
    }
    
    .benefit-item {
        display: flex;
        align-items: flex-start;
        gap: 1rem;
        margin-bottom: 1.5rem;
        padding: 1.2rem;
        background: #f8f9fa;
        border-radius: 12px;
    }
    
    .benefit-item .check-icon {
        width: 36px;
        height: 36px;
        min-width: 36px;
        background: var(--accent-color);
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    
    .benefit-item .check-icon i {
        color: #fff;
        font-size: 1.1rem;
    }
    
    .benefit-item p {
        margin: 0;
        font-size: 1.1rem;
    }
    
    .cta-section {
        background: linear-gradient(135deg, var(--accent-color), var(--accent-color-2));
        border-radius: 20px;
        padding: 3rem;
        text-align: center;
        color: #fff;
    }
    
    .cta-section h3 {
        font-size: 1.8rem;
        font-weight: 700;
        margin-bottom: 1rem;
        color: #fff;
    }
    
    .cta-section p {
        font-size: 1.15rem;
        margin-bottom: 1.5rem;
        opacity: 0.95;
    }
    
    .btn-cta {
        background: #fff;
        color: var(--accent-color);
        font-size: 1.1rem;
        font-weight: 600;
        padding: 14px 40px;
        border-radius: 50px;
        display: inline-flex;
        align-items: center;
        gap: 10px;
        transition: all 0.3s ease;
        text-decoration: none;
    }
    
    .btn-cta:hover {
        background: #f8f9fa;
        color: var(--accent-color-2);
        transform: scale(1.05);
    }
    
    .hero-section {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        padding: 4rem 0;
        margin-bottom: 3rem;
    }
    
    .hero-section h1 {
        font-size: 2.8rem;
        font-weight: 800;
        color: var(--heading-color);
        margin-bottom: 1rem;
    }
    
    .hero-section .lead {
        font-size: 1.3rem;
        color: var(--default-color);
        max-width: 700px;
    }

    /* coba start */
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

    

    .video-box {
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 6px 20px rgba(0,0,0,.08);
    width: auto;
    }
    /* coba end */
</style>
@endsection

@section('content')
<main class="main">

    <!-- Page Title / Breadcrumb -->
    <div class="page-title" data-aos="fade">
        <div class="container d-lg-flex justify-content-between align-items-center">
            <nav class="breadcrumbs">
                <ol>
                    <li><a href="{{ route('page.home') }}">Home</a></li>
                    <li class="current">Kerja Sama</li>
                </ol>
            </nav>
        </div>
    </div>

    <!-- Hero Section -->
    <section class="hero-section" data-aos="fade-up">
        <div class="container">
            <div class="row align-items-center">
                <div class="col-lg-8">
                    <h1>Program Kerja Sama</h1>
                    <p class="lead">
                        Trilogika Edutama membuka peluang kerja sama dengan berbagai pihak untuk 
                        menyelenggarakan pelatihan dan pengembangan kompetensi SDM yang berkualitas.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- Main Content -->
    <section class="kerja-sama-section py-5">
        <div class="container">
            
            <!-- Section Title -->
            <div class="text-center mb-5" data-aos="fade-up">
                <h2>Jenis Kerja Sama</h2>
                <p class="text-muted" style="font-size: 1.15rem; max-width: 600px; margin: 0 auto;">
                    Kami menyediakan berbagai bentuk kerja sama yang dapat disesuaikan dengan kebutuhan mitra.
                </p>
            </div>

            <!-- Feature Cards -->
            <div class="row g-4 mb-5">
                
                <!-- Card 1: Instansi Pemerintah -->
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-delay="100">
                    <div class="feature-card">
                        <div class="icon">
                            <i class="bi bi-building"></i>
                        </div>
                        <h4>Instansi Pemerintah</h4>
                        <p>
                            Kerja sama pelatihan untuk ASN, pemerintah daerah, lembaga negara dan masyarakat dalam 
                            meningkatkan kompetensi sesuai kebutuhan.
                        </p>
                    </div>
                </div>

                <!-- Card 2: Perusahaan Swasta -->
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-delay="200">
                    <div class="feature-card">
                        <div class="icon">
                            <i class="bi bi-briefcase"></i>
                        </div>
                        <h4>Perusahaan Swasta</h4>
                        <p>
                            Program pengembangan SDM untuk perusahaan meliputi pelatihan karyawan, 
                            sertifikasi profesi, dan pengembangan karir.
                        </p>
                    </div>
                </div>

                <!-- Card 3: Lembaga Pendidikan -->
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-delay="300">
                    <div class="feature-card">
                        <div class="icon">
                            <i class="bi bi-mortarboard"></i>
                        </div>
                        <h4>Lembaga Pendidikan</h4>
                        <p>
                            Kolaborasi dengan sekolah, universitas, dan lembaga kursus untuk 
                            program sertifikasi dan peningkatan mutu pendidikan vokasi.
                        </p>
                    </div>
                </div>

            </div>

        </div>
    </section>
            <!-- Benefits Section -->
            {{-- <div class="row mt-5" data-aos="fade-up">
                <div class="col-lg-6">
                    <h2>Keuntungan Bermitra</h2>
                    <p style="font-size: 1.1rem;">
                        Bergabung sebagai mitra Trilogika Edutama memberikan berbagai keuntungan 
                        untuk pengembangan SDM organisasi Anda.
                    </p>
                    <br>
                    <div class="ratio ratio-16x9 video-box">
                        <iframe src="https://www.youtube.com/embed/wTq7wdlWGWs"
                                allowfullscreen></iframe>
                    </div>
                </div>
                
                <div class="col-lg-6">
                    <div class="benefit-item" data-aos="fade-left" data-aos-delay="100">
                        <div class="check-icon">
                            <i class="bi bi-check-lg"></i>
                        </div>
                        <p><strong>Program Kustom</strong> - Materi pelatihan disesuaikan dengan kebutuhan spesifik organisasi Anda</p>
                    </div>
                    <div class="benefit-item" data-aos="fade-left" data-aos-delay="200">
                        <div class="check-icon">
                            <i class="bi bi-check-lg"></i>
                        </div>
                        <p><strong>Instruktur Berpengalaman</strong> - Tenaga pengajar profesional dengan sertifikasi nasional dan internasional</p>
                    </div>
                    <div class="benefit-item" data-aos="fade-left" data-aos-delay="300">
                        <div class="check-icon">
                            <i class="bi bi-check-lg"></i>
                        </div>
                        <p><strong>Sertifikat Resmi</strong> - Peserta mendapatkan sertifikat kompetensi yang diakui</p>
                    </div>
                    <div class="benefit-item" data-aos="fade-left" data-aos-delay="400">
                        <div class="check-icon">
                            <i class="bi bi-check-lg"></i>
                        </div>
                        <p><strong>Fleksibel</strong> - Jadwal dan lokasi pelatihan dapat disesuaikan</p>
                    </div>
                </div>
            </div> --}}

            {{-- coba start --}}
                <section class="gray-section" data-aos="fade-up">
                    <div class="container">
                        <div class="row align-items-center">
                            
                            <div class="col-md-6">
                                <h4>Keuntungan Bermitra</h4>
                                <p class="mb-5">
                                    Bergabung sebagai mitra Trilogika Edutama memberikan berbagai keuntungan 
                        untuk pengembangan SDM organisasi Anda.
                                </p>
                                <div class="vid mb-5">
                                    <div class="ratio ratio-16x9 video-box">
                                        <iframe src="https://www.youtube.com/embed/wTq7wdlWGWs"
                                                allowfullscreen></iframe>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="benefit-item" data-aos="fade-left" data-aos-delay="100">
                                    <div class="check-icon">
                                        <i class="bi bi-check-lg"></i>
                                    </div>
                                    <p><strong>Program Kustom</strong><br>Materi pelatihan disesuaikan dengan kebutuhan spesifik organisasi Anda</p>
                                </div>
                                <div class="benefit-item" data-aos="fade-left" data-aos-delay="200">
                                    <div class="check-icon">
                                        <i class="bi bi-check-lg"></i>
                                    </div>
                                    <p><strong>Instruktur Berpengalaman</strong><br>Tenaga pengajar profesional dengan sertifikasi Nasional dan Internasional</p>
                                </div>
                                <div class="benefit-item" data-aos="fade-left" data-aos-delay="300">
                                    <div class="check-icon">
                                        <i class="bi bi-check-lg"></i>
                                    </div>
                                    <p><strong>Sertifikat Resmi</strong><br>Peserta mendapatkan sertifikat kompetensi yang diakui</p>
                                </div>
                                <div class="benefit-item" data-aos="fade-left" data-aos-delay="400">
                                    <div class="check-icon">
                                        <i class="bi bi-check-lg"></i>
                                    </div>
                                    <p><strong>Fleksibel</strong><br>Jadwal dan lokasi pelatihan dapat disesuaikan</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            {{-- coba end --}}

            <!-- CTA Section -->
             <section class="kerja-sama-section py-5">
                <div class="container">
                    <div class="cta-section mt-5" data-aos="zoom-in">
                        <h3>Tertarik Untuk Bermitra?</h3>
                        <p>Hubungi kami sekarang untuk konsultasi dan informasi lebih lanjut tentang program kerja sama.</p>
                        <a href="https://wa.me/6285701246319?text=Halo,%20saya%20tertarik%20untuk%20kerja%20sama%20dengan%20Trilogika%20Edutama" 
                        target="_blank" 
                        class="btn-cta">
                            <i class="bi bi-whatsapp"></i>
                            Hubungi via WhatsApp
                        </a>
                    </div>

                </div>
            </section>

</main>
@endsection
