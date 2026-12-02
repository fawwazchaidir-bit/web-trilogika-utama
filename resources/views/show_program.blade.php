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
                <div class="meeting-single-item">
                    @if (!$program->image)
                    <img src="{{asset('image/img_default.jpg')}}" class="img-fluid" alt="Default Image">
                    @else
                    <div class="d-flex justify-content-center">
                        <img src="{{asset('image/program/' . $program->image)}}" class="img-fluid" style="width: 70vh"
                            alt="Program Image">
                    </div>
                    @endif
                    <div class="text-center">
                        <h4 class="fs-2" style="margin-top:90px;">{{$program->title}}</h4>
                        <p class="text-secondary">By: Admin |
                            {{Carbon\Carbon::parse($program->created_at)->locale('id')->isoFormat('DD MMMM YYYY')}}
                        </p>
                    </div>
                </div>
                <div class="d-flex justify-content-center">
                    @if ($program->start_date > Carbon\Carbon::now()->isoFormat('YYYY-MM-DD'))
                    <a href="javascript:void(0)" onclick="btnNotOpen()"> <button class="btn-daftar text-uppercase" id="btn1">Daftar Sekarang <span>(Register Now)</span></button></a>
                    @elseif ($program->end_date < Carbon\Carbon::now()->isoFormat('YYYY-MM-DD'))
                        <a href="javascript:void(0)" onclick="btnClose()"> <button class="btn-daftar text-uppercase" id="btn1">Daftar Sekarang <span>(Register Now)</span></button></a>
                        @else
                        @if ($program->status == 'active')
                        <a href="{{route('mendaftar.program', $program->link)}}"> <button class="btn-daftar text-uppercase" id="btn1"><h5>Daftar Sekarang </h5><span><i><span>(Register Now)</span></i></span></button> </a>
                        @else
                        <a href="javascript:void(0)" onclick="btnClose()"> <button class="btn-daftar text-uppercase" id="btn1">Daftar Sekarang <span>(Register Now)</span></button> </a>
                        @endif
                        @endif
                </div>
                <div class="col-lg-3 mt-5 mb-2 ms-4 float-md-end">
                    <h4 class="d-flex justify-content-center mb-3">Program Lainya</h4>
                    <hr>
                    {{-- @foreach ($related as $relate) --}}
                    <div class="card mt-2" style="border: none;">
                        <div class="row g-0">
                            <div class="col-md-12">
                                <div class="card-body">
                                    {{-- <a class="text-dark" href="{{route('article.slug',$relate->slug)}}"> --}}
                                    <h6 class="card-title">{{$program->title}}</h6>
                                    </a>
                                    <p class="card-text"></p>
                                    <p class="card-text"><small class="text-body-secondary">
                                            <i class="far fa-clock"></i>
                                            {{$program->created_at->diffForHumans()}}</small></p>
                                </div>
                            </div>
                        </div>
                        <hr>
                    </div>
                    {{-- @endforeach --}}
                </div>
                <p class="description mb-5">
                    {!!$program->content!!}
                </p>
                <div class="d-flex justify-content-center">
                    @if ($program->start_date > Carbon\Carbon::now()->isoFormat('YYYY-MM-DD'))
                    <a href="javascript:void(0)" onclick="btnNotOpen()"> <button class="btn-daftar text-uppercase" id="btn1">
                            <h5>Daftar Sekarang <span>(Register Now)</span></h5>
                        </button></a>
                    @elseif ($program->end_date < Carbon\Carbon::now()->isoFormat('YYYY-MM-DD'))
                        <a href="javascript:void(0)" onclick="btnClose()"> <button class="btn-daftar text-uppercase" id="btn1">
                                <h5>Daftar Sekarang</h5><span>(Register Now)</span>
                            </button></a>
                        @else
                        @if ($program->status == 'active')
                        <a href="{{route('mendaftar.program', $program->link)}}"> <button class="btn-daftar text-uppercase" id="btn1">
                                <h5>Daftar Sekarang</h5><span>(Register Now)</span>
                            </button> </a>
                        @else
                        <a href="javascript:void(0)" onclick="btnClose()"> <button class="btn-daftar text-uppercase" id="btn1">
                                <h5>Daftar Sekarang</h5><span>(Register Now)</span>
                            </button> </a>
                        @endif
                        @endif
                </div>
                <div class="d-flex justify-content-center align-items-center mt-5">
                    <div class="col-lg-10 mt-2">
                        <div class="d-flex justify-content-center">
                            <div class="card rounded-4 bg-white">
                                <div class="card-body">
                                    <h3 class="card-title text-center">Rundown</h3>
                                    <img src="{{asset('image/program/' . $program->rundown)}}" alt="Rundown" class="img-fluid">
                                    <table>
                                        <tbody>

                                        </tbody>
                                        <tfoot>

                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
@endsection
@section('script')
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/sharer.js@latest/sharer.min.js"></script>
<script>
    function btnClose() {
        Swal.fire({
            title: 'Maaf',
            text: 'Pendaftaran program ini sudah ditutup!',
            icon: 'warning',
            confirmButtonText: 'Back',
            buttonSytling: false,
        })

    }

    function btnNotOpen() {
        Swal.fire({
            title: 'Maaf',
            text: 'Pendaftaran program ini belum dibuka!',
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

    function copyURL(icon) {
        var currentURL = window.location.href;

        var tempInput = document.createElement("input");
        tempInput.value = currentURL;
        document.body.appendChild(tempInput);
        tempInput.select();
        document.execCommand("copy");
        document.body.removeChild(tempInput);

        console.log("URL copied: " + currentURL)
        icon.classList.add('text-secondary');
    }
</script>
@endsection
