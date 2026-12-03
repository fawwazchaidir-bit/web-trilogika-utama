@extends('layouts.admin.main')

@section('title', 'Detail Sertifikat')

@section('content')
<div class="page-heading">
    <div class="page-title">
        <div class="row">
            <div class="col-12 col-md-6 order-md-1 order-last">
                <h3>Detail Sertifikat</h3>
                <p class="text-subtitle text-muted">Informasi lengkap sertifikat</p>
            </div>
        </div>
    </div>

    <section class="section">
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="card-title">{{ $sertifikat->no_sertifikat }}</h5>
                    <div>
                            @if($sertifikat->status == 'published')
                                <a href="{{ route('admin.esertif.preview', $sertifikat->id) }}"
                                   class="btn btn-success"
                                   target="_blank">
                                    <i class="bi bi-file-earmark-text"></i> Preview
                                </a>
                                <a href="{{ route('admin.esertif.download', $sertifikat->id) }}"
                                   class="btn btn-primary">
                                    <i class="bi bi-download"></i> Download PDF
                                </a>
                            @else
                                <button class="btn btn-secondary" disabled>Draft (Belum Published)</button>
                            @endif
                        {{-- Sertifikat terbit hanya boleh diubah super-admin (selain itu 403). --}}
                        @if($sertifikat->status != 'published' || auth()->user()->hasRole('super-admin'))
                            <a href="{{ route('admin.esertif.edit', $sertifikat->id) }}"
                               class="btn btn-warning">
                                <i class="bi bi-pencil"></i> Edit
                            </a>
                        @endif
                    </div>
                </div>
            </div>
            <div class="card-body">
                @if(session('success'))
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        {{ session('success') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif

                <div class="row">
                    <div class="col-md-8">
                        <h6 class="text-muted mb-3">Informasi Sertifikat</h6>

                        <table class="table table-borderless">
                            <tr>
                                <td width="200"><strong>No. Sertifikat</strong></td>
                                <td>: {{ $sertifikat->no_sertifikat ?? '(Belum ada)' }}</td>
                            </tr>
                            <tr>
                                <td><strong>UUID</strong></td>
                                <td>: <code>{{ $sertifikat->uuid ?? '-' }}</code></td>
                            </tr>
                            <tr>
                                <td><strong>Tanggal Terbit</strong></td>
                                <td>: {{ $sertifikat->tanggal_terbit?->format('d F Y') ?? '-' }}</td>
                            </tr>
                            <tr>
                                <td><strong>Status</strong></td>
                                <td>: 
                                    @if($sertifikat->status == 'draft')
                                        <span class="badge bg-warning">Draft</span>
                                    @else
                                        <span class="badge bg-success">Valid</span>
                                    @endif
                                </td>
                            </tr>
                        </table>

                        <h6 class="text-muted mb-3 mt-4">Data Peserta</h6>

                        <table class="table table-borderless">
                            <tr>
                                <td width="200"><strong>Nama Lengkap</strong></td>
                                <td>: {{ $peserta->nama }}</td>
                            </tr>
                            <tr>
                                <td><strong>NIK</strong></td>
                                <td>: {{ $peserta->nik }}</td>
                            </tr>
                            <tr>
                                <td><strong>Email</strong></td>
                                <td>: {{ $peserta->email }}</td>
                            </tr>
                            <tr>
                                <td><strong>Telepon</strong></td>
                                <td>: {{ $peserta->telepon }}</td>
                            </tr>
                        </table>

                        <h6 class="text-muted mb-3 mt-4">Informasi Program</h6>

                        <table class="table table-borderless">
                            <tr>
                                <td width="200"><strong>Program</strong></td>
                                <td>: {{ $program->title }}</td>
                            </tr>
                            <tr>
                                <td><strong>Schema</strong></td>
                                <td>: {{ $schema->judul }}</td>
                            </tr>
                            <tr>
                                <td><strong>Jumlah Unit</strong></td>
                                <td>: {{ $unit_kompetensis->count() }} Unit Kompetensi</td>
                            </tr>
                            <tr>
                                <td><strong>Total JPL</strong></td>
                                <td>: {{ $total_jpl }} JPL</td>
                            </tr>
                        </table>

                        <h6 class="text-muted mb-3 mt-4">Unit Kompetensi</h6>

                        <div class="table-responsive">
                            <table class="table table-sm table-bordered">
                                <thead>
                                    <tr>
                                        <th>No</th>
                                        <th>Kode Unit</th>
                                        <th>Judul Unit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($unit_kompetensis as $index => $unit)
                                        <tr>
                                            <td>{{ $index + 1 }}</td>
                                            <td>{{ $unit->kode }}</td>
                                            <td>{{ $unit->judul }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <h6 class="text-muted mb-3">QR Code Validasi</h6>

                        @if($sertifikat->status == 'published' && $sertifikat->qr_code_path)
                            <div class="text-center">
                                <img src="{{ $qr_code_url }}"
                                     alt="QR Code"
                                     class="img-fluid border rounded p-2"
                                     style="max-width: 250px;">

                                <div class="mt-3">
                                    <small class="text-muted d-block mb-2">URL Validasi:</small>
                                    <a href="{{ $validation_url }}"
                                       target="_blank"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-link-45deg"></i> Buka Link Validasi
                                    </a>
                                </div>
                            </div>

                            <div class="alert alert-info mt-4">
                                <small>
                                    <i class="bi bi-info-circle"></i>
                                    Scan QR code ini untuk memvalidasi keaslian sertifikat.
                                </small>
                            </div>
                        @else
                            <div class="alert alert-secondary text-center">
                                <i class="bi bi-exclamation-circle d-block fs-1 mb-2"></i>
                                QR Code belum tersedia.<br>
                                Sertifikat masih dalam status <strong>Draft</strong>.
                            </div>
                        @endif
                    </div>
                </div>

                <div class="mt-4">
                    <a href="{{ route('admin.esertif.index') }}" class="btn btn-secondary">
                        <i class="bi bi-arrow-left"></i> Kembali
                    </a>
                </div>
            </div>
        </div>
    </section>
</div>
@endsection
