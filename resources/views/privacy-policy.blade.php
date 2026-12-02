@extends('layouts.main')
@php
setlocale(LC_TIME, 'id_ID');
App::setLocale('id');
@endphp
@section('style')
<style>

    html, body {
        overflow-x: hidden;
    }
    footer {
        background-image: url("{{asset('front/assets')}}/images/meetings-bg.jpg");
        background-position: center center;
        background-attachment: fixed;
        background-repeat: no-repeat;
        background-size: cover;
    }

    section.heading-page {
        background-image: none;
        background-position: center center;
        background-repeat: no-repeat;
        background-size: cover;
        padding-top: 300px;
        padding-bottom: 110px;
        text-align: center;
        filter: grayscale(70%) brightness(50%);
    }

    .header-area {
        background-color: var(--bs-gray-dark);
        position: absolute;
        top: 40px;
        left: 0;
        right: 0;
        z-index: 100;
        -webkit-transition: all .5s ease 0s;
        -moz-transition: all .5s ease 0s;
        -o-transition: all .5s ease 0s;
        transition: all .5s ease 0s;
    }

    section.contact-us {
        background-image: none;
    }

    .meeting-single-item .down-content p.description {
        margin-top: 0px;
        padding-top: 0px;
        border-top: 1px solid #eee;
        margin-bottom: 0px;
        padding-bottom: 0px;
        border-bottom: 1px solid #eee;
    }

    .social {
        top: 5px;
        position: relative;
        margin: 0;
    }

    .list-unstyled {
        padding-left: 0;
        list-style: none;
    }

    /* recent article<1000px */
    @media (max-width: 1000px) {
        #recent-article {
            display: none;
        }
    }

    /* Buuton */
    .btn-daftar {
        color: white;
        border: none;
        background: rgb(60, 156, 246);
        padding: 15px;
        font-size: 14px;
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
        font-size: 14px;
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

    /* Close Button */

    /* Style for consistent image sizes */
    .consistent-image {
        width: 100%;
        /* Ensures the image takes the full width of its container */
        height: 300px;
        /* Sets a fixed height */
        object-fit: cover;
        /* Ensures the image covers the container while maintaining aspect ratio */
    }

    .bg-1 {
        background: linear-gradient(to left, #000046, #1cb5e0);
        background-color: #ffffff;
        background-image: url("https://www.transparenttextures.com/patterns/brick-wall.png");
        /* This is mostly intended for prototyping; please download the pattern and re-host for production environments. Thank you! */
    }
</style>
@endsection
<div class="bg-1">
    @section('content')
    <section class="heading-page header-text mb-30" id="top">
        <div class="container-1">
            <div class="row">
                <div class="col-lg-12">
                    <h6 class="pt-5"></h6>
                    <h2 class="pt-5"></h2>
                </div>
            </div>
        </div>
</div>

</section>
<section class="bg-1" style="margin-top: -350px;">
    <div class="container">
        <div class="row">
            <div class="col-lg-12 mb-5">
                <h1 class="text-center">Kebijakan Privasi Trilogika Edutama</h1>
                <p style="margin-top: 0.6rem;">Berlaku sejak: 1 Desember 2024 · Terakhir diperbarui: 26 November 2026</p>
                <p style="margin-top: 0.6rem;">Selamat datang di Kebijakan Privasi kami. Kami ingin memberikan kejelasan dan keyakinan kepada Anda mengenai bagaimana Trilogika Edutama Training Institute mengumpulkan, menggunakan, dan melindungi informasi pribadi Anda. Dengan membaca Kebijakan Privasi ini, kami berharap Anda merasa nyaman dan yakin bahwa privasi Anda adalah prioritas utama bagi kami.</p>
                <p style="margin-top: 0.6rem;">Dalam Kebijakan Privasi ini, Trilogika Edutama, selaku Pengendali Data Pribadi, berkomitmen untuk menjaga keamanan dan kerahasiaan data pribadi seluruh peserta, mitra, dan pengguna layanan kami, baik yang diselenggarakan secara online maupun offline, termasuk komunikasi melalui WhatsApp dan aplikasi layanan pelanggan kami, TE One.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">1. Komitmen Kami terhadap Privasi Anda</h2>
                <p style="margin-top: 0.6rem;">Kami sangat mengutamakan keamanan Data Pribadi Anda. Dengan penuh tanggung jawab, Kebijakan Privasi ini secara rinci menjelaskan:</p>
                <p style="margin-top: 0.6rem;">Definisi dan jenis Data Pribadi yang kami kumpulkan,</p>
                <p style="margin-top: 0.6rem;">Dasar hukum dan tujuan pengumpulan Data Pribadi,</p>
                <p style="margin-top: 0.6rem;">Cara pengelolaan dan pengendalian Data Pribadi, termasuk pihak ketiga yang terlibat,</p>
                <p style="margin-top: 0.6rem;">Jangka waktu penyimpanan,</p>
                <p style="margin-top: 0.6rem;">Hak Anda dan cara meminta akses, koreksi, atau penghapusan data, serta</p>
                <p style="margin-top: 0.6rem;">Prosedur pembaruan kebijakan privasi.</p>
                <p style="margin-top: 0.6rem;">Semua langkah tersebut kami lakukan berdasarkan ketentuan Undang-Undang Nomor 27 Tahun 2022 tentang Pelindungan Data Pribadi (UU PDP) dan peraturan perundang-undangan terkait lainnya.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">2. Jenis Data Pribadi yang Kami Kumpulkan</h2>
                <p style="margin-top: 0.6rem;">Kami dapat mengumpulkan Data Pribadi berikut:</p>
                <p style="margin-top: 0.6rem;">Nama lengkap,</p>
                <p style="margin-top: 0.6rem;">Nomor identitas (KTP, SIM, atau identitas lainnya),</p>
                <p style="margin-top: 0.6rem;">Alamat email,</p>
                <p style="margin-top: 0.6rem;">Nomor telepon,</p>
                <p style="margin-top: 0.6rem;">Alamat tempat tinggal,</p>
                <p style="margin-top: 0.6rem;">Data pendidikan dan pekerjaan,</p>
                <p style="margin-top: 0.6rem;">Data terkait pelatihan dan sertifikasi yang Anda ikuti,</p>
                <p style="margin-top: 0.6rem;">Data lain yang relevan untuk keperluan administrasi pelatihan dan penerbitan sertifikat.</p>
                <p style="margin-top: 0.6rem;">Data dari komunikasi WhatsApp — bila Anda menghubungi kami atau kami menghubungi Anda melalui WhatsApp, kami memproses:</p>
                <p style="margin-top: 0.6rem;">Nomor WhatsApp, nama profil WhatsApp, dan pengenal akun yang diberikan WhatsApp;</p>
                <p style="margin-top: 0.6rem;">Isi pesan yang Anda kirim dan yang kami kirim kepada Anda, termasuk lampiran (foto, dokumen, audio, video);</p>
                <p style="margin-top: 0.6rem;">Informasi status pesan (terkirim, diterima, dibaca) dan waktu pesan;</p>
                <p style="margin-top: 0.6rem;">Riwayat percakapan dengan nomor WhatsApp resmi kami, bila riwayat tersebut kami sinkronkan dari WhatsApp Business;</p>
                <p style="margin-top: 0.6rem;">Catatan internal staf kami terkait penanganan pertanyaan atau keluhan Anda.</p>
                <p style="margin-top: 0.6rem;">Data teknis website dan aplikasi— alamat IP, jenis perangkat/peramban, dan cookie yang diperlukan agar situs dan aplikasi staf kami berfungsi dan aman.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">3. Dasar Hukum dan Tujuan Penggunaan Data Pribadi</h2>
                <p style="margin-top: 0.6rem;">Kami memproses Data Pribadi berdasarkan: (a) persetujuan Anda; (b) pelaksanaan perjanjian pendaftaran pelatihan/sertifikasi; (c) kewajiban hukum (misalnya pelaporan ke instansi berwenang); dan/atau (d) kepentingan yang sah untuk menjaga keamanan dan mutu layanan, sesuai UU PDP.</p>
                <p style="margin-top: 0.6rem;">Data Pribadi yang kami kumpulkan digunakan untuk:</p>
                <p style="margin-top: 0.6rem;">Keperluan administrasi pendaftaran pelatihan,</p>
                <p style="margin-top: 0.6rem;">Pelaksanaan pelatihan dan penerbitan sertifikat,</p>
                <p style="margin-top: 0.6rem;">Pengelolaan dan pelaporan ke instansi terkait (misalnya: LSP, BNSP, Dinas Ketenagakerjaan),</p>
                <p style="margin-top: 0.6rem;">Komunikasi terkait informasi pelatihan, jadwal, dan layanan kami,</p>
                <p style="margin-top: 0.6rem;">Menjawab pertanyaan, menangani keluhan, dan memberikan layanan pelanggan melalui WhatsApp,</p>
                <p style="margin-top: 0.6rem;">Peningkatan mutu layanan,</p>
                <p style="margin-top: 0.6rem;">Keperluan evaluasi internal dan pengembangan program pelatihan, serta</p>
                <p style="margin-top: 0.6rem;">Menjaga keamanan sistem, mencegah penyalahgunaan, dan memenuhi kewajiban audit.</p>
                <p style="margin-top: 0.6rem;">Kami tidak menjual Data Pribadi Anda dan tidak menggunakan isi percakapan WhatsApp Anda untuk iklan pihak ketiga.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">4. Pihak Ketiga yang Memproses Data</h2>
                <p style="margin-top: 0.6rem;">Kami hanya membagikan Data Pribadi kepada pihak berikut, sebatas yang diperlukan:</p>
                <p style="margin-top: 0.6rem;">Meta Platforms (WhatsApp Business Platform) — penyedia layanan WhatsApp yang mengirim dan menerima pesan antara Anda dan kami. Pemrosesan oleh Meta tunduk pada kebijakan Meta: https://www.whatsapp.com/legal/business-policy dan https://www.facebook.com/privacy/policy</p>
                <p style="margin-top: 0.6rem;">Penyedia server/hosting tempat aplikasi TE One berjalan, berdasarkan perjanjian yang mewajibkan kerahasiaan.</p>
                <p style="margin-top: 0.6rem;">Penyedia penyimpanan cadangan (backup) — salinan cadangan disimpan dalam keadaan terenkripsi, sehingga penyedia tidak dapat membaca isinya.</p>
                <p style="margin-top: 0.6rem;">Instansi berwenang (LSP, BNSP, Dinas Ketenagakerjaan, atau aparat penegak hukum) bila diwajibkan peraturan.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">5. Kerahasiaan dan Keamanan Data Pribadi</h2>
                <p style="margin-top: 0.6rem;">Trilogika Edutama berkomitmen untuk menjaga kerahasiaan Data Pribadi Anda. Kami tidak akan membagikan, menjual, atau menyewakan Data Pribadi Anda kepada pihak ketiga tanpa persetujuan Anda, kecuali sebagaimana dijelaskan pada bagian 4 atau jika diwajibkan oleh hukum atau peraturan yang berlaku.</p>
                <p style="margin-top: 0.6rem;">Kami menerapkan langkah-langkah keamanan teknis dan administratif untuk melindungi Data Pribadi Anda dari akses, penggunaan, atau pengungkapan yang tidak sah, antara lain: koneksi terenkripsi (HTTPS), autentikasi dua faktor untuk staf berwenang, pembatasan akses per channel dan per peran, pencatatan audit atas akses data, serta cadangan data yang terenkripsi.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">6. Jangka Waktu Penyimpanan Data</h2>
                <p style="margin-top: 0.6rem;">Data Pribadi Anda akan disimpan selama masih diperlukan untuk keperluan pelatihan, sertifikasi, layanan pelanggan, dan pemenuhan kewajiban hukum, dengan ketentuan:</p>
                <p style="margin-top: 0.6rem;">Isi percakapan WhatsApp dan lampirannya: hingga 1 (satu) tahun sejak percakapan terakhir, kecuali diperlukan lebih lama untuk kewajiban hukum atau penyelesaian sengketa;</p>
                <p style="margin-top: 0.6rem;">Data teknis mentah dari layanan WhatsApp: paling lama 30 (tiga puluh) hari;</p>
                <p style="margin-top: 0.6rem;">Log teknis sistem: paling lama 90 (sembilan puluh) hari, tanpa isi percakapan;</p>
                <p style="margin-top: 0.6rem;">Data pendaftaran, pelatihan, dan sertifikasi: selama diwajibkan oleh ketentuan lembaga sertifikasi dan peraturan yang berlaku;</p>
                <p style="margin-top: 0.6rem;">Salinan cadangan terenkripsi: dihapus bergulir sesuai jadwal pencadangan.</p>
                <p style="margin-top: 0.6rem;">Apabila data tidak lagi diperlukan, kami akan menghapus atau memusnahkan data Anda dengan cara yang aman.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">7. Hak Anda sebagai Subjek Data</h2>
                <p style="margin-top: 0.6rem;">Sesuai UU PDP, Anda berhak untuk:</p>
                <p style="margin-top: 0.6rem;">Mendapatkan informasi tentang pemrosesan Data Pribadi Anda;</p>
                <p style="margin-top: 0.6rem;">Mengakses dan memperoleh salinan Data Pribadi Anda;</p>
                <p style="margin-top: 0.6rem;">Memperbaiki data yang tidak akurat;</p>
                <p style="margin-top: 0.6rem;">Meminta penghapusan atau pemusnahan Data Pribadi Anda;</p>
                <p style="margin-top: 0.6rem;">Menarik kembali persetujuan yang telah diberikan;</p>
                <p style="margin-top: 0.6rem;">Mengajukan keberatan atas pemrosesan tertentu; serta</p>
                <p style="margin-top: 0.6rem;">Mengajukan pengaduan kepada otoritas yang berwenang.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">8. Cara Meminta Akses atau Penghapusan Data</h2>
                <p style="margin-top: 0.6rem;">Kirim permintaan ke info@trilogikaedutama.id dengan subjek &quot;Permintaan Data Pribadi&quot;, atau melalui WhatsApp resmi kami di +62 857-0124-6319 (HOTLINE).</p>
                <p style="margin-top: 0.6rem;">Sebutkan: nama, nomor WhatsApp/telepon yang digunakan, dan jenis permintaan (akses, koreksi, atau penghapusan).</p>
                <p style="margin-top: 0.6rem;">Kami dapat meminta verifikasi identitas untuk memastikan permintaan berasal dari pemilik data.</p>
                <p style="margin-top: 0.6rem;">Kami akan menanggapi paling lambat 14 (empat belas) hari kerja sejak permintaan terverifikasi, dan memberi tahu Anda bila ada data yang wajib kami simpan karena ketentuan hukum.</p>
                <p style="margin-top: 0.6rem;">Penghapusan di sistem kami tidak menghapus pesan yang tersimpan di perangkat WhatsApp Anda sendiri.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">9. Perubahan Kebijakan Privasi</h2>
                <p style="margin-top: 0.6rem;">Trilogika Edutama dapat mengubah atau memperbarui Kebijakan Privasi ini dari waktu ke waktu untuk menyesuaikan dengan peraturan terbaru atau kebutuhan layanan. Perubahan akan diinformasikan melalui website resmi atau media komunikasi resmi kami, dengan mencantumkan tanggal pembaruan di bagian atas halaman ini.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">10. Persetujuan Anda</h2>
                <p style="margin-top: 0.6rem;">Dengan mendaftar program pelatihan atau sertifikasi, atau dengan menghubungi kami melalui WhatsApp, Anda menyatakan telah membaca dan memahami Kebijakan Privasi ini. Untuk pemrosesan yang memerlukan persetujuan, kami akan meminta persetujuan Anda secara jelas, dan Anda dapat menariknya kembali kapan saja melalui kontak pada bagian 11.</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">11. Informasi Kontak</h2>
                <p style="margin-top: 0.6rem;">Jika Anda memiliki pertanyaan, permintaan, atau pengaduan terkait Data Pribadi Anda, silakan menghubungi kami melalui: Trilogika Edutama Training Institute Alamat: Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291 Email: info@trilogikaedutama.id Telepon/WhatsApp: +62857-0124-6319 Website: https://trilogikaedutama.id</p>
                <h2 style="font-size: 1.35rem; margin-top: 1.8rem;">Disclaimer</h2>
                <p style="margin-top: 0.6rem;">Kebijakan Privasi ini disusun untuk memberikan informasi yang jelas dan mudah dipahami oleh pengguna layanan kami. Jika terdapat perbedaan tafsir atau pertanyaan, Anda dapat menghubungi kontak resmi kami untuk mendapatkan penjelasan lebih lanjut.</p>
            </div>
        </div>
    </div>
</section>
@endsection
@section('script')
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/sharer.js@latest/sharer.min.js"></script>
<script>
    function buttonAlert() {
        Swal.fire({
            title: 'Maaf',
            text: 'Pendaftaran program ini sudah ditutup!',
            icon: 'warning',
            confirmButtonText: 'Back',
            buttonSytling: false,
        })

    }
    // $('#sweetAlert').on('click', function() {
    // })


    // popover
    const popoverTriggerList = document.querySelectorAll('[data-bs-toggle="popover"]')
    const popoverList = [...popoverTriggerList].map(popoverTriggerEl => new bootstrap.Popover(popoverTriggerEl))
    $(document).ready(function() {
        $('[data-toggle="popover"]').popover();
    });
</script>
@endsection
