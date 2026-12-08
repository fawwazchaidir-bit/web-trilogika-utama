@extends('errors.dasar')

@php
    // Kembali ke halaman asal (biasanya form login/daftar) agar formnya dimuat ulang dengan token baru;
    // hanya dipakai bila asalnya situs ini sendiri.
    $asal = request()->headers->get('referer');
    $muatUlang = is_string($asal) && parse_url($asal, PHP_URL_HOST) === request()->getHost() ? $asal : url('/');
@endphp

@section('kode', '419')
@section('judul', 'Halaman Kedaluwarsa')
@section('pesan', 'Sesi halaman ini sudah berakhir, biasanya karena terlalu lama dibiarkan terbuka. Silakan muat ulang halaman, lalu coba lagi.')
@section('aksi')
    <a href="{{ $muatUlang }}" class="btn btn-outline-secondary">Muat Ulang Halaman</a>
@endsection
