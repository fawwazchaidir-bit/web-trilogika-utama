<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use Illuminate\Support\Carbon;

/**
 * Retensi data integrasi FMS (command fms:prune, harian; keputusan D8):
 *  - riwayat percobaan (fms_outbox_percobaan) lebih tua dari FMS_PERCOBAAN_RETENSI_HARI (90 hari) dihapus;
 *  - payload beku (memuat nama, email, dan telepon peserta) lebih tua dari FMS_PAYLOAD_RETENSI_HARI (365 hari) dikosongkan
 *    pada baris yang sudah TIDAK dikerjakan pengirim (SENT, NEEDS_ADMIN, IGNORED, DISMISSED). Sidik jari payload dan seluruh
 *    metadata (nomor invoice, status) tetap untuk audit. Baris PENDING/SENDING/FAILED_RETRYABLE tidak disentuh karena
 *    masih membutuhkan payload-nya untuk dikirim; "Kirim ulang" pada baris yang payload-nya sudah kosong membangunnya
 *    ulang dari data pesanan (FmsKirimUlang).
 *
 * Penghapusan berjalan per kelompok id (bukan DELETE tanpa batas) supaya tidak mengunci tabel lama di hosting bersama.
 * --dry-run hanya menghitung.
 */
final class FmsPemangkas
{
    /** Banyak baris per kelompok penghapusan. */
    public const KELOMPOK = 1000;

    public function jalankan(bool $dryRun = false): FmsRingkasan
    {
        $ringkasan = new FmsRingkasan;

        $batasPercobaan = Carbon::now()->subDays(max(1, (int) config('fms.percobaan_retensi_hari', 90)));
        $batasPayload = Carbon::now()->subDays(max(1, (int) config('fms.payload_retensi_hari', 365)));

        $ringkasan->tambah('percobaan_dihapus', $this->hapusPercobaan($batasPercobaan, $dryRun));
        $ringkasan->tambah('payload_dikosongkan', $this->kosongkanPayload($batasPayload, $dryRun));

        return $ringkasan;
    }

    private function hapusPercobaan(Carbon $batas, bool $dryRun): int
    {
        $dasar = fn () => FmsOutboxPercobaan::query()->where('created_at', '<', $batas);

        if ($dryRun) {
            return $dasar()->count();
        }

        $total = 0;

        do {
            $id = $dasar()->orderBy('id')->limit(self::KELOMPOK)->pluck('id')->all();

            if ($id === []) {
                break;
            }

            $total += FmsOutboxPercobaan::query()->whereIn('id', $id)->delete();
        } while (count($id) === self::KELOMPOK);

        return $total;
    }

    private function kosongkanPayload(Carbon $batas, bool $dryRun): int
    {
        $dasar = fn () => FmsOutbox::query()
            ->whereNotNull('payload')
            ->where('created_at', '<', $batas)
            ->whereIn('status_sinkron', [FmsOutbox::SENT, FmsOutbox::NEEDS_ADMIN, FmsOutbox::IGNORED, FmsOutbox::DISMISSED]);

        if ($dryRun) {
            return $dasar()->count();
        }

        $total = 0;

        do {
            $id = $dasar()->orderBy('id')->limit(self::KELOMPOK)->pluck('id')->all();

            if ($id === []) {
                break;
            }

            $total += FmsOutbox::query()->whereIn('id', $id)->update(['payload' => null]);
        } while (count($id) === self::KELOMPOK);

        return $total;
    }
}
