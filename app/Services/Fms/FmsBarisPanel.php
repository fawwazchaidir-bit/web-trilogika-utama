<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;

/**
 * Model baca satu baris outbox untuk panel FMS di detail pesanan: baris itu sendiri, riwayat percobaan terbaru, penjelasan
 * Indonesia untuk alasan berhentinya, peringatan baca-saja (D6), dan tombol mana yang boleh tampil untuk pengguna ini.
 * Nilai murni; dibuat FmsPanel. Isinya tidak pernah memuat payload.
 */
final class FmsBarisPanel
{
    /**
     * @param  list<array{waktu: ?\Carbon\CarbonInterface, tipe: string, http: ?int, kode: ?string, reason: ?string, request_id: ?string, durasi_ms: ?int, ringkasan: ?string, oleh: ?string}>  $riwayat
     * @param  list<string>  $peringatan
     * @param  array{kirim_ulang: bool, bangun_ulang: bool, email_ulang: bool, tandai_selesai: bool, perbaiki_email: bool}  $boleh
     */
    public function __construct(
        public readonly FmsOutbox $baris,
        public readonly array $riwayat,
        public readonly array $peringatan,
        public readonly array $boleh,
        /** Penjelasan Indonesia untuk alasan berhentinya sinkron (kosong bila tidak ada alasan). */
        public readonly string $penjelasan,
        /** FmsAlasan::PERBAIKI_* (siapa yang memperbaiki), atau null bila tidak ada alasan. */
        public readonly ?string $perbaikan,
        public readonly bool $disarankanBangunUlang,
        /** Payload beku sudah terbentuk? (payload sendiri tidak pernah dibawa ke tampilan) */
        public readonly bool $adaPayload,
    ) {}

    /** Ada tombol yang tampil untuk pengguna ini? */
    public function adaAksi(): bool
    {
        return in_array(true, $this->boleh, true);
    }
}
