<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Validasi Sertifikat - Trilogika Edutama</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 50px 0;
        }
        .validation-card {
            background: white;
            border-radius: 15px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.1);
        }
        .status-badge {
            font-size: 1.5rem;
            padding: 15px 30px;
            border-radius: 50px;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="validation-card p-5">
                    <div class="text-center mb-4">
                        <h2 class="fw-bold">Validasi E-Sertifikat</h2>
                        <p class="text-muted">Trilogika Edutama</p>
                    </div>

                    @if($valid)
                        <div class="text-center mb-4">
                            <span class="status-badge badge bg-success">
                                <i class="bi bi-check-circle"></i> Sertifikat Valid
                            </span>
                            <p class="text-success mt-3">{{ $message }}</p>
                        </div>

                        <div class="row">
                            <div class="col-md-8">
                                <h5 class="mb-3">Informasi Sertifikat</h5>

                                <table class="table table-borderless">
                                    <tr>
                                        <td width="180"><strong>No. Sertifikat</strong></td>
                                        <td>: {{ $sertifikat->no_sertifikat }}</td>
                                    </tr>
                                    <tr>
                                        <td><strong>Nama Peserta</strong></td>
                                        <td>: {{ $peserta->nama }}</td>
                                    </tr>
                                    <tr>
                                        <td><strong>NIK</strong></td>
                                        <td>: {{ \App\Support\NikSamar::samarkan($peserta->nik) }}</td>
                                    </tr>
                                    <tr>
                                        <td><strong>Program</strong></td>
                                        <td>: {{ $program->title ?? ($program->nama ?? '-') }}</td>
                                    </tr>
                                    <tr>
                                        <td><strong>Schema Sertifikasi</strong></td>
                                        <td>: {{ $schema->judul ?? ($schema->nama ?? '-') }}</td>
                                    </tr>
                                    <tr>
                                        <td><strong>Tanggal Terbit</strong></td>
                                        <td>: {{ $sertifikat->tanggal_terbit->format('d F Y') }}</td>
                                    </tr>
                                    <tr>
                                        <td><strong>Status</strong></td>
                                        <td>: <span class="badge bg-success">{{ $hasil }}</span></td>
                                    </tr>
                                </table>

                                <h6 class="mt-4 mb-3">Unit Kompetensi ({{ $unit_kompetensis->count() }} Unit)</h6>
                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered">
                                        <thead class="table-light">
                                            <tr>
                                                <th width="50">No</th>
                                                <th>Kode Unit</th>
                                                <th>Judul Unit</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($unit_kompetensis as $index => $unit)
                                                <tr>
                                                    <td>{{ $index + 1 }}</td>
                                                    <td><small>{{ $unit->kode }}</small></td>
                                                    <td><small>{{ $unit->judul }}</small></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="col-md-4">
                                <div class="text-center">
                                    <img src="{{ $qr_code_url }}"
                                         alt="QR Code"
                                         class="img-fluid border rounded p-2"
                                         style="max-width: 200px;">
                                </div>
                            </div>
                        </div>

                        <div class="alert alert-info mt-4">
                            <i class="bi bi-info-circle"></i>
                            Sertifikat ini telah diverifikasi dan terdaftar dalam sistem Trilogika Edutama.
                        </div>
                    @else
                        <div class="text-center mb-4">
                            <span class="status-badge badge bg-danger">
                                <i class="bi bi-x-circle"></i> Sertifikat Tidak Valid
                            </span>
                            <p class="text-danger mt-3">{{ $message }}</p>
                        </div>

                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle"></i>
                            <strong>Perhatian:</strong> Sertifikat dengan kode QR ini tidak ditemukan dalam database kami.
                            Pastikan QR code yang Anda scan adalah QR code asli dari Trilogika Edutama.
                        </div>
                    @endif

                    <div class="text-center mt-4">
                        <a href="{{ route('sertifikat.search') }}" class="btn btn-primary">
                            <i class="bi bi-search"></i> Cari Sertifikat Lain
                        </a>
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
