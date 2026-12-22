<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Retensi data integrasi FMS (command fms:prune, harian; keputusan pemilik D8, 22 Des 2026):
 *  - riwayat percobaan (fms_outbox_percobaan) lebih tua dari FMS_PERCOBAAN_RETENSI_HARI (90 hari sejak dicatat) dihapus;
 *  - payload beku (memuat nama, email, dan telepon peserta) dikosongkan FMS_PAYLOAD_RETENSI_HARI (90 hari, sama dengan LMS)
 *    SETELAH baris mencapai status akhir, bukan sejak dibuat. Hanya tiga status akhir yang dipangkas: SENT, DISMISSED, dan
 *    IGNORED. Sidik jari payload (payload_sha256), nomor dokumen, status, dan seluruh waktu tetap permanen untuk audit.
 *
 * BARIS YANG BELUM SELESAI TIDAK PERNAH DIPANGKAS, berumur berapa pun: PENDING, SENDING, FAILED_RETRYABLE (masih dikirim
 * pengirim, yang membutuhkan payload-nya) dan NEEDS_ADMIN, termasuk yang dieskalasi galat program (GALAT_PROGRAM). NEEDS_ADMIN
 * menunggu manusia: payload-nya masih dibutuhkan "Kirim ulang" dan fms:periksa-status, dan baris yang dibiarkan berbulan-bulan
 * justru yang paling perlu terlihat. Baris itu baru dipangkas setelah ditangani: terkirim (SENT), ditandai ditangani manual
 * (DISMISSED), atau diabaikan (IGNORED), lalu 90 hari kemudian.
 *
 * PENANDA WAKTU "STATUS AKHIR" memakai kolom yang sudah ada (tanpa migrasi), dipilih per status karena hanya penanda yang
 * TIDAK BERUBAH lagi setelah baris mencapai status itu yang boleh menjadi jam masa simpan; penanda yang terus diperbarui
 * pekerjaan terjadwal akan mengundur jam itu tanpa akhir:
 *  - SENT: sent_at. Ditulis sekali, di UPDATE yang memindahkan baris ke SENT (FmsOutboxPenulis::tandaiTerkirim; dipakai
 *    pengirim dan pemeriksa status). SENT tidak punya jalan keluar (FmsKirimUlang tidak menerimanya) dan tidak ada penulis
 *    lain ke sent_at. Email (fms:kirim-email, kirim ulang email) hanya menulis kolom email_* dan updated_at, jadi updated_at
 *    TIDAK dipakai untuk SENT.
 *  - DISMISSED: diselesaikan_at. Ditulis sekali di UPDATE "Tandai ditangani manual" (FmsPenanganan::tandaiSelesai). DISMISSED
 *    final: kirim ulang, pengirim, pemeriksa status, dan pengirim email tidak menyentuhnya.
 *  - IGNORED: updated_at, karena tidak ada kolom waktu khusus. Baris masuk IGNORED lewat query Eloquent (updated_at = saat
 *    masuk), dan sesudahnya tidak ada penulis terjadwal yang menyentuhnya (pemeriksa status hanya NEEDS_ADMIN, pengirim email
 *    hanya SENT); satu-satunya jalan keluar adalah "Kirim ulang" oleh admin, yang memindahkannya ke PENDING. Pemangkas sendiri
 *    tidak menyentuh updated_at (hanya payload).
 *  - Bila kolom penanda kosong (tidak seharusnya terjadi: ditulis bersama perpindahan statusnya), dipakai created_at supaya
 *    data pribadi tidak tertahan selamanya.
 *
 * Catatan perubahan: sebelumnya (PR #66) payload SENT, NEEDS_ADMIN, IGNORED, dan DISMISSED dikosongkan 365 hari SEJAK DIBUAT
 * (created_at). Kini 90 hari setelah status akhir dan NEEDS_ADMIN dikecualikan.
 *
 * Payload TIDAK dibutuhkan email: FmsPengirimEmail membaca pesanan, buku, dan PDF dari FMS, bukan payload. Karena itu baris
 * SENT yang emailnya belum selesai tetap dipangkas menurut status sinkronnya, dan "Kirim ulang email" tetap berjalan sesudahnya.
 * "Kirim ulang" pada baris IGNORED yang payload-nya sudah kosong membangunnya ulang dari data pesanan (FmsKirimUlang).
 *
 * Penghapusan berjalan per kelompok id (bukan DELETE tanpa batas) supaya tidak mengunci tabel lama di hosting bersama.
 * Pengosongan hanya menulis kolom payload (updated_at tidak ikut bergeser ke waktu pemangkasan) dan mengulang syarat penanda
 * di dalam UPDATE-nya, jadi baris yang berubah di antara pemilihan id dan penulisan tidak ikut dikosongkan. Pemangkasan
 * idempoten: baris yang payload-nya sudah kosong tidak dipilih lagi. --dry-run hanya menghitung.
 */
final class FmsPemangkas
{
    /** Banyak baris per kelompok penghapusan. */
    public const KELOMPOK = 1000;

    public function jalankan(bool $dryRun = false): FmsRingkasan
    {
        $ringkasan = new FmsRingkasan;

        $batasPercobaan = Carbon::now()->subDays(max(1, (int) config('fms.percobaan_retensi_hari', 90)));
        $batasPayload = Carbon::now()->subDays(max(1, (int) config('fms.payload_retensi_hari', 90)));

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

            // toBase(): hanya kolom payload yang berubah. updated_at (penanda masa simpan IGNORED, sekaligus waktu
            // "Diperbarui" di halaman Sinkron FMS) tidak boleh bergeser ke waktu pemangkasan.
            $total += $dasar()->whereIn('id', $id)->toBase()->update(['payload' => null]);
        } while (count($id) === self::KELOMPOK);

        return $total;
    }

    /**
     * Baris berstatus akhir (SENT, DISMISSED, IGNORED) yang masih menyimpan payload dan penanda waktu status akhirnya (lihat
     * docblock kelas) sudah lebih tua dari $batas. Status lain tidak pernah cocok. Perbandingan tegas (<): baris yang tepat
     * berumur batas belum dikosongkan. COALESCE ke created_at adalah cadangan untuk penanda yang kosong. SQL portabel
     * MySQL/MariaDB dan SQLite.
     *
     * @return Builder<FmsOutbox>
     */
    private function payloadLewatRetensi(Carbon $batas): Builder
    {
        return FmsOutbox::query()
            ->whereNotNull('payload')
            ->where(function (Builder $q) use ($batas) {
                $q->where(fn (Builder $s) => $s->where('status_sinkron', FmsOutbox::SENT)->whereRaw('COALESCE(sent_at, created_at) < ?', [$batas]))
                    ->orWhere(fn (Builder $s) => $s->where('status_sinkron', FmsOutbox::DISMISSED)->whereRaw('COALESCE(diselesaikan_at, created_at) < ?', [$batas]))
                    ->orWhere(fn (Builder $s) => $s->where('status_sinkron', FmsOutbox::IGNORED)->whereRaw('COALESCE(updated_at, created_at) < ?', [$batas]));
            });
    }
}
