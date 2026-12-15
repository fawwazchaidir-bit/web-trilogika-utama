@extends('layouts.admin.main')

@section('content')
@php
    $rp = fn ($nilai) => \App\Support\Rupiah::format($nilai);
    $superAdmin = auth()->user()?->hasRole('super-admin') ?? false;
    $peringatanBatal = $panel->peringatanBatal();
    $bisaPaidDp = $panel->bisaPaidDp();
    $bisaPaidFull = $panel->bisaMencatat();
    $bisaBatal = ! $panel->batal();
    $statusLama = old('status');
    $jenisPaidFull = $panel->jenisPaidFull();
@endphp
<div class="card">
    <div class="card-header">
        <h3>Edit Pesan Program</h3>
        <p class="text-muted mb-0">{{ $pesanProgram->nama }} &middot; status saat ini: <strong>{{ $pesanProgram->status }}</strong></p>
    </div>
    <div class="card-body">
        <form id="form" action="{{ route('admin.pesan-program.update', $pesanProgram->id) }}" method="POST" enctype="multipart/form-data" data-cegah-ganda>
            @csrf
            @method('PATCH')
            {{-- Penolakan bisnis service tanpa kolom isian sendiri; di luar blok pembayaran yang bisa tersembunyi --}}
            @include('pesan_program.partials.error-pembayaran', ['kunci' => ['jenis', 'pesanan', 'pembayaran', 'sumber']])
            <div class="row">
                <div class="col-12 mb-2">
                    @if ($pesanProgram->isManual())
                        {{-- Pesanan manual tidak punya transaksi di Midtrans (API tidak dipanggil); $status berisi labelnya --}}
                        <p>Sumber: <span class="badge bg-light-primary text-primary border border-primary" data-sumber-manual>{{ $status }}</span></p>
                    @else
                        <p>Midtrans Status:  <span class="badge text-bg-info">{{ $status }}</span></p>
                    @endif
                </div>
                <hr>
                <div class="col-12">
                    @include('pesan_program.partials.ringkasan-pembayaran', ['panel' => $panel])
                </div>

                <div class="col-12">
                    <label for="">Status Payment</label>
                    <div class="form-text mb-2">
                        Status tidak diatur bebas: Paid DP dan Paid Full mencatat pembayaran (nominal, tanggal, metode), dan status
                        pesanan mengikuti total yang sudah dibayar. Canceled tidak menghapus pembayaran yang sudah masuk.
                    </div>
                    <div class="form-group">
                        @if ($bisaPaidDp)
                            <input type="radio" class="btn-check" name="status" id="option1" value="paid_dp" @checked($statusLama === 'paid_dp')>
                            <label class="btn btn-outline-success" for="option1">Paid DP</label>
                        @endif
                        @if ($bisaPaidFull)
                            <input type="radio" class="btn-check" name="status" id="option2" value="paid_full" @checked($statusLama === 'paid_full')>
                            <label class="btn btn-outline-success" for="option2">Paid Full</label>
                        @endif
                        @if ($bisaBatal)
                            <input type="radio" class="btn-check" name="status" id="option3" value="canceled" @checked($statusLama === 'canceled')>
                            <label class="btn btn-outline-danger" for="option3">Canceled</label>
                        @endif
                        @if (! $bisaPaidDp && ! $bisaPaidFull && ! $bisaBatal)
                            <span class="text-muted">Tidak ada aksi status yang tersedia untuk pesanan ini.</span>
                        @endif
                    </div>
                    @error('status')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>

                {{-- Isian pembayaran: tampil untuk Paid DP / Paid Full. Tanpa JavaScript semuanya tetap tampil dan
                     isian diabaikan server untuk Canceled. --}}
                <div class="col-12 mt-3" id="blok-pembayaran">
                    <h5 id="judul-form-pembayaran">Catat pembayaran</h5>
                    @if ($panel->gratis())
                        <p class="text-muted">Pesanan gratis (Rp 0) tidak menerima pembayaran.</p>
                    @elseif ($panel->batal())
                        <p class="text-muted">Pesanan ini sudah dibatalkan, jadi pembayaran baru tidak bisa dicatat. Refund dicatat super-admin di halaman detail.</p>
                    @elseif (! $bisaPaidFull)
                        <p class="text-muted">Pesanan ini sudah lunas penuh.</p>
                    @else
                        @include('pesan_program.partials.field-pembayaran', ['idAwalan' => 'edit', 'nominalBawaan' => null])

                        @if ($superAdmin && $panel->bisaAnggapLunas())
                            <div class="border rounded p-3 mt-3" id="blok-anggap-lunas">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="anggap_lunas" id="anggap_lunas" value="1" @checked(old('anggap_lunas'))>
                                    <label class="form-check-label" for="anggap_lunas">
                                        Anggap lunas (sisa <span id="sisa-anggap">{{ $rp($panel->sisa()) }}</span> dijadikan potongan)
                                    </label>
                                </div>
                                <div class="form-text">
                                    Hanya super-admin. Setelah pembayaran di atas dicatat, sisa tagihan ditutup sebagai potongan harga dan pesanan lunas.
                                    Nominal boleh dikosongkan bila hanya menutup sisa.
                                </div>
                                <div class="mt-2" id="blok-alasan-anggap">
                                    <label for="alasan_anggap_lunas" class="form-label">Alasan <span class="text-danger">*</span></label>
                                    <textarea name="alasan_anggap_lunas" id="alasan_anggap_lunas" rows="2" maxlength="500"
                                        class="form-control @error('alasan_anggap_lunas') is-invalid @enderror">{{ old('alasan_anggap_lunas') }}</textarea>
                                    @error('alasan_anggap_lunas')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </div>
                            </div>
                        @endif
                    @endif
                </div>

                @if ($peringatanBatal)
                    <div class="col-12 mt-3" id="blok-peringatan-batal">
                        <div class="alert alert-warning mb-0" role="alert" data-peringatan-batal>
                            <i class="bi bi-exclamation-triangle me-1"></i> {{ $peringatanBatal }}
                        </div>
                    </div>
                @endif
            </div>
            <button class="btn btn-primary mt-3">Simpan</button>
            <a href="{{ route('admin.pesan-program.show', $pesanProgram->id) }}" class="btn btn-light mt-3">Lihat riwayat pembayaran</a>
        </form>
    </div>
</div>
@endsection

@section('script')
<script>
    (function () {
        var form = document.getElementById('form');
        var blokPembayaran = document.getElementById('blok-pembayaran');
        var blokPeringatan = document.getElementById('blok-peringatan-batal');
        var blokAnggap = document.getElementById('blok-anggap-lunas');
        var judul = document.getElementById('judul-form-pembayaran');
        var nominal = document.getElementById('edit-nominal');
        var nominalDp = @json($panel->nominalBawaanDp());
        var nominalFull = @json($panel->nominalBawaanPaidFull());
        var jenisPaidFull = @json($jenisPaidFull);
        var peringatanBatal = @json($peringatanBatal);
        var judulPaidFull = jenisPaidFull === 'pelunasan' ? 'Catat pelunasan' : 'Catat pembayaran penuh';

        if (nominal) {
            nominal.addEventListener('input', function () { nominal.dataset.diubah = '1'; });
            // Form kembali dengan isian lama (validasi gagal): jangan timpa nominal yang sudah diketik admin.
            if (nominal.value !== '') { nominal.dataset.diubah = '1'; }
        }

        function pilihan() {
            var terpilih = form.querySelector('input[name="status"]:checked');
            return terpilih ? terpilih.value : null;
        }

        function perbarui() {
            var p = pilihan();
            var bayar = p === 'paid_dp' || p === 'paid_full';

            blokPembayaran.hidden = !bayar;
            if (blokPeringatan) { blokPeringatan.hidden = p !== 'canceled'; }
            if (blokAnggap) { blokAnggap.hidden = p !== 'paid_full'; }

            if (!bayar) { return; }
            judul.textContent = p === 'paid_dp' ? 'Catat DP' : judulPaidFull;

            // Nominal bawaan mengikuti pilihan, kecuali admin sudah mengetik sendiri.
            if (nominal && nominal.dataset.diubah !== '1') {
                var bawaan = p === 'paid_dp' ? nominalDp : nominalFull;
                nominal.value = bawaan === null ? '' : String(bawaan);
            }
        }

        form.querySelectorAll('input[name="status"]').forEach(function (radio) {
            radio.addEventListener('change', perbarui);
        });

        // Pembatalan pesanan yang sudah menerima uang: konfirmasi dulu dengan peringatan refund.
        form.addEventListener('submit', function (event) {
            if (pilihan() === 'canceled' && peringatanBatal) {
                if (!window.confirm(peringatanBatal + ' Tetap batalkan pesanan ini?')) {
                    event.preventDefault();
                }
            }
        });

        perbarui();
    })();
</script>
@include('pesan_program.partials.cegah-kirim-ganda')
@endsection
