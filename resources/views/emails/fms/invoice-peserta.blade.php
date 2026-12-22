{{--
    Email invoice ke peserta (documentType INVOICE dari FMS; umumnya pembayaran DP). Variabel: $isi (FmsEmailIsi).

    Teks email disetujui pemilik (22 Des 2026) dengan tambahan F-3: pada invoice DP ada blok sisa pembayaran, batas
    pelunasan, dan tombol WhatsApp admin (partials/sisa-pelunasan). Tetap tanpa janji yang belum pasti benar: tidak
    menyebut akses belajar atau sertifikat, dan tanpa promosi atau diskon. Angka lain yang tampil hanya yang sudah
    tercatat (nominal, biaya layanan, tanggal bayar); isi resmi ada pada PDF terlampir.

    Aturan Markdown: JANGAN menjorok (indentasi 4 spasi menjadi blok kode) dan JANGAN menaruh baris kosong di dalam blok HTML.
    Nilai dinamis hanya boleh berada di dalam blok HTML yang di-escape (lihat partials/rincian).
--}}
<x-mail::message>
<h1>Invoice pembayaran Anda</h1>

<p>Yth. {{ $isi->namaPeserta }},</p>

<p>Terima kasih telah mendaftar di {{ config('app.name') }}. Kami telah menerima pembayaran Anda untuk program {{ $isi->judulProgram }}.</p>

<p>Invoice terlampir pada email ini dalam format PDF. Mohon simpan sebagai arsip Anda.</p>

@include('emails.fms.partials.rincian', ['isi' => $isi])

@if ($isi->adaSisaPelunasan())
@include('emails.fms.partials.sisa-pelunasan', ['isi' => $isi])
@endif

@include('emails.fms.partials.kontak')

<p>Salam,<br>
{{ config('app.name') }}</p>
</x-mail::message>
