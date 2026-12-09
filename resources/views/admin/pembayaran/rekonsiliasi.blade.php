{{--
    Halaman "Perlu Rekonsiliasi" (super-admin). Variabel: $daftar (paginator PembayaranPesanan; relasi pesanan dan program
    sudah di-eager-load). Semua nilai dari database di-escape ({{ }}). Tombol hanya kenyamanan: hak akses dijaga middleware
    route dan Form Request, dan seluruh penulisan lewat PembayaranService.
--}}
@extends('layouts.admin.main')
@section('content')
    @php
        $rp = fn ($nilai) => \App\Support\Rupiah::format($nilai);
        $hariIni = now()->toDateString();
    @endphp
    <div class="row justify-content-center">
        <div class="col-md-12">
            @include('pesan_program.partials.flash-pembayaran', ['denganSukses' => true])
            @include('pesan_program.partials.error-pembayaran', ['kunci' => ['pembayaran', 'pesanan']])

            <div class="card">
                <div class="card-header">
                    <h3>Perlu Rekonsiliasi</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <p class="text-muted mb-0">
                        Pembayaran hasil backfill yang nominal atau tanggalnya tidak bisa dipastikan dari data lama
                        (misalnya pesanan yang dulu DP lalu diubah menjadi Full: tanggal pelunasan hanya diperkirakan dari
                        tanggal pesanan terakhir diubah). Periksa tiap baris: pilih <strong>Konfirmasi</strong> bila tanggal
                        dan nominalnya sudah benar, atau <strong>Ubah tanggal/nominal</strong> beserta alasannya. Mengubah
                        tanggal memindahkan omzet ke bulan yang benar. Semua tindakan tercatat di Log Aktivitas.
                    </p>
                </div>
                <div class="card-body">
                    @if ($daftar->total() === 0)
                        <div class="alert alert-success mb-0" role="status" data-rekonsiliasi-kosong>
                            <i class="bi bi-check-circle me-1"></i>
                            Tidak ada pembayaran yang perlu direkonsiliasi. Backfill tuntas.
                        </div>
                    @else
                        <p class="mb-3">
                            Menunggu rekonsiliasi: <strong data-total-rekonsiliasi="{{ $daftar->total() }}">{{ $daftar->total() }}</strong> pembayaran.
                        </p>

                        <div class="table-responsive">
                            <table class="table align-middle" data-daftar-rekonsiliasi>
                                <thead>
                                    <tr>
                                        <th>Pesanan</th>
                                        <th>Jenis</th>
                                        <th class="text-end">Nominal</th>
                                        <th>Tanggal bayar</th>
                                        <th>Catatan backfill</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($daftar as $baris)
                                        @php
                                            $pesanan = $baris->pesanan;
                                            $dihapus = $pesanan?->trashed() ?? false;
                                            // Baris yang barusan gagal divalidasi dibuka lagi dengan isian dan pesan kesalahannya
                                            $buka = (string) old('_baris') === (string) $baris->id;
                                            $galat = fn (string $kolom) => $buka ? $errors->first($kolom) : '';
                                            $awalan = 'koreksi-'.$baris->id;
                                        @endphp
                                        <tr data-rekonsiliasi-id="{{ $baris->id }}">
                                            <td>
                                                @if ($pesanan && ! $dihapus)
                                                    <a href="{{ route('admin.pesan-program.show', $pesanan) }}">{{ $pesanan->order_id }}</a>
                                                @else
                                                    {{ $pesanan?->order_id ?? '-' }}
                                                @endif
                                                <div>{{ $pesanan?->nama ?? '-' }}</div>
                                                <div class="small text-muted">
                                                    {{ $pesanan?->program?->title ?? '-' }}
                                                    @if ($dihapus)
                                                        <span class="badge bg-secondary">pesanan dihapus</span>
                                                    @endif
                                                </div>
                                            </td>
                                            <td>{{ $baris->labelJenis() }}</td>
                                            <td class="text-end {{ $baris->isRefund() ? 'text-danger' : '' }}">
                                                {{ $baris->isRefund() ? '- ' : '' }}{{ $rp($baris->nominal) }}
                                            </td>
                                            <td>{{ $baris->dibayar_at?->translatedFormat('d M Y') }}</td>
                                            <td class="small text-muted">{{ $baris->catatan ?: '-' }}</td>
                                            <td class="text-end text-nowrap">
                                                <form method="POST" class="d-inline"
                                                    action="{{ route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris) }}">
                                                    @csrf
                                                    <button type="submit" class="btn btn-success btn-sm">Konfirmasi</button>
                                                </form>
                                                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="collapse"
                                                    data-bs-target="#{{ $awalan }}" aria-expanded="{{ $buka ? 'true' : 'false' }}"
                                                    aria-controls="{{ $awalan }}">
                                                    Ubah tanggal/nominal
                                                </button>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td colspan="6" class="p-0 border-0">
                                                <div class="collapse {{ $buka ? 'show' : '' }}" id="{{ $awalan }}">
                                                    <form method="POST" class="bg-light-subtle border rounded p-3 mb-3"
                                                        action="{{ route('admin.pembayaran.rekonsiliasi.koreksi', $baris) }}">
                                                        @csrf
                                                        <input type="hidden" name="_baris" value="{{ $baris->id }}">
                                                        <div class="row g-3">
                                                            <div class="col-12 col-md-4">
                                                                <label for="{{ $awalan }}-nominal" class="form-label">Nominal (Rp) <span class="text-danger">*</span></label>
                                                                <input type="text" inputmode="numeric" autocomplete="off" name="nominal" id="{{ $awalan }}-nominal"
                                                                    class="form-control @if ($galat('nominal')) is-invalid @endif"
                                                                    value="{{ $buka ? old('nominal') : $baris->nominal }}">
                                                                @if ($galat('nominal'))<div class="invalid-feedback">{{ $galat('nominal') }}</div>@endif
                                                            </div>
                                                            <div class="col-12 col-md-4">
                                                                <label for="{{ $awalan }}-dibayar-at" class="form-label">Tanggal bayar <span class="text-danger">*</span></label>
                                                                <input type="date" name="dibayar_at" id="{{ $awalan }}-dibayar-at" max="{{ $hariIni }}"
                                                                    class="form-control @if ($galat('dibayar_at')) is-invalid @endif"
                                                                    value="{{ $buka ? old('dibayar_at') : $baris->dibayar_at?->format('Y-m-d') }}">
                                                                @if ($galat('dibayar_at'))<div class="invalid-feedback">{{ $galat('dibayar_at') }}</div>@endif
                                                            </div>
                                                            <div class="col-12 col-md-4">
                                                                <label for="{{ $awalan }}-alasan" class="form-label">Alasan <span class="text-danger">*</span></label>
                                                                <textarea name="alasan" id="{{ $awalan }}-alasan" rows="2" maxlength="500" required
                                                                    class="form-control @if ($galat('alasan')) is-invalid @endif"
                                                                    placeholder="mis. sesuai kwitansi atau rekening koran">{{ $buka ? old('alasan') : '' }}</textarea>
                                                                @if ($galat('alasan'))<div class="invalid-feedback">{{ $galat('alasan') }}</div>@endif
                                                            </div>
                                                        </div>
                                                        <div class="mt-3 text-end">
                                                            <button type="submit" class="btn btn-primary btn-sm">Simpan koreksi</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-3">
                            {{ $daftar->links() }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
