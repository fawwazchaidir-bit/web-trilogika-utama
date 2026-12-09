{{--
    Penolakan bisnis PembayaranService yang kuncinya TIDAK punya kolom isian sendiri di form (jenis, pesanan, pembayaran,
    sumber; alasan untuk modal batalkan yang tidak bisa dibuka ulang). Tanpa blok ini pesan ada di sesi tetapi admin tidak
    melihat apa pun dan mengira tombolnya rusak.
    Variabel: $kunci (daftar kunci error yang ditampilkan di sini), $dalamModal (opsional, true bila dipasang di dalam modal
    yang dibuka ulang: pesan di luar modal tertutup latar gelapnya sehingga tidak terbaca). Pesan kolom isian (nominal,
    tanggal, metode, bukti) tetap tampil di bawah kolomnya masing-masing, bukan di sini. Semua keluaran di-escape.
--}}
@foreach ($kunci as $kunciError)
    @foreach ($errors->get($kunciError) as $pesanError)
        <div class="alert alert-danger" role="alert" data-error-pembayaran="{{ $kunciError }}" @if (! empty($dalamModal)) data-dalam-modal @endif>
            <i class="bi bi-x-circle me-1"></i> {{ $pesanError }}
        </div>
    @endforeach
@endforeach
