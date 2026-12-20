{{--
    Email kwitansi ke peserta (documentType KWITANSI dari FMS; umumnya pembayaran lunas). Variabel: $isi (FmsEmailIsi).

    DRAF: teks ini belum disetujui pemilik (lihat docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md). Sama dengan invoice-peserta:
    tanpa janji yang belum pasti benar, angka hanya yang sudah tercatat, isi resmi ada pada PDF terlampir.

    Aturan Markdown: JANGAN menjorok dan JANGAN menaruh baris kosong di dalam blok HTML.
--}}
<x-mail::message>
<h1>Kwitansi pembayaran Anda</h1>

<p>Yth. {{ $isi->namaPeserta }},</p>

<p>Terima kasih. Kami telah menerima pembayaran Anda untuk program {{ $isi->judulProgram }}.</p>

<p>Kwitansi terlampir pada email ini dalam format PDF. Mohon simpan sebagai bukti pembayaran Anda.</p>

@include('emails.fms.partials.rincian', ['isi' => $isi])

@include('emails.fms.partials.kontak')

<p>Salam,<br>
{{ config('app.name') }}</p>
</x-mail::message>
