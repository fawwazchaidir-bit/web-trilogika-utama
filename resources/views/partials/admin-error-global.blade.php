{{--
    Daftar error validasi untuk semua halaman admin (S10). Dipasang sekali di layouts/admin/main.

    Variabel: $isiHalaman = HTML section "content" yang sudah dirender. Pesan yang sudah tampil di
    halaman (blok error milik halaman itu, pesan di bawah field lewat @error, atau toast) tidak
    diulang, jadi halaman lama yang sudah punya blok sendiri tidak menampilkan dua kotak error.
    Halaman yang tidak menampilkan error sama sekali (mis. form artikel dan portofolio) kini
    menampilkannya di sini, sehingga admin tahu mengapa form kembali dan apa yang harus diperbaiki.
--}}
@php
    $pesanBelumTampil = collect(isset($errors) ? $errors->all() : [])
        ->filter(fn ($pesan) => is_string($pesan) && $pesan !== '')
        ->unique()
        ->reject(fn ($pesan) => str_contains($isiHalaman, e($pesan)))
        ->values();
@endphp
@if ($pesanBelumTampil->isNotEmpty())
    <div class="alert alert-danger m-3" role="alert" id="admin-error-global">
        <strong><i class="bi bi-exclamation-triangle me-1"></i> Data belum tersimpan. Periksa isian berikut:</strong>
        <ul class="mb-0 mt-2">
            @foreach ($pesanBelumTampil as $pesan)
                <li>{{ $pesan }}</li>
            @endforeach
        </ul>
    </div>
@endif
