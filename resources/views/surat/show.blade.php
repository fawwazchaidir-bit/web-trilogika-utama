@extends('layouts.admin.main')

@section('title', 'Detail Surat')

@section('content')
@push('css')
    <style>
        .surat-body-content ul {
            list-style-type: disc;
            padding-left: 2rem;
            margin-bottom: 1rem;
        }
        .surat-body-content ol {
            list-style-type: decimal;
            padding-left: 2rem;
            margin-bottom: 1rem;
        }
        .surat-body-content p {
            margin-bottom: 0.5rem;
        }
    </style>
@endpush

    <div class="page-heading">
        <section class="section">
            <div class="card">
                <div class="card-header">
                    <h3>Detail Surat</h3>
                    <hr style="border: 2px solid #94bde9;">
                </div>
                <div class="card-body">
                    @include('surat.partials.banner-arsip')

                    @if(session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    @if(session('error'))
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            {{ session('error') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    <div class="row mb-4">
                        <div class="col-md-6">
                            <table class="table table-borderless text-sm">
                                <tr>
                                    <th width="150">Nomor Surat</th>
                                    <td>: {{ $surat->nomor_surat ?? 'Belum digenerate (Draft)' }}</td>
                                </tr>
                                <tr>
                                    <th>Tipe</th>
                                    <td>:
                                        @if($surat->tipe == 'external')
                                            <span class="badge bg-primary">External</span>
                                        @else
                                            <span class="badge bg-secondary">Internal</span>
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <th>Perihal</th>
                                    <td>: {{ $surat->perihal }}</td>
                                </tr>
                                <tr>
                                    <th>Lampiran</th>
                                    <td>: {{ $surat->lampiran ?? '-' }}</td>
                                </tr>
                                <tr>
                                    <th>Tanggal Surat</th>
                                    <td>: {{ $surat->tanggal_surat->format('d F Y') }}</td>
                                </tr>
                                <tr>
                                    <th>Status</th>
                                    <td>:
                                        @if($surat->status == 'draft')
                                            <span class="badge bg-warning">Draft</span>
                                        @else
                                            <span class="badge bg-success">Published</span>
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <table class="table table-borderless text-sm">
                                <tr>
                                    <th width="150">Kepada</th>
                                    <td>: {{ $surat->tujuan_nama }}</td>
                                </tr>
                                <tr>
                                    <th>Perusahaan</th>
                                    <td>: {{ $surat->tujuan_perusahaan ?? '-' }}</td>
                                </tr>
                                <tr>
                                    <th>Tempat</th>
                                    <td>: {{ $surat->tujuan_tempat ?? '-' }}</td>
                                </tr>
                                <tr>
                                    <th>Penandatangan</th>
                                    <td>: {{ $surat->penandatangan_nama }}</td>
                                </tr>
                                <tr>
                                    <th>Jabatan</th>
                                    <td>: {{ $surat->penandatangan_jabatan }}</td>
                                </tr>
                                <tr>
                                    <th>Dibuat oleh</th>
                                    <td>: {{ $surat->creator->name ?? '-' }}</td>
                                </tr>
                            </table>
                        </div>
                    </div>

                    <hr>
                    <h5>Isi Surat</h5>
                    <div class="p-3 bg-light rounded text-sm surat-body-content">
                        {!! $surat->isi_surat !!}
                    </div>

                    @if($surat->isPublished() && $qrCodeBase64)
                        <hr>
                        <h5>QR Code Verifikasi</h5>
                        <div class="text-center text-sm">
                            <img src="{{ $qrCodeBase64 }}" alt="QR Code" style="max-width: 100px;">
                            <p class="text-muted mt-2">
                                Scan QR code untuk verifikasi keaslian surat<br>
                                <a href="{{ route('surat.verify', $surat->uuid) }}" target="_blank">
                                    {{ route('surat.verify', $surat->uuid) }}
                                </a>
                            </p>
                        </div>
                    @endif

                    <hr>
                    <div class="d-flex justify-content-between">
                        <a href="{{ route('admin.surat.index') }}" class="btn btn-secondary">
                            <i class="bi bi-arrow-left"></i> Kembali
                        </a>
                        <div>
                            <a href="{{ route('admin.surat.download', $surat->id) }}" class="btn btn-primary" target="_blank">
                                <i class="bi bi-file-earmark-text"></i> Preview
                            </a>
                            @if($surat->isPublished() || ($modeArsip ?? false))
                                {{-- Terbit, atau mode arsip (fitur Surat nonaktif, baca-saja): tidak ada tombol Publish. --}}
                                <!-- <a href="{{ route('admin.surat.download', $surat->id) }}" class="btn btn-primary">
                                            <i class="bi bi-file-earmark-text"></i> Preview
                                        </a> -->
                            @else
                                @role('super-admin')
                                <form action="{{ route('admin.surat.publish', $surat->id) }}" method="POST" class="d-inline"
                                    onsubmit="return confirm('Yakin ingin menerbitkan surat ini?')">
                                    @csrf
                                    <button type="submit" class="btn btn-success">
                                        <i class="bi bi-check-circle"></i> Publish Surat
                                    </button>
                                </form>
                                @endrole
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection