@extends('errors.dasar')

@section('kode', '403')
@section('judul', 'Akses Ditolak')
@section('pesan', 'Anda tidak memiliki izin untuk membuka halaman ini. Bila Anda merasa ini keliru, silakan masuk dengan akun yang sesuai atau hubungi admin.')
@section('aksi')
    <button type="button" class="btn btn-outline-secondary" onclick="history.back()">Kembali</button>
@endsection
