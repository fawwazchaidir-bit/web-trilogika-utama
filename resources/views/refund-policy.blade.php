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
                <h1 class="text-center">Refund Policy</h1><br><br><br>
                <b>Kebijakan Pengembalian Dana</b>
                <p>Kami berkomitmen untuk memastikan kepuasan Anda dengan produk dan layanan yang kami tawarkan. Jika Anda merasa perlu mengajukan pengembalian dana, silakan ikuti panduan kebijakan pengembalian dana kami di bawah ini:</p>
                <b>Kelayakan Pengembalian Dana</b>
                <p>Pengajuan pengembalian dana dapat dilakukan jika:</p>
                <ul>
                    <li>Produk atau layanan yang diterima rusak atau tidak sesuai dengan deskripsi.</li>
                    <li>Anda tidak mendapatkan akses ke program atau layanan digital yang telah dibeli dalam waktu yang dijanjikan.</li>
                    <li>Pelatihan atau program tidak dapat dilanjutkan karena pembatalan dari pihak kami.</li>
                </ul><br>
                <p>Pengajuan pengembalian dana harus dilakukan dalam waktu 14 hari setelah pembelian atau penerimaan produk/layanan.</p><br>

                <b>Kriteria Pengembalian Dana</b>
                <ul>
                    <li>Produk Digital: Pengembalian dana untuk produk atau layanan digital hanya akan diproses jika akses ke konten belum digunakan atau diunduh. Pengembalian dana tidak berlaku jika materi digital sudah diakses atau diunduh.</li>
                    <li>Produk Fisik: Jika Anda menerima produk fisik yang rusak atau cacat, kami akan mengganti produk atau memberikan pengembalian dana penuh setelah produk tersebut dikembalikan dalam kondisi asli.</li>
                    <li>Pelatihan dan Sertifikasi: Pengembalian dana untuk pelatihan dan program sertifikasi hanya dapat dilakukan jika Anda belum memulai pelatihan atau mengikuti sesi apa pun. Jika Anda telah mengikuti sebagian dari program, pengembalian dana parsial dapat dipertimbangkan sesuai kasus.</li>
                </ul><br>

                <b>Proses Pengajuan Pengembalian Dana</b>
                <p>Untuk mengajukan pengembalian dana, Anda harus mengirimkan permintaan melalui email ke [email] dengan menyertakan:</p>
                <ul>
                    <li>Bukti pembelian (nomor pesanan atau email konfirmasi).</li>
                    <li>Alasan pengembalian dana.</li>
                    <li>Bukti pendukung, seperti gambar produk rusak (jika berlaku).</li>
                </ul><br>
                <p>Kami akan meninjau permintaan Anda dalam waktu 5-7 hari kerja dan menginformasikan keputusan kami melalui email.</p>

                <b>Pengembalian Dana Parsial</b>
                <ul>
                    <li>Dalam beberapa kasus, pengembalian dana parsial mungkin berlaku jika Anda hanya menggunakan sebagian dari layanan atau produk.</li>
                    <li>•	Misalnya, jika Anda mendaftar untuk pelatihan dan telah mengikuti beberapa modul tetapi memutuskan untuk tidak melanjutkan, kami akan menghitung jumlah yang digunakan dan mengembalikan dana untuk modul yang belum diakses.</li>
                </ul><br>

                <b>Pengecualian Pengembalian Dana</b>
                <p>Pengembalian dana tidak berlaku jika:</p>
                <ul>
                    <li>Permintaan dilakukan lebih dari 14 hari setelah pembelian.</li>
                    <li>Produk fisik telah digunakan atau tidak dikembalikan dalam kondisi asli.</li>
                    <li>Pelatihan atau layanan digital telah digunakan atau diakses secara penuh.</li>
                    <li>Kesalahan disebabkan oleh informasi atau tindakan yang diberikan oleh peserta (misalnya, data salah pada sertifikat).</li>
                </ul><br>

                <b>Proses Pengembalian Dana</b>
                <ul>
                    <li>Jika permintaan pengembalian dana disetujui, dana akan dikembalikan ke metode pembayaran asli Anda dalam waktu 7-10 hari kerja.</li>
                    <li>Jika terjadi penundaan dalam pengembalian dana, Anda dapat menghubungi pihak penyedia pembayaran atau bank Anda untuk mendapatkan informasi lebih lanjut.</li>
                </ul><br>

                <b>Perubahan dan Pembatalan Layanan</b>
                <ul>
                    <li>Jika layanan atau produk yang Anda pesan dibatalkan oleh pihak kami, Anda akan menerima pengembalian dana penuh secara otomatis.</li>
                    <li>Jika Anda ingin membatalkan pesanan atau pendaftaran pelatihan sebelum program dimulai, pengembalian dana penuh akan diberikan.</li>
                </ul><br>

                <b>Pertanyaan atau Keluhan</b>
                <p>Kami dapat memperbarui kebijakan privasi ini dari waktu ke waktu. Perubahan yang signifikan akan diumumkan melalui situs web kami. Hubungi Kami Jika Anda memiliki pertanyaan atau kekhawatiran tentang kebijakan privasi ini, silakan hubungi kami di: info@trilogikaedutama.id atau hubungi nomor 0857-0124-6319</p>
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
