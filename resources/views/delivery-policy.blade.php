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
                <h1 class="text-center">Delivery Policy</h1><br><br><br>
                <b>Kebijakan Pengiriman Materi Pelatihan dan Sertifikasi</b>
                <p>Kami berkomitmen untuk menyediakan materi pelatihan serta sertifikasi dengan cepat dan tepat waktu kepada semua peserta. Berikut adalah rincian kebijakan pengiriman terkait program pelatihan dan sertifikasi kami:</p>
                <b>Waktu Pemrosesan Materi Pelatihan</b>
                <ul>
                    <li>Setelah pendaftaran Anda berhasil dikonfirmasi, akses ke materi pelatihan akan diberikan melalui email dalam waktu 1-2 hari kerja.</li>
                    <li>Materi pelatihan digital dapat diakses melalui platform online kami, dengan login yang akan diberikan setelah proses pendaftaran selesai.</li>
                    <li>Jika ada materi pelatihan fisik (seperti buku atau perangkat belajar tambahan), pengirimannya akan diproses dalam waktu 2-4 hari kerja setelah konfirmasi pendaftaran.</li>
                </ul><br>

                <b>Pengiriman Sertifikat</b>
                <ul>
                    <li>sertif pelatihan akan dikirim pada 3-5 hari kerja.</li>
                    <li>sertifikat kopetensi / BNSP akan dikirim pada 14-30 hari kerja.</li>
                </ul><br>

                <b>Biaya Pengiriman</b>
                <ul>
                    <li>Sertifikat kopetensi tidak dikenakan biaya pengiriman.</li>
                    <li>Sertifikat pelatihan tidak dikenakan biaya pengiriman.</li>
                </ul><br>

                <b>Nomor Pelacakan dan Konfirmasi Pengiriman</b>
                <ul>
                    <li>Untuk semua pengiriman fisik, nomor pelacakan akan dikirimkan melalui email, memungkinkan peserta untuk memantau status pengiriman sertifikat atau materi pelatihan mereka.</li>
                    <li>Konfirmasi pengiriman dan estimasi waktu tiba juga akan disertakan.
                    </li>
                </ul><br>

                <b>Keterlambatan Pengiriman</b>
                <ul>
                    <li>Kami berupaya memastikan semua pengiriman tepat waktu, namun keterlambatan yang disebabkan oleh faktor di luar kendali kami (seperti kondisi cuaca, masalah logistik, atau proses bea cukai) mungkin terjadi.</li>
                    <li>Jika Anda mengalami keterlambatan yang signifikan, hubungi layanan pelanggan kami untuk mendapatkan bantuan lebih lanjut.</li>
                </ul><br>

                <b>Kebijakan Penggantian Sertifikat</b>
                <ul>
                    <li>Jika sertifikat fisik rusak atau hilang dalam pengiriman, kami akan menyediakan sertifikat pengganti tanpa biaya tambahan, asalkan laporan diajukan dalam waktu 14 hari kerja setelah menerima konfirmasi pengiriman.</li>
                    <li>Permintaan penggantian harus disertai dengan bukti bahwa sertifikat belum diterima atau mengalami kerusakan selama pengiriman.</li>
                </ul><br>

                <b>Pengembalian dan Refund</b>
                <ul>
                    <li>Pengembalian dan refund tidak berlaku untuk sertifikat yang sudah diterbitkan, baik digital maupun fisik. Namun, jika terjadi kesalahan pada informasi sertifikat, kami akan memperbaikinya tanpa biaya tambahan.</li>
                    <li>Kebijakan refund untuk materi pelatihan fisik mengikuti ketentuan yang telah diatur di halaman Kebijakan Pengembalian.</li>
                </ul><br>

                <b>Pertanyaan atau Keluhan</b>
                <p>Kami dapat memperbarui kebijakan privasi ini dari waktu ke waktu. Perubahan yang signifikan akan diumumkan melalui situs web kami.
                    Hubungi Kami
                    Jika Anda memiliki pertanyaan atau kekhawatiran tentang kebijakan privasi ini, silakan hubungi kami di: info@trilogikaedutama.id atau hubungi nomor 0857-0124-6319</p>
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
