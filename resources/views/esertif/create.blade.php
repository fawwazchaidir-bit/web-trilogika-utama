@extends('layouts.admin.main')

@section('title', 'Buat Sertifikat')

@section('content')
    <div class="page-heading">
        <div class="page-title">
            <div class="row">
                <div class="col-12 col-md-6 order-md-1 order-last">
                    <h3>Buat Sertifikat</h3>
                    <p class="text-subtitle text-muted">Tambah sertifikat baru untuk peserta</p>
                </div>
            </div>
        </div>

        <section class="section">
            <div class="card">
                <div class="card-header">
                    <h5 class="card-title">Form Sertifikat</h5>
                </div>
                <div class="card-body">
                    @if(session('error'))
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            {{ session('error') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    <form action="{{ route('admin.esertif.store') }}" method="POST">
                        @csrf

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="peserta_id">Peserta <span class="text-danger">*</span></label>
                                    <select name="peserta_id" id="peserta_id"
                                        class="form-select @error('peserta_id') is-invalid @enderror" required>
                                        <option value="">-- Pilih Peserta --</option>
                                        @foreach($pesertas as $peserta)
                                            <option value="{{ $peserta->id }}" {{ old('peserta_id') == $peserta->id ? 'selected' : '' }}>
                                                {{ $peserta->nama }} ({{ $peserta->nik }})
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('peserta_id')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="program_id">Program <span class="text-danger">*</span></label>
                                    <select name="program_id" id="program_id"
                                        class="form-select @error('program_id') is-invalid @enderror" required>
                                        <option value="">-- Pilih Program --</option>
                                        @foreach($programs as $program)
                                            <option value="{{ $program->id }}" {{ old('program_id') == $program->id ? 'selected' : '' }}>
                                                {{ $program->title }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('program_id')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="schema_id">Schema <span class="text-danger">*</span></label>
                                    <select name="schema_id" id="schema_id"
                                        class="form-select @error('schema_id') is-invalid @enderror" required>
                                        <option value="">-- Pilih Schema --</option>
                                        @foreach($schemas as $schema)
                                            <option value="{{ $schema->id }}" {{ old('schema_id') == $schema->id ? 'selected' : '' }}>
                                                {{ $schema->judul }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('schema_id')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="tanggal_terbit">Tanggal Terbit</label>
                                    <input type="date" name="tanggal_terbit" id="tanggal_terbit"
                                        class="form-control @error('tanggal_terbit') is-invalid @enderror"
                                        value="{{ old('tanggal_terbit', date('Y-m-d')) }}">
                                    @error('tanggal_terbit')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                    <small class="text-muted">Kosongkan untuk menggunakan tanggal hari ini</small>
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="predikat">Predikat <span class="text-danger">*</span></label>
                                    <select name="predikat" id="predikat"
                                        class="form-select @error('predikat') is-invalid @enderror" required>
                                        <option value="">-- Pilih Predikat --</option>
                                        <option value="KOMPETEN" data-en="COMPETENT" {{ old('predikat') == 'KOMPETEN' ? 'selected' : '' }}>KOMPETEN</option>
                                        <option value="SANGAT BAIK" data-en="EXCELLENT" {{ old('predikat') == 'SANGAT BAIK' ? 'selected' : '' }}>SANGAT BAIK</option>
                                        <option value="BAIK" data-en="GOOD" {{ old('predikat') == 'BAIK' ? 'selected' : '' }}>BAIK</option>
                                        <option value="CUKUP" data-en="SUFFICIENT" {{ old('predikat') == 'CUKUP' ? 'selected' : '' }}>CUKUP</option>
                                    </select>
                                    @error('predikat')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="predikat_en">Predikat (English) <span class="text-danger">*</span></label>
                                    <input type="text" name="predikat_en" id="predikat_en"
                                        class="form-control @error('predikat_en') is-invalid @enderror"
                                        value="{{ old('predikat_en') }}" readonly required>
                                    @error('predikat_en')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                        </div>

                        <div class="alert alert-info">
                            <i class="bi bi-info-circle"></i>
                            <strong>Info:</strong> Nomor sertifikat, UUID, dan QR Code akan dibuat otomatis oleh sistem.
                        </div>

                        <div class="form-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-save"></i> Buat Sertifikat
                            </button>
                            <a href="{{ route('admin.esertif.index') }}" class="btn btn-secondary">
                                <i class="bi bi-arrow-left"></i> Kembali
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </section>
    </div>

    @section('script')
        <script>
            document.getElementById('predikat').addEventListener('change', function () {
                const selectedOption = this.options[this.selectedIndex];
                const predikatEn = selectedOption.getAttribute('data-en');
                document.getElementById('predikat_en').value = predikatEn || '';
            });
        </script>
    @endsection
@endsection