<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;

/**
 * Hasil FmsPayloadBuilder: payload JSON beku yang siap dikirim, ATAU alasan mengapa payload tidak boleh dikirim dan
 * butuh tindakan admin. Nilai pada pesan TIDAK pernah memuat data pribadi peserta (mis. alamat email yang salah
 * tidak disebut), karena pesan disimpan di outbox dan tampil di halaman admin.
 */
final class FmsPayloadHasil
{
    // Alasan lokal (kolom fms_outbox.alasan) untuk data yang tidak lolos validasi sebelum dikirim.
    public const EMAIL_TIDAK_VALID = 'EMAIL_TIDAK_VALID';

    public const NAMA_TIDAK_VALID = 'NAMA_TIDAK_VALID';

    public const DATA_TIDAK_LENGKAP = 'DATA_TIDAK_LENGKAP';

    public const HARGA_TIDAK_VALID = 'HARGA_TIDAK_VALID';

    public const ID_TIDAK_VALID = 'ID_TIDAK_VALID';

    public const JENIS_TIDAK_DIDUKUNG = 'JENIS_TIDAK_DIDUKUNG';

    /**
     * Pembayaran kartu berstatus capture, tetapi fraud_status Midtrans tidak diketahui (kontrak v1.2, keputusan #113: FMS
     * hanya menerima capture bila fraudStatus = accept dan tidak menganggap "tanpa kabar" sebagai accept, jadi web pun
     * tidak boleh menebaknya).
     */
    public const FRAUD_STATUS_TIDAK_DIKETAHUI = 'FRAUD_STATUS_TIDAK_DIKETAHUI';

    /**
     * Pembayaran kartu berstatus capture dengan fraud_status Midtrans challenge atau deny (keputusan CEO 24 Des 2026, K6
     * Opsi 2; kontrak v1.2 §7: FMS hanya menerima capture bila fraudStatus = accept). Web menahannya: tanpa payload, status
     * NEEDS_ADMIN, nol permintaan ke FMS. Pemulihan lewat "Bangun ulang & kirim" setelah Midtrans memutuskan (accept
     * atau settlement); bila tetap deny atau dibatalkan, admin mengoreksi status lunas pesanan di web (tidak otomatis)
     * lalu menandai ditangani manual. Berbeda dengan FRAUD_STATUS_TIDAK_DIKETAHUI: di sini nilainya DIKETAHUI.
     */
    public const FRAUD_BELUM_ACCEPT = 'FRAUD_BELUM_ACCEPT';

    private function __construct(
        public readonly string $eventId,
        public readonly string $orderUuid,
        public readonly ?string $json,
        public readonly ?string $alasan,
        public readonly ?string $pesan,
    ) {}

    public static function siap(string $eventId, string $orderUuid, string $json): self
    {
        return new self($eventId, $orderUuid, $json, null, null);
    }

    public static function perluTindakan(string $eventId, string $orderUuid, string $alasan, string $pesan): self
    {
        return new self($eventId, $orderUuid, null, $alasan, $pesan);
    }

    public function siapKirim(): bool
    {
        return $this->json !== null;
    }

    /** Status sinkron awal baris outbox: PENDING bila siap kirim, NEEDS_ADMIN bila tidak. */
    public function statusAwal(): string
    {
        return $this->siapKirim() ? FmsOutbox::PENDING : FmsOutbox::NEEDS_ADMIN;
    }

    /** SHA-256 heksa string JSON beku (deteksi perubahan atau kerusakan), null bila tidak ada payload. */
    public function sha256(): ?string
    {
        return $this->json === null ? null : hash('sha256', $this->json);
    }

    /** Payload sebagai larik (untuk tes dan tampilan); null bila tidak ada payload. */
    public function data(): ?array
    {
        return $this->json === null ? null : json_decode($this->json, true);
    }
}
