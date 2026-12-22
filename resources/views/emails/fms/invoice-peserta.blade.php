{{--
    Email invoice ke peserta (documentType INVOICE dari FMS; umumnya pembayaran DP). Variabel: $isi (FmsEmailIsi).

    DRAF: teks ini belum disetujui pemilik (lihat docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md). Sengaja tanpa janji yang belum
    pasti benar: tidak menyebut sisa tagihan, tanggal pelunasan, akses belajar, atau sertifikat. Angka yang tampil hanya
    yang sudah tercatat (nominal, biaya layanan, tanggal bayar); isi resmi ada pada PDF terlampir.

    Aturan Markdown: JANGAN menjorok (indentasi 4 spasi menjadi blok kode) dan JANGAN menaruh baris kosong di dalam blok HTML.
    Nilai dinamis hanya boleh berada di dalam blok HTML yang di-escape (lihat partials/rincian).
--}}
<x-mail::message>
<h1>Invoice pembayaran Anda</h1>

<p>Yth. {{ $isi->namaPeserta }},</p>

<p>Terima kasih telah mendaftar di {{ config('app.name') }}. Kami telah menerima pembayaran Anda untuk program {{ $isi->judulProgram }}.</p>

<p>Invoice terlampir pada email ini dalam format PDF. Mohon simpan sebagai arsip Anda.</p>

@include('emails.fms.partials.rincian', ['isi' => $isi])

@include('emails.fms.partials.kontak')

<p>Salam,<br>
{{ config('app.name') }}</p>
</x-mail::message>
