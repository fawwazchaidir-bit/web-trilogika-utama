@extends('layouts.front.main')

@section('content')

<style>
 .leader-item {
    background: #F2F2F2;
    border-radius: 16px;
    padding: 24px;
    display: flex;
    gap: 24px;
    align-items: center;
    border: 1px solid #eee;
    box-shadow: 0 6px 20px rgba(0,0,0,.06);
}

.leader-photo {
    width: 220px;
    height: 260px;
    flex-shrink: 0;
    border-radius: 12px;
    overflow: hidden;
    border: 2px solid #212121; /* aksen biru seperti figma */
    background: linear-gradient(135deg, #430602, #8C1007);
}

.leader-photo img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

/* .leader-info {
    background: #F2F2F2;
} */

.leader-info h4 {
    font-weight: 700;
    margin-bottom: 6px;
}

.leader-role {
    color: #8C1007;
    font-weight: 600;
    margin-bottom: 12px;
}

.leader-info p {
    color: #666;
    margin-bottom: 0;
}

/* Mobile */
@media (max-width: 768px) {
    .leader-item {
        flex-direction: column;
        text-align: center;
    }

    .leader-photo {
        width: 100%;
        height: 300px;
    }
}
</style>



<main class="main">

    <!-- Page Title -->
    <div class="page-title" data-aos="fade">
        <div class="container d-lg-flex justify-content-between align-items-center">
            <nav class="breadcrumbs">
                <ol>
                    <li><a href="{{ route('page.home') }}">Home</a></li>
                    <li class="current">Profil Pimpinan</li>
                </ol>
            </nav>
        </div>
    </div>

<!-- Section Leader -->
    <section class="leader-section py-5">
        <div class="container">
            
            <div class="section-title text-center mb-5" data-aos="fade-up">
                <h1 class="fw-bold">Pimpinan Perusahaan</h1>
                <p class="text-muted mt-2">Profil para pemimpin yang berperan dalam mengarahkan visi dan misi perusahaan.</p>
            </div>

            <div class="row gy-4">

                <!-- LEADER 1 -->
                <div class="col-12" data-aos="fade-up">
                    <div class="leader-item">
                        
                        <div class="leader-photo">
                            <img src="{{ asset('newfront') }}/assets/img/Hazwan.webp" alt="Hazwan Iskandar Jaya, Founder Trilogika Edutama" width="900" height="900" decoding="async">
                        </div>

                        <div class="leader-info">
                            <h4>Hazwan Iskandar Jaya, S.P., M.M., CMT-ASEAN</h4>
                            <div class="leader-role">Founder of Trilogika Edutama</div>
                            <p>
                                Seorang professional dalam bidang Training & Certification dengan lebih dari 20 tahun pengalaman yang sudah dipercaya oleh Instansi baik Pemerintah maupun Swasta. Background kompetensi beliau adalah sebagai berikut:
                                <br>
                                1. Magister Manajemen dari Universitas  Sarjanawiyata Tamansiswa Yogyakarta.<br>
                                2. Master Trainer in Training Methodology ASEAN Level.<br>
                                3. Asessor Kompetensi BNSP.<br>
                                4. Ahli bidang Manajemen Sumber Daya Manusia.<br>
                            </p>
                        </div>

                    </div>
                </div>

                <!-- LEADER 2 -->
                <div class="col-12" data-aos="fade-up" data-aos-delay="100">
                    <div class="leader-item">

                        <div class="leader-photo">
                            <img src="{{ asset('newfront') }}/assets/img/fix-1.webp" alt="Fawwaz Chaidir, Co-Founder dan CEO Trilogika Edutama" width="381" height="321" loading="lazy" decoding="async">
                        </div>

                        <div class="leader-info">
                            <h4>Fawwaz Chaidir, S.Psi.</h4>
                            <div class="leader-role">Co-Founder & CEO of Trilogika Edutama</div>
                            <p>
                                Seorang CEO yang menjabat untuk periode 2022 - 2027 dengan background cemerlang pada bidang Metodologi dan Manajemen Pemasaran, dengan kompetensi teknis sebagai berikut:<br>
                                1. Sarjana Psikologi Universitas Sarjanawiyata Tamansiswa Yogyakarta.<br>
                                2. Magister Manajemen Universitas Pembangunan Nasional "Veteran" Yogyakarta.<br>
                                3. Master Trainer in Training Methodology by BNSP.<br>
                                4. Asessor Kompetensi BNSP.<br>
                                5. Certified Digital Marketing Specialist.<br>
                                6. Certified in the field of Performance Productivity.<br>
                            </p>
                        </div>

                    </div>
                </div>

            </div>

        </div>
    </section>


</main>
@endsection
