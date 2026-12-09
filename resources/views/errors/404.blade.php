@extends('errors.dasar')

@section('kode', '404')
@section('judul', 'Halaman Tidak Ditemukan')
@section('pesan', 'Halaman yang Anda cari tidak ada, sudah dipindahkan, atau alamatnya salah ketik.')
@section('aksi')
    <button type="button" class="btn btn-outline-secondary" onclick="history.back()">Kembali</button>
@endsection
