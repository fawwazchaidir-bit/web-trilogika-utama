@extends('layouts.admin.main')
@section('title', 'Modul & Fitur')
@section('content')
    {{--
        Versi fungsional: satu kartu per modul (FiturModul::DAFTAR) dengan form POST ke admin.modul.update.
        Dialog konfirmasi (modal), tata letak, dan sidebar dipoles di tahap UI. Semua nilai lewat {{ }} (di-escape).
        Variabel: $modul (kunci, label, deskripsi, aktif, diubah_at_teks, diubah_oleh, dampak[jumlah_draft]), $alasanMaks.
    --}}
    <div class="page-heading">
        <section class="section">
            <div class="card">
                <div class="card-header">
                    <h3>Modul &amp; Fitur</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <p class="text-muted mb-0">Nyalakan atau matikan fitur. Mematikan fitur tidak menghapus data dan bisa dibatalkan kapan saja.</p>
                </div>
                <div class="card-body">
                    @if (session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
                        </div>
                    @endif

                    <div class="row">
                        @foreach ($modul as $m)
                            <div class="col-md-6 mb-3">
                                <div class="card border h-100" data-modul="{{ $m['kunci'] }}" data-aktif="{{ $m['aktif'] ? '1' : '0' }}">
                                    <div class="card-body">
                                        <h5 class="card-title d-flex align-items-center justify-content-between">
                                            <span>{{ $m['label'] }}</span>
                                            @if ($m['aktif'])
                                                <span class="badge bg-success" data-status-badge>Aktif</span>
                                            @else
                                                <span class="badge bg-secondary" data-status-badge>Nonaktif</span>
                                            @endif
                                        </h5>
                                        <p class="text-muted">{{ $m['deskripsi'] }}</p>

                                        <p class="mb-3" data-status-teks>
                                            @if ($m['aktif'])
                                                Aktif
                                            @elseif ($m['diubah_at_teks'])
                                                Nonaktif sejak {{ $m['diubah_at_teks'] }} oleh {{ $m['diubah_oleh'] }}
                                            @else
                                                Nonaktif
                                            @endif
                                        </p>

                                        <form method="POST" action="{{ route('admin.modul.update', $m['kunci']) }}" data-form-modul="{{ $m['kunci'] }}">
                                            @csrf
                                            <input type="hidden" name="aktif" value="{{ $m['aktif'] ? '0' : '1' }}">

                                            @if ($m['aktif'])
                                                @if (($m['dampak']['jumlah_draft'] ?? 0) > 0)
                                                    <div class="alert alert-warning" data-dampak-draft="{{ $m['dampak']['jumlah_draft'] }}">
                                                        Ada {{ $m['dampak']['jumlah_draft'] }} draft surat belum terbit; draft tetap tersimpan
                                                        tetapi tidak bisa diterbitkan selama fitur nonaktif.
                                                    </div>
                                                @endif
                                                <label class="form-label" for="alasan-{{ $m['kunci'] }}">Alasan mematikan (wajib, maks. {{ $alasanMaks }} karakter)</label>
                                                <textarea id="alasan-{{ $m['kunci'] }}" name="alasan" class="form-control mb-3" rows="2"
                                                    maxlength="{{ $alasanMaks }}" required>{{ old('alasan') }}</textarea>
                                                <button type="submit" class="btn btn-danger">Matikan</button>
                                            @else
                                                <label class="form-label" for="alasan-{{ $m['kunci'] }}">Alasan menyalakan (opsional, maks. {{ $alasanMaks }} karakter)</label>
                                                <textarea id="alasan-{{ $m['kunci'] }}" name="alasan" class="form-control mb-3" rows="2"
                                                    maxlength="{{ $alasanMaks }}">{{ old('alasan') }}</textarea>
                                                <button type="submit" class="btn btn-success">Nyalakan</button>
                                            @endif
                                        </form>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
