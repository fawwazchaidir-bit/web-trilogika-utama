@if (session('akun_google_terhubung'))
    <div class="alert alert-info alert-dismissible fade show m-3" role="alert">
        <i class="bi bi-google me-1"></i> {{ session('akun_google_terhubung') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
    </div>
@endif
