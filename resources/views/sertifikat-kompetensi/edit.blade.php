@extends('layouts.admin.main')

@section('title', 'Edit Sertifikat')

@section('content')
<div class="page-heading">
    <div class="page-title">
        <div class="row">
            <div class="col-12 col-md-6 order-md-1 order-last">
                <h3>Edit Sertifikat Kompetensi</h3>
                <p class="text-subtitle text-muted">Ubah data sertifikat kompetensi</p>
            </div>
        </div>
    </div>

    <section class="section">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title">Form Edit Sertifikat</h5>
            </div>
            <div class="card-body">
                @if(session('error'))
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        {{ session('error') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                @endif

                <form action="{{ route('admin.sertifikat-kompetensi.update', $esertif->id) }}" method="POST">
                    @csrf
                    @method('PUT')

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="peserta_id">Peserta <span class="text-danger">*</span></label>
                                <select name="peserta_id" id="peserta_id"
                                        class="form-select @error('peserta_id') is-invalid @enderror"
                                        required>
                                    <option value="">-- Pilih Peserta --</option>
                                    @foreach($pesertas as $peserta)
                                        <option value="{{ $peserta->id }}"
                                                {{ old('peserta_id', $esertif->peserta_id) == $peserta->id ? 'selected' : '' }}>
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
                                        class="form-select @error('program_id') is-invalid @enderror"
                                        required>
                                    <option value="">-- Pilih Program --</option>
                                    @foreach($programs as $program)
                                        <option value="{{ $program->id }}"
                                                {{ old('program_id', $esertif->program_id) == $program->id ? 'selected' : '' }}>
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
                                        class="form-select @error('schema_id') is-invalid @enderror"
                                        required>
                                    <option value="">-- Pilih Schema --</option>
                                    @foreach($schemas as $schema)
                                        <option value="{{ $schema->id }}"
                                                {{ old('schema_id', $esertif->schema_id) == $schema->id ? 'selected' : '' }}>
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
                                <label for="tanggal_terbit">Tanggal Terbit <span class="text-danger">*</span></label>
                                <input type="date"
                                       name="tanggal_terbit"
                                       id="tanggal_terbit"
                                       class="form-control @error('tanggal_terbit') is-invalid @enderror"
                                       value="{{ old('tanggal_terbit', $esertif->tanggal_terbit?->format('Y-m-d')) }}"
                                       required>
                                @error('tanggal_terbit')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="predikat">Predikat <span class="text-danger">*</span></label>
                                <select name="predikat" id="predikat" class="form-select @error('predikat') is-invalid @enderror" required>
                                    <option value="">-- Pilih Predikat --</option>
                                    <option value="KOMPETEN" data-en="COMPETENT" {{ old('predikat', $esertif->predikat ?? '') == 'KOMPETEN' ? 'selected' : '' }}>KOMPETEN</option>
                                    <option value="BELUM KOMPETEN" data-en="NOT YET COMPETENT" {{ old('predikat', $esertif->predikat ?? '') == 'BELUM KOMPETEN' ? 'selected' : '' }}>BELUM KOMPETEN</option>
                                </select>
                                @error('predikat')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                         <div class="col-md-6">
                            <div class="form-group">
                                <label for="predikat_en">Predikat (English)</label>
                                <input type="text" name="predikat_en" id="predikat_en" class="form-control" readonly value="{{ old('predikat_en', $esertif->predikat_en ?? '') }}">
                            </div>
                        </div>
                    </div>

                    <div class="alert alert-warning">
                        <i class="bi bi-exclamation-triangle"></i>
                        <strong>Perhatian:</strong> Nomor sertifikat, UUID, dan QR Code tidak dapat diubah.
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>No. Sertifikat</label>
                                <input type="text" class="form-control" value="{{ $esertif->no_sertifikat }}" readonly>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>UUID</label>
                                <input type="text" class="form-control" value="{{ $esertif->uuid }}" readonly>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-save"></i> Update Sertifikat
                        </button>
                        <a href="{{ route('admin.sertifikat-kompetensi.show', $esertif->id) }}" class="btn btn-secondary">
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
    document.getElementById('predikat').addEventListener('change', function() {
        const selectedOption = this.options[this.selectedIndex];
        const predikatEn = selectedOption.getAttribute('data-en');
        document.getElementById('predikat_en').value = predikatEn || '';
    });
</script>
@endsection
@endsection
