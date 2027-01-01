{{--
    Halaman "Sinkron FMS: perlu tindakan" (menu Pembayaran, admin dan super-admin). Variabel: $daftar (paginator FmsOutbox tanpa
    payload; relasi pesanan dan program sudah di-eager-load), $pengguna (User), $sakelarMenyala (FMS_ENABLED).
    Satu baris = satu pembayaran Midtrans yang sinkron ke FMS atau email ke pesertanya berhenti menunggu manusia. Bentuknya
    mengikuti halaman Rekonsiliasi: satu kartu per baris dengan tombol aksi. Semua nilai dari database di-escape ({{ }}).
    Tombol hanya kenyamanan: wewenang dijaga route, Form Request, dan FmsPenanganan.
--}}
@extends('layouts.admin.main')
@section('content')
    @php
        $konfigurasi = new \App\Services\Fms\FmsKonfigurasi;
        $berjalan = $sakelarMenyala && $konfigurasi->kekurangan() === [];
        $emailMenyala = $konfigurasi->emailDiaktifkan();
        $waktu = fn ($nilai) => $nilai?->copy()->setTimezone('Asia/Jakarta')->translatedFormat('d M Y H:i');
    @endphp
    <div class="row justify-content-center">
        <div class="col-md-12">
            @include('pesan_program.partials.flash-pembayaran', ['denganSukses' => true])

            <div class="card">
                <div class="card-header">
                    <h3>Sinkron FMS: perlu tindakan</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <p class="text-muted mb-0">
                        Pembayaran Midtrans dilaporkan otomatis ke sistem keuangan (FMS) untuk dibuatkan invoice, lalu invoice atau
                        kwitansi dikirim ke email peserta. Daftar ini hanya memuat yang <strong>berhenti dan menunggu admin</strong>:
                        FMS menolak dengan alasan yang perlu diperbaiki, data pesanan belum lolos pemeriksaan, pengiriman berhenti karena
                        galat program (laporkan ke pengembang), atau email ke peserta tidak bisa terkirim. Yang masih mencoba otomatis
                        tidak ditampilkan. Baca alasannya, perbaiki penyebabnya,
                        lalu pilih <strong>Kirim ulang</strong>. Bila sudah diselesaikan di luar jalur otomatis, pilih
                        <strong>Tandai ditangani manual</strong>. Semua tindakan tercatat di Log Aktivitas.
                    </p>
                </div>
                <div class="card-body">
                    @if (! $sakelarMenyala)
                        <div class="alert alert-secondary" role="status" data-fms-nonaktif>
                            <i class="bi bi-info-circle me-1"></i> Integrasi FMS sedang dimatikan (FMS_ENABLED). Tombol kirim ulang tidak tersedia sampai integrasi dinyalakan.
                        </div>
                    @elseif (! $berjalan)
                        <div class="alert alert-warning" role="alert" data-fms-konfigurasi>
                            <i class="bi bi-exclamation-triangle me-1"></i> Integrasi FMS dinyalakan tetapi konfigurasinya belum lengkap: {{ implode(', ', $konfigurasi->kekurangan()) }}. Pengiriman ditahan sampai diperbaiki.
                        </div>
                    @endif

                    @if ($daftar->total() === 0)
                        <div class="alert alert-success mb-0" role="status" data-fms-kosong>
                            <i class="bi bi-check-circle me-1"></i>
                            Tidak ada sinkron FMS yang perlu tindakan.
                        </div>
                    @else
                        <p class="mb-3">
                            Menunggu tindakan: <strong data-total-fms="{{ $daftar->total() }}">{{ $daftar->total() }}</strong> pembayaran.
                        </p>

                        <ul class="list-unstyled mb-0" data-daftar-fms>
                            @foreach ($daftar as $baris)
                                @php
                                    $pesanan = $baris->pesanan;
                                    $dihapus = $pesanan?->trashed() ?? false;
                                    $uuid = (string) $baris->order_uuid;
                                    $uuidRingkas = mb_strlen($uuid) > 12 ? mb_substr($uuid, 0, 8).'…' : $uuid;
                                    $emailMacet = $baris->status_sinkron === \App\Models\FmsOutbox::SENT && $baris->status_email === \App\Models\FmsOutbox::NEEDS_ADMIN;
                                    [$labelSinkron, $kelasSinkron] = \App\Services\Fms\FmsTampilan::sinkron($baris->status_sinkron);
                                    $adaPayload = (bool) $baris->ada_payload;
                                    $boleh = \App\Services\Fms\FmsPanel::boleh($baris, $adaPayload, $dihapus, $pengguna, $berjalan, $emailMenyala);
                                    $penjelasan = $emailMacet ? (string) $baris->email_pesan_terakhir : ($baris->alasan !== null ? \App\Services\Fms\FmsAlasan::pesan($baris->alasan) : (string) $baris->pesan_terakhir);
                                @endphp
                                <li class="border rounded mb-3" data-fms-id="{{ $baris->id }}">
                                    <div class="p-3">
                                        <div class="row g-3 align-items-start">
                                            <div class="col-12 col-lg-5">
                                                <div class="fw-semibold text-break">{{ $pesanan?->nama ?? '-' }}</div>
                                                <div class="small text-muted text-break">
                                                    {{ $pesanan?->program?->title ?? '-' }}
                                                    @if ($dihapus)
                                                        <span class="badge bg-secondary">pesanan dihapus</span>
                                                    @endif
                                                </div>
                                                <div class="small mt-1">
                                                    <span class="text-muted">Pesanan</span>
                                                    @if ($pesanan && ! $dihapus)
                                                        <a href="{{ route('admin.pesan-program.show', $pesanan) }}#panel-fms" class="font-monospace" title="{{ $uuid }}">{{ $uuidRingkas }}</a>
                                                    @else
                                                        <span class="font-monospace" title="{{ $uuid }}">{{ $uuidRingkas !== '' ? $uuidRingkas : '-' }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                            <div class="col-12 col-lg-7">
                                                <dl class="row g-2 mb-0">
                                                    <div class="col-6 col-sm-4">
                                                        <dt class="small text-muted fw-normal">{{ $emailMacet ? 'Email ke peserta' : 'Status sinkron' }}</dt>
                                                        <dd class="mb-0">
                                                            @if ($emailMacet)
                                                                {!! \App\Services\Fms\FmsTampilan::lencana('Email perlu tindakan', 'bg-danger') !!}
                                                            @else
                                                                {!! \App\Services\Fms\FmsTampilan::lencana($labelSinkron, $kelasSinkron) !!}
                                                            @endif
                                                        </dd>
                                                    </div>
                                                    <div class="col-6 col-sm-4">
                                                        <dt class="small text-muted fw-normal">Nomor invoice FMS</dt>
                                                        <dd class="mb-0 text-break">{{ $baris->fms_invoice_number ?: '-' }}</dd>
                                                    </div>
                                                    <div class="col-6 col-sm-4">
                                                        <dt class="small text-muted fw-normal">Terakhir berubah</dt>
                                                        <dd class="mb-0 text-nowrap">{{ $waktu($baris->updated_at) ?? '-' }}</dd>
                                                    </div>
                                                </dl>
                                            </div>
                                        </div>

                                        <div class="small mt-3 pt-3 border-top">
                                            @if ($baris->alasan !== null && ! $emailMacet)
                                                <span class="text-muted">Alasan:</span> <code>{{ $baris->alasan }}</code>
                                            @endif
                                            <div class="text-break" data-fms-penjelasan>{{ $penjelasan !== '' ? $penjelasan : 'Penyebabnya tidak tercatat.' }}</div>
                                            @if ($baris->fms_request_id)
                                                <div class="mt-1"><span class="text-muted">X-Request-Id:</span> <span class="font-monospace text-break">{{ $baris->fms_request_id }}</span></div>
                                            @endif
                                        </div>

                                        <div class="mt-3">
                                            @include('admin.fms.partials.aksi', [
                                                'id' => $baris->id,
                                                'boleh' => $boleh,
                                                'disarankanBangunUlang' => \App\Services\Fms\FmsAlasan::disarankanBangunUlang($baris->alasan),
                                                'adaPayload' => $adaPayload,
                                                'emailSudahTerkirim' => $baris->email_sent_at !== null,
                                                'kembali' => 'daftar',
                                            ])
                                            @if ($pesanan && ! $dihapus)
                                                <div class="mt-2 small"><a href="{{ route('admin.pesan-program.show', $pesanan) }}#panel-fms">Buka detail pesanan dan riwayat percobaan</a></div>
                                            @endif
                                        </div>
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                        <div class="mt-3">
                            {{ $daftar->links() }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
@section('script')
    @include('pesan_program.partials.cegah-kirim-ganda')
@endsection
