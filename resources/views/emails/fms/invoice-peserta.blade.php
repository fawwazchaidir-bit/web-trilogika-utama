{{--
    Email "Pendaftaran Anda terkonfirmasi" untuk INVOICE (documentType INVOICE dari FMS; umumnya pembayaran DP). Variabel: $isi
    (FmsEmailIsi). Teks mengikuti B1 (disetujui pemilik 31 Des 2026): judul, pembuka, rincian dengan baris "Status kepesertaan",
    blok sisa pembayaran (F-3a, tidak berubah), kalimat Uji Kompetensi (hanya program berujian; saat ini tidak pernah tampil),
    kalimat lampiran, kontak, dan salam. Tetap tanpa janji yang belum pasti benar dan tanpa promosi; angka lain hanya yang sudah
    tercatat (nominal, biaya layanan, tanggal bayar); isi resmi ada pada PDF terlampir.

    Tata letak: emails.fms.layout (HTML tabel, gaya inline, bukan Markdown). Nilai dinamis hanya lewat {{ }} (di-escape).
--}}
@extends('emails.fms.layout')

@section('isi')
<p style="margin:0 0 14px;">Yth. {{ $isi->namaPeserta }},</p>

<p style="margin:0;">{{ $isi->pembukaSebelumProgram() }}<strong>{{ $isi->judulProgram }}</strong>{{ $isi->pembukaSesudahProgram() }}</p>

@include('emails.fms.partials.rincian', ['isi' => $isi])

@if ($isi->adaSisaPelunasan())
@include('emails.fms.partials.sisa-pelunasan', ['isi' => $isi])
@endif

@if ($isi->adaKalimatUjiKompetensi())
@include('emails.fms.partials.uji-kompetensi', ['isi' => $isi])
@endif

@include('emails.fms.partials.lampiran', ['isi' => $isi])

@if ($isi->adaKontak)
@include('emails.fms.partials.kontak')
@endif

<p style="margin:26px 0 22px;">Salam,<br>
<strong>{{ config('app.name') }}</strong></p>
@endsection
