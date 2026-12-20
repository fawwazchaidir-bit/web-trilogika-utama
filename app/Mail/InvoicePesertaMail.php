<?php

namespace App\Mail;

use App\Services\Fms\FmsEmailIsi;
use App\Services\Fms\FmsPdf;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Email invoice atau kwitansi ke peserta setelah pembayarannya tercatat di FMS (fms:kirim-email). Dua templat Markdown:
 * invoice-peserta (documentType INVOICE, biasanya pembayaran DP) dan kwitansi-peserta (documentType KWITANSI, biasanya
 * pembayaran lunas). Yang menentukan templat adalah jenis dokumen pada PDF yang diambil dari FMS, BUKAN jenis pembayaran
 * di web: FMS yang tahu apakah invoicenya sudah lunas (kontrak v1.1 §9.4).
 *
 * Pengirim = MAIL_FROM_ADDRESS (bawaan Laravel), Reply-To = CONTACT_EMAIL (config/contact.php), tanpa BCC. Tema dan logo
 * memakai resources/views/vendor/mail yang sudah ada. PDF dilampirkan dari memori (Attachment::fromData): tidak pernah
 * ditulis ke disk maupun database. Email ini TIDAK diantrekan (tidak ada worker antrean; pengirimnya command terjadwal).
 *
 * DRAF: teks templat belum disetujui pemilik. Lihat docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md sebelum FMS_EMAIL_ENABLED=true.
 */
class InvoicePesertaMail extends Mailable
{
    public const VIEW_INVOICE = 'emails.fms.invoice-peserta';

    public const VIEW_KWITANSI = 'emails.fms.kwitansi-peserta';

    public const VIEW_TEKS = 'emails.fms.teks-peserta';

    public function __construct(public readonly FmsEmailIsi $isi, public readonly FmsPdf $pdf) {}

    public function envelope(): Envelope
    {
        $balasan = trim((string) config('contact.email'));

        // CONTACT_EMAIL yang salah tulis tidak boleh menggagalkan email peserta (atau, lebih buruk, terbaca sebagai alamat
        // peserta yang ditolak): tanpa Reply-To yang sah, email tetap terkirim tanpa header itu.
        return new Envelope(
            replyTo: filter_var($balasan, FILTER_VALIDATE_EMAIL) !== false ? [new Address($balasan, (string) config('app.name'))] : [],
            subject: $this->isi->subjek(),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: $this->isi->kwitansi() ? self::VIEW_KWITANSI : self::VIEW_INVOICE,
            text: self::VIEW_TEKS,
            with: ['isi' => $this->isi],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->pdf->isi, $this->pdf->namaBerkas)->withMime('application/pdf'),
        ];
    }
}
