{{--
    Email "Pendaftaran Anda terkonfirmasi" untuk KWITANSI (documentType KWITANSI dari FMS; umumnya pembayaran lunas). Variabel:
    $isi (FmsEmailIsi). Teks mengikuti B2 (disetujui pemilik 31 Des 2026): judul, pembuka, rincian dengan "Status kepesertaan:
    Terkonfirmasi – lunas", blok "Langkah berikutnya" (F-3b, tidak berubah), kalimat lampiran, kontak, satu baris ajakan, dan salam.
    Kalimat Uji Kompetensi TIDAK PERNAH tampil di email lunas. Sama dengan invoice-peserta: tanpa promosi atau diskon, angka hanya
    yang sudah tercatat, isi resmi ada pada PDF terlampir.

    Tata letak: emails.fms.layout (HTML tabel, gaya inline, bukan Markdown). Nilai dinamis hanya lewat {{ }} (di-escape).
--}}
@extends('emails.fms.layout')

@section('isi')
<p style="margin:0 0 14px;">Yth. {{ $isi->namaPeserta }},</p>

<p style="margin:0;">{{ $isi->pembukaSebelumProgram() }}<strong>{{ $isi->judulProgram }}</strong>{{ $isi->pembukaSesudahProgram() }}</p>

@include('emails.fms.partials.rincian', ['isi' => $isi])

@include('emails.fms.partials.langkah-berikutnya', ['isi' => $isi])

@include('emails.fms.partials.lampiran', ['isi' => $isi])

@if ($isi->adaKontak)
@include('emails.fms.partials.kontak')
@endif

@if ($isi->adaAjakanRekan())
<div style="height:22px;line-height:22px;font-size:22px;mso-line-height-rule:exactly;">&nbsp;</div>
<p style="margin:0;padding:14px 18px;font-size:15px;line-height:24px;color:#2b2522;background-color:#f3eeeb;border-radius:10px;">{{ \App\Services\Fms\FmsEmailIsi::AJAKAN_REKAN }}</p>
@endif

<p style="margin:26px 0 22px;">Salam,<br>
<strong>{{ config('app.name') }}</strong></p>
@endsection
