@extends('layouts.admin.main')
@section('content')
<h1>ini halaman apl o1</h1>
<div class="row">
    <div class="col-6 col-lg-3 col-md-6">
        <a href="{{ route('form.app') }}">
            <div class="card">
                <div class="card-body px-4 py-4-5">
                    <div class="row">
                        <div class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                            <span class="btn btn-lg icon mb-2 text-white" style="background-color: var(--bs-purple)"><i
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
                        <div class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                            <span class="btn btn-lg icon btn-success mb-2"><i class="bi bi-pc-display"></i></span>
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
                        <div class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                            <span class="btn btn-lg icon btn-warning mb-2"><i class="bi bi-folder"></i></span>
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
    <!-- <div class="col-6 col-lg-3 col-md-6">
        <a href="#">
            <div class="card">
                <div class="card-body px-4 py-4-5">
                    <div class="row">
                        <div class="col-md-4 col-lg-12 col-xl-12 col-xxl-5 d-flex justify-content-start ">
                            <span class="btn btn-lg icon btn-success mb-2"><i class="bi bi-pc-display"></i></span>
                        </div>
                        <div class="col-md-8 col-lg-12 col-xl-12 col-xxl-7">
                            <h6 class="font-extrabold mb-0">CBT</h6>
                            <h6 class="text-muted font-semibold">Computer Base Test</h6>
                        </div>
                    </div>
                </div>
            </div>
        </a>
    </div> -->
</div>
@endSection