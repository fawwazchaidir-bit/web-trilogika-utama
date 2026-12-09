@extends('errors.dasar')

{{-- Sengaja tidak menampilkan $exception: pesan exception 500 bisa memuat SQL, path server, atau data lain. --}}
@section('kode', '500')
@section('judul', 'Terjadi Kesalahan pada Server')
@section('pesan', 'Maaf, terjadi kesalahan di sisi kami. Silakan coba lagi beberapa saat lagi. Bila masalah berlanjut, hubungi kami.')
@section('aksi')
    @if (request()->isMethod('GET'))
        <button type="button" class="btn btn-outline-secondary" onclick="location.reload()">Muat Ulang</button>
    @else
        <button type="button" class="btn btn-outline-secondary" onclick="history.back()">Kembali</button>
    @endif
@endsection
