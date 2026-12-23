{{--
    Email kwitansi ke peserta (documentType KWITANSI dari FMS; umumnya pembayaran lunas). Variabel: $isi (FmsEmailIsi).

    Teks email disetujui pemilik (22 Des 2026) dengan tambahan F-3: blok "Langkah berikutnya" (URL login LMS untuk program
    LMS, kabar WhatsApp untuk program lain) dan satu baris ajakan di bawah. Sama dengan invoice-peserta: tanpa promosi atau
    diskon, angka hanya yang sudah tercatat, isi resmi ada pada PDF terlampir.

    Aturan Markdown: JANGAN menjorok dan JANGAN menaruh baris kosong di dalam blok HTML.
--}}
<x-mail::message>
<h1>Kwitansi pembayaran Anda</h1>

<p>Yth. {{ $isi->namaPeserta }},</p>

<p>Terima kasih. Kami telah menerima pembayaran Anda untuk program {{ $isi->judulProgram }}.</p>

<p>Kwitansi terlampir pada email ini dalam format PDF. Mohon simpan sebagai bukti pembayaran Anda.</p>

@include('emails.fms.partials.rincian', ['isi' => $isi])

@include('emails.fms.partials.langkah-berikutnya', ['isi' => $isi])

@include('emails.fms.partials.kontak')

@if ($isi->adaAjakanRekan())
<p>{{ \App\Services\Fms\FmsEmailIsi::AJAKAN_REKAN }}</p>
@endif

<p>Salam,<br>
{{ config('app.name') }}</p>
</x-mail::message>
