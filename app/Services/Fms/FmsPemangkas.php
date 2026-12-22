<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Retensi data integrasi FMS (command fms:prune, harian; keputusan pemilik D8, 22 Des 2026):
 *  - riwayat percobaan (fms_outbox_percobaan) lebih tua dari FMS_PERCOBAAN_RETENSI_HARI (90 hari sejak dicatat) dihapus;
 *  - payload beku (memuat nama, email, dan telepon peserta) dikosongkan bila baris lebih tua dari FMS_PAYLOAD_RETENSI_HARI
 *    (90 hari, sama dengan LMS) SEJAK DIBUAT (created_at), dan hanya pada tiga status akhir: SENT, DISMISSED, dan IGNORED.
 *    Sidik jari payload (payload_sha256), nomor dokumen, status, dan seluruh waktu tetap permanen untuk audit.
 *
 * BARIS YANG BELUM SELESAI TIDAK PERNAH DIPANGKAS, berumur berapa pun: PENDING, SENDING, FAILED_RETRYABLE (masih dikirim
 * pengirim, yang membutuhkan payload-nya) dan NEEDS_ADMIN, termasuk yang dieskalasi galat program (GALAT_PROGRAM). NEEDS_ADMIN
 * menunggu manusia: payload-nya masih dibutuhkan "Kirim ulang" dan fms:periksa-status, dan baris yang dibiarkan berbulan-bulan
 * justru yang paling perlu terlihat. Begitu ditangani (terkirim, ditandai ditangani manual, atau diabaikan), barisnya ikut aturan
 * status akhir di atas pada pemangkasan berikutnya.
 *
 * JAMNYA created_at, bukan penanda status akhir. Spesifikasi F-5 hanya menurunkan angka retensi dan mengecualikan baris yang
 * belum selesai ("perilaku fms:prune tidak berubah"); jam "sejak dibuat" itu sama dengan PR #66 dan paling hemat data pribadi:
 * payload tidak pernah tertahan lebih dari 90 hari sejak dibuat kecuali selama barisnya masih belum selesai. Tafsiran lain
 * ("90 hari setelah status akhir", memakai sent_at, diselesaikan_at, atau updated_at) menahan nama, email, dan telepon peserta
 * sampai ratusan hari bagi baris yang macet lalu selesai, dan itu keputusan produk yang belum diambil pemilik.
 *
 * Payload TIDAK dibutuhkan email: FmsPengirimEmail membaca pesanan, buku, dan PDF dari FMS, bukan payload. Karena itu baris
 * SENT yang emailnya belum selesai tetap dipangkas menurut status sinkronnya, dan "Kirim ulang email" tetap berjalan sesudahnya.
 * "Kirim ulang" pada baris IGNORED yang payload-nya sudah kosong membangunnya ulang dari data pesanan (FmsKirimUlang).
 *
 * Penghapusan dan pengosongan berjalan per kelompok id (bukan satu pernyataan tanpa batas) supaya tidak mengunci tabel lama di
 * hosting bersama. Pengosongan hanya menulis kolom payload (updated_at tidak ikut bergeser ke waktu pemangkasan) dan mengulang
 * syarat status dan umur di dalam UPDATE-nya, jadi baris yang berubah di antara pemilihan id dan penulisan tidak ikut dikosongkan.
 * Pemangkasan idempoten: baris yang payload-nya sudah kosong tidak dipilih lagi. --dry-run hanya menghitung.
 */
final class FmsPemangkas
{
    /** Banyak baris per kelompok penghapusan. */
    public const KELOMPOK = 1000;

    public function jalankan(bool $dryRun = false): FmsRingkasan
    {
        $ringkasan = new FmsRingkasan;

        $konfigurasi = new FmsKonfigurasi;

        $batasPercobaan = Carbon::now()->subDays($konfigurasi->percobaanRetensiHari());
        $batasPayload = Carbon::now()->subDays($konfigurasi->payloadRetensiHari());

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
        $dasar = fn () => $this->payloadLewatRetensi($batas);

        if ($dryRun) {
            return $dasar()->count();
        }

        $total = 0;

        do {
            $id = $dasar()->orderBy('id')->limit(self::KELOMPOK)->pluck('id')->all();

            if ($id === []) {
                break;
            }

            // toBase(): hanya kolom payload yang berubah. updated_at (waktu "Diperbarui" di halaman Sinkron FMS) tidak boleh
            // bergeser ke waktu pemangkasan.
            $total += $dasar()->whereIn('id', $id)->toBase()->update(['payload' => null]);
        } while (count($id) === self::KELOMPOK);

        return $total;
    }

    /**
     * Baris berstatus akhir (SENT, DISMISSED, IGNORED) yang masih menyimpan payload dan dibuat sebelum $batas. Status lain
     * (PENDING, SENDING, FAILED_RETRYABLE, NEEDS_ADMIN) tidak pernah cocok. Perbandingan tegas (<): baris yang tepat berumur
     * batas belum dikosongkan.
     *
     * @return Builder<FmsOutbox>
     */
    private function payloadLewatRetensi(Carbon $batas): Builder
    {
        return FmsOutbox::query()
            ->whereNotNull('payload')
            ->where('created_at', '<', $batas)
            ->whereIn('status_sinkron', [FmsOutbox::SENT, FmsOutbox::DISMISSED, FmsOutbox::IGNORED]);
    }
}
