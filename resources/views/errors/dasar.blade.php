<!DOCTYPE html>
{{--
    Kerangka halaman error 403/404/419/500. Sengaja mandiri (tanpa layout situs, tanpa pengecekan login, session, atau
    query database): halaman error harus tetap tampil saat sesi, database, atau login yang justru bermasalah.
    Gaya mengikuti errors/429.blade.php.

    Seksi: kode, judul, pesan (teks bawaan), aksi (tombol tambahan sebelum "Kembali ke Beranda").
    Pesan buatan aplikasi (abort(403|404, '...')) menggantikan teks bawaan; pesan teknis framework tidak pernah tampil.
--}}
@php
    $pesanKustom = null;

    if (isset($exception) && in_array($exception->getStatusCode(), [403, 404], true)) {
        $mentah = trim((string) $exception->getMessage());

        // Pesan exception hasil konversi (ModelNotFound, Authorization) dan pesan bawaan framework/Spatie
        // bersifat teknis dan berbahasa Inggris, jadi dibuang; hanya pesan yang ditulis sendiri lewat abort() dipakai.
        $teknis = $mentah === ''
            || $exception->getPrevious() !== null
            || preg_match('/^(The route |This action is unauthorized|Forbidden|Not Found|No query results|User (does not have|is not logged in))/i', $mentah) === 1;

        $pesanKustom = $teknis ? null : $mentah;
    }
@endphp
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('judul') - Trilogika Edutama</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
</head>

<body>
    <div class="container">
        <div class="px-4 py-5 my-5 text-center">
            <img class="d-block mx-auto mb-4" src="{{ asset('image/lpkk.png') }}" alt="Trilogika Edutama" width="200">
            <h1 class="display-5 fw-bold text-body-emphasis">@yield('kode')</h1>
            <h3>@yield('judul')</h3>
            <div class="col-lg-6 mx-auto">
                <p class="lead mb-4">@if ($pesanKustom !== null){{ $pesanKustom }}@else @yield('pesan') @endif</p>
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    @yield('aksi')
                    <a href="{{ url('/') }}" class="btn btn-primary">Kembali ke Beranda</a>
                </div>
            </div>
        </div>
    </div>
</body>

</html>
