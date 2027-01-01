@extends('layouts.admin.main')
@php

    if (substr($pesanProgram->no_hp, 0, 1) === '0') {
        $formattedPhoneNumber = '62' . ltrim($pesanProgram->no_hp, '0');
    }elseif(substr($pesanProgram->no_hp, 0, 1) === '+') {
        $formattedPhoneNumber = ltrim($pesanProgram->no_hp, '+');
    } else {
        $formattedPhoneNumber = $pesanProgram->no_hp;
    }

    // konfirmasi pembayaran
    $message =
        'Halo,%20saya%20ingin%20mengonfirmasi%20pembayaran%20untuk%20program%20' . urlencode($program?->title ?? '(Program terhapus)') . '.';

@endphp
@section('content')
    <h1>Detail Order</h1>
    @include('pesan_program.partials.flash-pembayaran', ['denganSukses' => true])
    {{-- Penolakan bisnis yang tidak punya kolom isian sendiri (modal batalkan tidak bisa dibuka ulang, jadi alasannya ikut).
         Bila kiriman berasal dari modal catat/anggap lunas/refund yang ada di halaman ini, modal itu dibuka ulang dan latar
         gelapnya menutupi blok ini, jadi pesannya tampil di DALAM modal (panel-pembayaran) dan tidak diulang di sini. Untuk
         kiriman lain (batalkan, tanpa _form, atau modalnya tidak ada lagi) pesan tampil di sini. --}}
    @php($modalDibukaUlang = $panel->adaModal((string) old('_form'), auth()->user()?->hasRole('super-admin') ?? false))
    @unless ($modalDibukaUlang)
        @include('pesan_program.partials.error-pembayaran', ['kunci' => array_merge(['pesanan', 'pembayaran', 'sumber'], old('_form') === 'batalkan' ? ['alasan'] : [])])
    @endunless
    {{-- Pembungkus responsif: email panjang atau ID order tanpa spasi melebarkan tabel melewati layar 390px --}}
    <div class="table-responsive">
    <table class="table">
        <tr>
            <td colspan="3">
                <h4>Biodata</h4>
            </td>
        </tr>
        <tr>
            <td>Nama</td>
            <td>:</td>
            <td>{{ $pesanProgram->nama }}</td>
        </tr>
        <tr>
            <td>Email</td>
            <td>:</td>
            <td>{{ $pesanProgram->email }}</td>
        </tr>

        <tr>
            <td>Nomor HP/WA</td>
            <td>:</td>
            <td>{{ $pesanProgram->no_hp }}</td>
        </tr>
        <tr>
            <td>Tempat, Tanggal Lahir</td>
            <td>:</td>
            <td>{{ $pesanProgram->tempat_lahir }},
                {{ \Carbon\Carbon::parse($pesanProgram->tgl_lahir)->translatedFormat('d F Y') }}</td>
        </tr>
        <tr>
            <td>Jenis Kelamin</td>
            <td>:</td>
            <td>{{ $pesanProgram->jenis_kelamin }}</td>
        </tr>
        <tr>
            <td>Profesi</td>
            <td>:</td>
            <td>{{ $pesanProgram->profesi }}</td>
        </tr>
        <tr>
            <td>Instansi</td>
            <td>:</td>
            <td>{{ $pesanProgram->instansi }}</td>
        </tr>
        <tr>
            <td>Pendidikan Terakhir</td>
            <td>:</td>
            <td>{{ $pesanProgram->pendidikan }}</td>
        </tr>
        <tr>
            <td>Nama Sekolah</td>
            <td>:</td>
            <td>{{ $pesanProgram->nama_sekolah }}</td>
        </tr>
        <tr>
            <td>Alamat KTP</td>
            <td>:</td>
            <td>{{ $pesanProgram->alamat_ktp }}</td>
        </tr>
        <tr>
            <td>Alamat Domisili</td>
            <td>:</td>
            <td>{{ $pesanProgram->alamat_domisili }}</td>
        </tr>
        <tr>
            <td colspan="3" class="pt-3">
                <h4>Transaksi</h4>
            </td>
        </tr>
        <tr>
            <td>Program</td>
            <td>:</td>
            <td>
                <strong>{{ $program?->title ?? '(Program terhapus)' }}</strong>
            </td>
        </tr>
        @if($pesanProgram->schedule)
        <tr>
            <td>Jadwal Kelas</td>
            <td>:</td>
            <td>
                <span class="badge bg-info text-dark">
                    {{ \Carbon\Carbon::parse($pesanProgram->schedule->start_time)->translatedFormat('d M Y H:i') }}
                    - 
                    {{ \Carbon\Carbon::parse($pesanProgram->schedule->end_time)->translatedFormat('d M Y H:i') }}
                </span>
                @if($pesanProgram->schedule->status)
                    <span class="badge bg-{{ $pesanProgram->schedule->status === 'open' ? 'success' : ($pesanProgram->schedule->status === 'closed' ? 'secondary' : 'warning') }}">
                        {{ ucfirst($pesanProgram->schedule->status) }}
                    </span>
                @endif
            </td>
        </tr>
        @endif
        <tr>
            <td>Transaction time</td>
            <td>:</td>
            <td>
                {{ \Carbon\Carbon::parse($pesanProgram->updated_at)->translatedFormat('d F Y H:i') }}</td>
        </tr>
        <tr>
            <td>Harga
                @if ($pesanProgram->status == 'process_dp' || $pesanProgram->status == 'dp')
                    DP
                @endif
            </td>
            <td>:</td>
            <td>Rp {{ number_format($pesanProgram->harga, 0, ',', '.') }}</td>
        </tr>
        <tr>
            <td>ID Order</td>
            <td>:</td>
            <td>
                <div class="d-flex justify-content-start">
                    <div class="me-5">
                        <span data-bs-toggle="tooltip" data-bs-placement="top"
                            title="ex: trilogikaedutama.id/pay-program/<order_id>">{{ $pesanProgram->order_id }}</span>
                    </div>
                    <div>
                        <a href="javascript:void(0)" id="btnCopy" class="badge bg-primary">
                            id</a>
                        <a href="javascript:void(0)" id="btnLink" class="badge bg-primary">link</a>
                    </div>
                </div>
            </td>
        </tr>
        <tr>
            <td>Status</td>
            <td>:</td>
            <td>
                @if ($pesanProgram->status == 'canceled')
                    <span class="badge bg-danger">{{ $pesanProgram->status }}</span>
                @elseif ($pesanProgram->status == 'process_dp' || $pesanProgram->status == 'process_full')
                    <span class="badge bg-secondary">{{ $pesanProgram->status }}</span>
                @else
                    <span class="badge bg-success">{{ $pesanProgram->status }}</span>
                @endif
            </td>
        </tr>
        @if ($pesanProgram->isManual())
            {{-- Pesanan manual tidak punya transaksi Midtrans: informasi Midtrans disembunyikan, diganti sumber dan pencatat --}}
            <tr>
                <td>Sumber</td>
                <td>:</td>
                <td><span class="badge bg-light-primary text-primary border border-primary" data-sumber-manual>Manual</span> <span class="text-muted">(tanpa Midtrans)</span></td>
            </tr>
            {{-- Pembayaran manual yang berlaku (bukan refund, bukan yang dibatalkan): metode, kwitansi, dan bukti ada di barisnya.
                 Dipakai bentuk satu baris direktif php (bukan blok): halaman ini sudah memakai bentuk satu baris di atas, dan
                 Blade memasangkannya dengan penutup blok berikutnya sehingga isi di antaranya tidak terkompilasi. --}}
            @php($bayarManual = $panel->riwayat->filter(fn ($b) => $b->sumber === \App\Models\PembayaranPesanan::SUMBER_MANUAL && ! $b->isVoid() && ! $b->isRefund()))
            @php($labelMetodeManual = \App\Models\PembayaranPesanan::LABEL_METODE_MANUAL)
            @php($bayarBukti = $bayarManual->filter(fn ($b) => filled($b->bukti_bayar)))
            <tr>
                <td>Metode bayar manual</td>
                <td>:</td>
                <td data-metode-manual>
                    @if ($bayarManual->isEmpty())
                        <span class="text-muted">Belum ada pembayaran yang dicatat</span>
                    @else
                        {{ $bayarManual->pluck('metode')->filter()->map(fn ($m) => $labelMetodeManual[$m] ?? $m)->unique()->implode(', ') ?: '-' }}
                    @endif
                </td>
            </tr>
            <tr>
                <td>No. kwitansi</td>
                <td>:</td>
                <td class="text-break" data-kwitansi-manual>{{ $bayarManual->pluck('no_kwitansi')->filter()->unique()->implode(', ') ?: '-' }}</td>
            </tr>
            <tr>
                <td>Bukti bayar</td>
                <td>:</td>
                <td data-bukti-manual>
                    @forelse ($bayarBukti as $b)
                        <div>
                            <a href="{{ route('admin.pesan-program.pembayaran.bukti', [$pesanProgram, $b]) }}" target="_blank" rel="noopener">
                                <i class="bi bi-download"></i> Unduh bukti ({{ $b->labelJenis() }}, {{ $b->dibayar_at?->translatedFormat('d M Y') }})
                            </a>
                        </div>
                    @empty
                        -
                    @endforelse
                </td>
            </tr>
            @include('pesan_program.partials.info-input-admin', ['pesanProgram' => $pesanProgram])
        @else
        @if ($pesanProgram->dibuat_oleh !== null)
            {{-- Pendaftaran gratis (Rp 0) yang diinput admin lewat form manual tetap bertipe free (aturan gratis), tetapi pencatatnya tetap tampil --}}
            @include('pesan_program.partials.info-input-admin', ['pesanProgram' => $pesanProgram])
        @endif
        <tr>
            <td>Midtrans Status</td>
            <td>:</td>
            <td>
                @switch($midtransStatus)
                    @case('capture')
                    @case('settlement')
                        <span class="badge text-bg-success">{{ $midtransStatus }}</span>
                        @break
                    @case('pending')
                    @case('authorize')
                        <span class="badge text-bg-warning">{{ $midtransStatus }}</span>
                        @break
                    @case('deny')
                    @case('expire')
                    @case('expired')
                    @case('cancel')
                    @case('chargeback')
                    @case('partial_chargeback')
                        <span class="badge text-bg-danger">{{ $midtransStatus }}</span>
                        @break
                    @case('refund')
                    @case('partial_refund')
                        <span class="badge text-bg-info">{{ $midtransStatus }}</span>
                        @break
                    @default
                        <span class="badge bg-secondary">{{ $midtransStatus }}</span>
                @endswitch
            </td>
        </tr>
        @endif

    </table>
    </div>

    {{-- Riwayat pembayaran: ringkasan tagihan, daftar pembayaran, dan aksi (catat, batalkan, refund, anggap lunas) --}}
    @include('pesan_program.partials.panel-pembayaran', ['pesanProgram' => $pesanProgram, 'panel' => $panel])

    {{-- Sinkron FMS (invoice otomatis): status, alasan, riwayat, dan tombol kirim ulang; tidak tampil bila integrasi mati dan tanpa riwayat --}}
    @include('pesan_program.partials.panel-fms', ['fms' => $fms])

    <div class="container">
        <div class="d-flex justify-content-center mb-5">
            <div>
                <a href="https://wa.me/{{ $formattedPhoneNumber }}?text={{ $message }}" target="_blank"
        class="btn btn-success mt-4">
        <i class="fab fa-whatsapp"></i> Chat via WhatsApp
    </a>
            </div>
        </div>
    </div>

@endsection
@section('script')
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
            var tooltipList = tooltipTriggerList.map(function(tooltipTriggerEl) {
                return new bootstrap.Tooltip(tooltipTriggerEl)
            })
        }, false);

        document.getElementById('btnCopy').addEventListener('click', function() {
            navigator.clipboard.writeText('{{ $pesanProgram->order_id }}');
            //change badge to secondary
            this.classList.remove('bg-primary');
            this.classList.add('bg-success');
            this.innerHTML = '<i class="bi bi-check"></i> copied';
        });

        // Panel Pembayaran: modal bersama "Batalkan" diisi dari tombol baris yang diklik (tujuan form + ringkasan baris).
        (function () {
            var modalBatalkan = document.getElementById('modal-pembayaran-batalkan');
            if (modalBatalkan) {
                modalBatalkan.addEventListener('show.bs.modal', function (event) {
                    var tombol = event.relatedTarget;
                    if (!tombol) { return; }
                    document.getElementById('form-batalkan-pembayaran').setAttribute('action', tombol.getAttribute('data-aksi'));
                    document.getElementById('ringkas-batalkan').textContent = tombol.getAttribute('data-ringkas') || '';
                });
            }

            // Form "Catat Pembayaran": ganti nominal bawaan menurut jenis yang dipilih (DP atau penuh), selama
            // admin belum mengetik nominal sendiri.
            var formCatat = document.querySelector('#modal-pembayaran-catat form');
            if (formCatat) {
                var nominal = formCatat.querySelector('input[name="nominal"]');
                nominal.addEventListener('input', function () { nominal.dataset.diubah = '1'; });
                formCatat.querySelectorAll('input[name="jenis"][data-nominal]').forEach(function (radio) {
                    radio.addEventListener('change', function () {
                        if (nominal.dataset.diubah !== '1') { nominal.value = radio.getAttribute('data-nominal') || ''; }
                    });
                });
            }

            // Validasi gagal: buka lagi modal yang baru dikirim supaya isian dan pesan salahnya terlihat.
            @php($formLama = in_array(old('_form'), ['catat', 'refund', 'anggap_lunas'], true) ? old('_form') : null)
            @if ($formLama)
                var modalLama = document.getElementById('modal-pembayaran-{{ $formLama }}');
                if (modalLama && window.bootstrap) { new bootstrap.Modal(modalLama).show(); }
            @endif
        })();

        document.getElementById('btnLink').addEventListener('click', function() {
            navigator.clipboard.writeText('https://trilogikaedutama.id/pay-program/{{ $pesanProgram->order_id }}');
            this.classList.remove('bg-primary');
            this.classList.add('bg-success');
            this.innerHTML = '<i class="bi bi-check"></i> copied';
        });
    </script>
    @include('pesan_program.partials.cegah-kirim-ganda')
@endsection
