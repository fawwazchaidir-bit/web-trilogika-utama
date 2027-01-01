{{--
    Banner mode arsip: tampil hanya saat fitur Surat nonaktif dan pemintanya super-admin (middleware fitur:surat,arsip
    menandai request). Variabel $modeArsip dan $infoArsip (tanggal, pelaku) disediakan SuratArsipComposer. Semua nilai
    lewat {{ }} (di-escape); nama pelaku berasal dari input pengguna.
--}}
@if ($modeArsip ?? false)
    <div class="alert alert-secondary d-flex align-items-center" role="status" data-banner-arsip>
        <i class="bi bi-archive me-2" aria-hidden="true"></i>
        <div>
            @if (! empty($infoArsip['tanggal']))
                Fitur Surat nonaktif sejak {{ $infoArsip['tanggal'] }} oleh {{ $infoArsip['pelaku'] }}. Pembuatan surat dilakukan di Portal.
            @else
                Fitur Surat nonaktif. Pembuatan surat dilakukan di Portal.
            @endif
        </div>
    </div>
@endif
