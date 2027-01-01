<?php

namespace App\Services\Fms;

/**
 * PDF invoice/kwitansi dari FMS yang SUDAH diverifikasi (FmsPdfHasil::dariRespons): base64 dibuka ketat, sha256 cocok
 * dengan yang dinyatakan FMS, berawalan %PDF, dan ukurannya di bawah batas. Nama berkas sudah dibersihkan (aman sebagai
 * nama lampiran email). Hanya hidup di memori: tidak pernah ditulis ke disk maupun database, dan sengaja tidak punya
 * representasi teks (var_dump/log tidak membocorkan isinya).
 */
final class FmsPdf
{
    public function __construct(
        public readonly string $isi,
        public readonly string $namaBerkas,
        /** INVOICE atau KWITANSI (menentukan subjek dan templat email, BUKAN jenis pembayaran dp/penuh). */
        public readonly string $jenisDokumen,
        public readonly ?string $nomorInvoice,
        public readonly ?string $statusPembayaran,
        public readonly string $sha256,
    ) {}

    public function ukuran(): int
    {
        return strlen($this->isi);
    }

    public function __debugInfo(): array
    {
        return [
            'namaBerkas' => $this->namaBerkas,
            'jenisDokumen' => $this->jenisDokumen,
            'nomorInvoice' => $this->nomorInvoice,
            'ukuran' => $this->ukuran(),
            'sha256' => $this->sha256,
        ];
    }
}
