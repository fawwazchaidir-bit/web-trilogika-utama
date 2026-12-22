<?php

namespace App\Services\Fms;

/**
 * Hasil FmsClient::ambilPdf: PDF yang sudah diverifikasi, ATAU alasan mengapa tidak ada PDF yang boleh dikirim. Pengirim
 * email tidak pernah melampirkan apa pun selain $pdf yang lolos verifikasi.
 *
 * Alasan ($galat):
 *  - BELUM_ADA : FMS menjawab 404 (invoice belum ada; belum waktunya email).
 *  - GAGAL_HTTP: bukan 200 (gangguan, otentikasi, batas laju); lihat $respons untuk status dan sebab sementara/permanen.
 *  - RUSAK     : 200 tetapi isinya tidak lolos verifikasi (base64 rusak, sha256 tidak cocok, bukan PDF, kosong, terlalu besar,
 *                jenis dokumen tidak dikenal). Jangan dikirim; coba lagi nanti.
 */
final class FmsPdfHasil
{
    public const BELUM_ADA = 'BELUM_ADA';

    public const GAGAL_HTTP = 'GAGAL_HTTP';

    public const RUSAK = 'RUSAK';

    /** Batas ukuran PDF setelah decode (byte). PDF invoice bernilai puluhan hingga beberapa ratus KB. */
    public const MAKS_BYTE = 8 * 1024 * 1024;

    public const JENIS_DOKUMEN = ['INVOICE', 'KWITANSI'];

    private function __construct(
        public readonly FmsResponse $respons,
        public readonly ?FmsPdf $pdf,
        public readonly ?string $galat,
        public readonly ?string $detail,
    ) {}

    public function berhasil(): bool
    {
        return $this->pdf !== null;
    }

    /** Verifikasi respons GET .../pdf (kontrak v1.1 §5.3). */
    public static function dariRespons(FmsResponse $respons): self
    {
        if ($respons->status === 404) {
            return new self($respons, null, self::BELUM_ADA, 'FMS belum punya invoice untuk pesanan ini.');
        }

        if (! $respons->berhasil()) {
            return new self($respons, null, self::GAGAL_HTTP, $respons->jaringanGagal ? 'Tidak ada jawaban dari FMS.' : 'FMS menjawab HTTP '.$respons->status.'.');
        }

        $data = $respons->data();

        if ($data === null) {
            return self::rusak($respons, 'Balasan FMS tidak memuat data PDF.');
        }

        $base64 = $data['contentBase64'] ?? null;

        if (! is_string($base64) || $base64 === '' || strlen($base64) > (int) (self::MAKS_BYTE * 4 / 3) + 16) {
            return self::rusak($respons, 'Isi PDF kosong atau melebihi batas ukuran.');
        }

        $isi = base64_decode($base64, true);

        if ($isi === false || $isi === '') {
            return self::rusak($respons, 'Isi PDF bukan base64 yang sah.');
        }

        if (strlen($isi) > self::MAKS_BYTE) {
            return self::rusak($respons, 'PDF melebihi batas ukuran.');
        }

        if (! str_starts_with($isi, '%PDF')) {
            return self::rusak($respons, 'Isi bukan berkas PDF.');
        }

        $hash = strtolower(trim((string) ($data['sha256'] ?? '')));

        if (preg_match('/^[0-9a-f]{64}\z/', $hash) !== 1 || ! hash_equals($hash, hash('sha256', $isi))) {
            return self::rusak($respons, 'Sidik jari PDF tidak cocok dengan yang dinyatakan FMS.');
        }

        $jenis = strtoupper(trim((string) ($data['documentType'] ?? '')));

        if (! in_array($jenis, self::JENIS_DOKUMEN, true)) {
            return self::rusak($respons, 'Jenis dokumen PDF tidak dikenal.');
        }

        return new self($respons, new FmsPdf(
            $isi,
            self::namaAman($data['filename'] ?? null, $jenis),
            $jenis,
            FmsOutboxPenulis::teks($data['invoiceNumber'] ?? null, 60),
            FmsOutboxPenulis::teks($data['paymentStatus'] ?? null, 20),
            $hash,
        ), null, null);
    }

    /**
     * Nama lampiran aman: hanya nama berkas (tanpa path), karakter selain A-Z a-z 0-9 . _ - diganti garis bawah, berakhiran
     * .pdf. Nama kosong atau tidak waras menjadi Invoice.pdf / Kwitansi.pdf.
     */
    public static function namaAman(mixed $nama, string $jenisDokumen): string
    {
        $bawaan = ($jenisDokumen === 'KWITANSI' ? 'Kwitansi' : 'Invoice').'.pdf';

        if (! is_string($nama)) {
            return $bawaan;
        }

        $nama = basename(str_replace('\\', '/', $nama));
        $nama = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $nama);
        $nama = trim($nama, '._');

        if ($nama === '' || preg_match('/[A-Za-z0-9]/', $nama) !== 1) {
            return $bawaan;
        }

        $nama = (string) preg_replace('/\.pdf\z/i', '', $nama);

        return mb_substr($nama, 0, 120).'.pdf';
    }

    private static function rusak(FmsResponse $respons, string $detail): self
    {
        return new self($respons, null, self::RUSAK, $detail);
    }
}
