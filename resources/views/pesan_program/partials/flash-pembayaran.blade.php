{{--
    Pesan sesudah aksi pembayaran. `peringatan` (mis. pesanan dibatalkan padahal sudah menerima uang) tampil sebagai kotak
    kuning yang tidak hilang sendiri. `success` hanya ditampilkan di sini bila $denganSukses (halaman detail); halaman
    daftar menampilkannya sebagai toast sendiri.
--}}
@if (session('peringatan'))
    <div class="alert alert-warning alert-dismissible fade show" role="alert" data-peringatan-pembayaran>
        <i class="bi bi-exclamation-triangle me-1"></i> {{ session('peringatan') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
    </div>
@endif
@if (! empty($denganSukses) && session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert" data-sukses-pembayaran>
        <i class="bi bi-check-circle me-1"></i> {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
    </div>
@endif
@if (session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        {{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
    </div>
@endif
