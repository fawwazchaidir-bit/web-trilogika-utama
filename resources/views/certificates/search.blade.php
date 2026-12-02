<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cari Sertifikat - Trilogika Edutama</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 50px 0;
        }
        .search-card {
            background: white;
            border-radius: 15px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.1);
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-10">
                <div class="search-card p-5">
                    <div class="text-center mb-4">
                        <h2 class="fw-bold">Cari E-Sertifikat</h2>
                        <p class="text-muted">Masukkan informasi untuk mencari sertifikat Anda</p>
                    </div>

                    <form action="{{ route('sertifikat.search') }}" method="GET">
                        <input type="hidden" name="search" value="1">

                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <label for="no_sertifikat" class="form-label">No. Sertifikat</label>
                                <input type="text"
                                       name="no_sertifikat"
                                       id="no_sertifikat"
                                       class="form-control"
                                       placeholder="SERTIF-2025-00001"
                                       value="{{ request('no_sertifikat') }}">
                            </div>
                            <div class="col-md-4">
                                <label for="nama_peserta" class="form-label">Nama Peserta</label>
                                <input type="text"
                                       name="nama_peserta"
                                       id="nama_peserta"
                                       class="form-control"
                                       placeholder="Nama lengkap"
                                       value="{{ request('nama_peserta') }}">
                            </div>
                            <div class="col-md-4">
                                <label for="nik" class="form-label">NIK</label>
                                <input type="text"
                                       name="nik"
                                       id="nik"
                                       class="form-control"
                                       placeholder="16 digit NIK"
                                       value="{{ request('nik') }}">
                            </div>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary btn-lg">
                                <i class="bi bi-search"></i> Cari Sertifikat
                            </button>
                        </div>
                    </form>

                    @if($sertifikats !== null)
                        <hr class="my-5">

                        <h5 class="mb-3">Hasil Pencarian</h5>

                        @if($sertifikats->count() > 0)
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>No. Sertifikat</th>
                                            <th>Nama Peserta</th>
                                            <th>Program</th>
                                            <th>Tanggal Terbit</th>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($sertifikats as $sertifikat)
                                            <tr>
                                                <td><strong>{{ $sertifikat->no_sertifikat }}</strong></td>
                                                <td>{{ $sertifikat->peserta->nama }}</td>
                                                <td>{{ $sertifikat->program->title ?? ($sertifikat->program->nama ?? '-') }}</td>
                                                <td>{{ $sertifikat->tanggal_terbit->format('d/m/Y') }}</td>
                                                <td>
                                                    <a href="{{ route('sertifikat.validasi', $sertifikat->uuid) }}"
                                                       class="btn btn-sm btn-primary"
                                                       target="_blank">
                                                        <i class="bi bi-eye"></i> Lihat Detail
                                                    </a>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            <div class="mt-3">
                                {{ $sertifikats->appends(request()->query())->links() }}
                            </div>
                        @else
                            <div class="alert alert-warning">
                                <i class="bi bi-exclamation-triangle"></i>
                                Tidak ada sertifikat yang ditemukan dengan kriteria pencarian tersebut.
                            </div>
                        @endif
                    @endif

                    <div class="text-center mt-4">
                        <a href="{{ route('sertifikat.scanner') }}" class="btn btn-outline-primary">
                            <i class="bi bi-qr-code-scan"></i> Scan QR Code
                        </a>
                    </div>
                </div>

                <div class="text-center mt-4">
                    <p class="text-white">
                        <small>&copy; {{ date('Y') }} Trilogika Edutama. All rights reserved.</small>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
