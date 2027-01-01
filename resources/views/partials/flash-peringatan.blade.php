{{--
    Penampil flash 'warning' untuk semua halaman admin (dipasang sekali di layouts/admin/main). Dipakai antara lain
    oleh middleware fitur:{modul} saat sebuah modul dinonaktifkan: redirect ke dashboard membawa
    ->with('warning', 'Fitur Surat Digital sedang nonaktif. ...'). Teks lewat {{ }} (di-escape).
--}}
@if (session('warning'))
    <div class="alert alert-warning alert-dismissible fade show m-3" role="alert" id="flash-peringatan">
        <i class="bi bi-exclamation-triangle me-1"></i> {{ session('warning') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
    </div>
@endif
