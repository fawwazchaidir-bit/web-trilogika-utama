<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use App\Support\Rupiah;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Model baca panel "Sinkron FMS" di halaman detail pesanan admin. HANYA MEMBACA: tidak menulis, tidak memanggil FMS, dan
 * tidak pernah membawa payload (data pribadi) ke tampilan. Jumlah query konstan (baris outbox, riwayat, buku pembayaran,
 * nama pelaku) berapa pun jumlah baris dan percobaan.
 *
 * TAMPIL bila sakelar FMS_ENABLED menyala, atau pesanan ini punya baris outbox (riwayat tetap terlihat walau sakelar
 * sudah dimatikan). Dengan bawaan (mati) dan tanpa baris, panel tidak tampil sama sekali. Pembacaan baris dibungkus
 * try/catch: pada jendela antara kode baru terpasang dan `migrate` (tabel belum ada) halaman detail tidak boleh menjadi 500.
 *
 * PERINGATAN BACA-SAJA (keputusan D6, default yang dipakai): sesudah sebuah pembayaran tercatat di FMS (SENT), perubahan
 * ledger web berikutnya TIDAK diteruskan ke FMS di fase 1 dan juga TIDAK diblokir. Panel menandainya supaya admin memberi
 * tahu Finance: pembayaran sumber di-void, refund, pelunasan manual yang dicatat sesudahnya, atau tagihan pesanan berubah
 * dari yang dilaporkan (mis. "anggap lunas"). Perhitungannya dari data yang sudah ada; tidak ada penulisan dari
 * PembayaranService.
 */
final class FmsPanel
{
    /** Banyak baris riwayat per baris outbox yang ditampilkan. */
    public const MAKS_RIWAYAT = 15;

    /**
     * @param  Collection<int, FmsBarisPanel>  $baris
     * @param  list<string>  $catatanKonfigurasi  nama kunci env yang belum beres (bukan nilainya)
     */
    private function __construct(
        public readonly bool $tampil,
        public readonly bool $sakelarMenyala,
        public readonly bool $emailMenyala,
        public readonly array $catatanKonfigurasi,
        public readonly Collection $baris,
    ) {}

    public static function untuk(PesanProgram $pesanan, ?User $pengguna): self
    {
        $konfigurasi = new FmsKonfigurasi;
        $sakelar = $konfigurasi->diaktifkan();
        $email = $konfigurasi->emailDiaktifkan();
        $rows = self::muatBaris($pesanan);

        if (! $sakelar && $rows->isEmpty()) {
            return new self(false, false, $email, [], collect());
        }

        $kurang = $sakelar ? $konfigurasi->kekurangan() : [];

        if ($rows->isEmpty()) {
            return new self(true, $sakelar, $email, $kurang, collect());
        }

        $buku = PembayaranPesanan::query()
            ->where('pesan_program_id', $pesanan->getKey())
            ->get(['id', 'pesan_program_id', 'jenis', 'sumber', 'nominal', 'dibatalkan_at', 'created_at']);

        $riwayat = self::muatRiwayat($rows->pluck('id')->all());
        $pelaku = self::muatNamaPelaku($riwayat);
        $berjalan = $sakelar && $kurang === [];

        $baris = $rows->map(fn (FmsOutbox $b) => new FmsBarisPanel(
            baris: $b,
            riwayat: $riwayat->get($b->getKey(), collect())->map(fn (FmsOutboxPercobaan $p) => [
                'waktu' => $p->created_at,
                'tipe' => (string) $p->tipe,
                'http' => $p->http_status,
                'kode' => $p->kode,
                'reason' => $p->reason,
                'request_id' => $p->fms_request_id,
                'durasi_ms' => $p->durasi_ms,
                'ringkasan' => $p->ringkasan,
                'oleh' => $p->oleh !== null ? ($pelaku[$p->oleh] ?? 'Pengguna #'.$p->oleh) : null,
            ])->values()->all(),
            peringatan: self::peringatan($b, $pesanan, $buku),
            boleh: self::boleh($b, $b->payload !== null, $pesanan->trashed(), $pengguna, $berjalan, $email),
            penjelasan: $b->alasan !== null ? FmsAlasan::pesan($b->alasan) : '',
            perbaikan: $b->alasan !== null ? FmsAlasan::perbaikan($b->alasan) : null,
            disarankanBangunUlang: FmsAlasan::disarankanBangunUlang($b->alasan),
            adaPayload: $b->payload !== null,
        ))->values();

        return new self(true, $sakelar, $email, $kurang, $baris);
    }

    /** @return Collection<int, FmsOutbox> */
    private static function muatBaris(PesanProgram $pesanan): Collection
    {
        try {
            return FmsOutbox::query()->where('pesan_program_id', $pesanan->getKey())->orderBy('id')->get();
        } catch (Throwable) {
            return collect();
        }
    }

    /**
     * Riwayat terbaru per baris, dikelompokkan menurut baris outbox (satu query untuk semua baris).
     *
     * @param  list<int>  $idBaris
     * @return Collection<int, Collection<int, FmsOutboxPercobaan>>
     */
    private static function muatRiwayat(array $idBaris): Collection
    {
        return FmsOutboxPercobaan::query()
            ->whereIn('fms_outbox_id', $idBaris)
            ->orderByDesc('id')
            ->limit(self::MAKS_RIWAYAT * max(1, count($idBaris)))
            ->get()
            ->groupBy('fms_outbox_id')
            ->map(fn (Collection $kelompok) => $kelompok->take(self::MAKS_RIWAYAT)->values());
    }

    /**
     * @param  Collection<int, Collection<int, FmsOutboxPercobaan>>  $riwayat
     * @return array<int, string>
     */
    private static function muatNamaPelaku(Collection $riwayat): array
    {
        $id = $riwayat->flatten(1)->pluck('oleh')->filter()->unique()->values()->all();

        return $id === [] ? [] : User::query()->whereIn('id', $id)->pluck('name', 'id')->all();
    }

    /**
     * Tombol yang boleh tampil: gabungan wewenang peran, keadaan baris, dan kesiapan integrasi. Server tetap memeriksa sendiri
     * di FmsPenanganan dan Form Request; ini hanya kenyamanan agar tombol yang pasti ditolak tidak muncul. Dipakai juga
     * halaman daftar "Sinkron FMS" (yang tidak memuat payload, jadi keberadaannya dikirim sebagai $adaPayload).
     *
     * @param  bool  $berjalan  integrasi menyala dan konfigurasinya lengkap (kirim ulang hanya berarti bila ada yang mengirim)
     * @return array{kirim_ulang: bool, bangun_ulang: bool, email_ulang: bool, tandai_selesai: bool, perbaiki_email: bool}
     */
    public static function boleh(FmsOutbox $b, bool $adaPayload, bool $pesananDihapus, ?User $pengguna, bool $berjalan, bool $emailMenyala): array
    {
        $bisaKirimUlang = in_array($b->status_sinkron, FmsKirimUlang::STATUS_BOLEH, true);
        $macetSinkron = in_array($b->status_sinkron, [FmsOutbox::NEEDS_ADMIN, FmsOutbox::FAILED_RETRYABLE], true);
        $macetEmail = $b->status_sinkron === FmsOutbox::SENT && $b->status_email === FmsOutbox::NEEDS_ADMIN;

        return [
            'kirim_ulang' => $berjalan && $bisaKirimUlang && $adaPayload && FmsPenanganan::bolehKirimUlang($pengguna),
            'bangun_ulang' => $berjalan && $bisaKirimUlang && FmsPenanganan::bolehBangunUlang($pengguna),
            'email_ulang' => $berjalan && $emailMenyala && $b->status_sinkron === FmsOutbox::SENT && $b->status_email !== FmsOutbox::SENDING && FmsPenanganan::bolehKirimUlangEmail($pengguna),
            'tandai_selesai' => ($macetSinkron || $macetEmail) && FmsPenanganan::bolehTandaiSelesai($pengguna),
            'perbaiki_email' => ! $pesananDihapus && FmsPenanganan::bolehPerbaikiEmail($pengguna),
        ];
    }

    /**
     * Peringatan baca-saja untuk pembayaran yang sudah tercatat di FMS tetapi ledger web berubah sesudahnya.
     *
     * @param  Collection<int, PembayaranPesanan>  $buku
     * @return list<string>
     */
    private static function peringatan(FmsOutbox $b, PesanProgram $pesanan, Collection $buku): array
    {
        if ($b->status_sinkron !== FmsOutbox::SENT) {
            return [];
        }

        $catatan = ' FMS belum diberi tahu: hubungi Finance agar invoice di FMS disesuaikan.';
        $peringatan = [];

        $sumber = $buku->firstWhere('id', $b->pembayaran_pesanan_id);

        if ($sumber instanceof PembayaranPesanan && $sumber->isVoid()) {
            $peringatan[] = 'Pembayaran sumber invoice ini sudah dibatalkan (void) di web setelah dilaporkan ke FMS.'.$catatan;
        }

        if ($buku->contains(fn (PembayaranPesanan $x) => $x->isRefund() && ! $x->isVoid())) {
            $peringatan[] = 'Ada refund yang dicatat di web untuk pesanan ini.'.$catatan;
        }

        $manualSesudah = $buku->contains(fn (PembayaranPesanan $x) => ! $x->isVoid()
            && ! $x->isRefund()
            && $x->sumber !== PembayaranPesanan::SUMBER_MIDTRANS
            && $x->created_at !== null && $b->created_at !== null && $x->created_at->greaterThanOrEqualTo($b->created_at));

        if ($manualSesudah) {
            $peringatan[] = 'Ada pembayaran manual atau pelunasan yang dicatat di web sesudah pembayaran ini dilaporkan. Fase 1 hanya melaporkan pembayaran Midtrans, jadi catat pembayaran itu di FMS secara manual.'.' Hubungi Finance.';
        }

        $dilaporkan = self::totalDilaporkan($b);

        if ($dilaporkan !== null && $pesanan->total_tagihan !== null && (int) $pesanan->total_tagihan !== $dilaporkan) {
            $peringatan[] = 'Total tagihan pesanan berubah dari '.Rupiah::format($dilaporkan).' (saat dilaporkan ke FMS) menjadi '.Rupiah::format($pesanan->total_tagihan).' (mis. sisa tagihan dianggap lunas).'.$catatan;
        }

        return $peringatan;
    }

    /** totalBill pada payload beku (angka saja; payload tidak dibawa ke tampilan), atau null bila tidak ada. */
    private static function totalDilaporkan(FmsOutbox $b): ?int
    {
        if ($b->payload === null) {
            return null;
        }

        $data = json_decode($b->payload, true);
        $nilai = is_array($data) ? ($data['registration']['pricing']['totalBill'] ?? null) : null;

        return is_int($nilai) ? $nilai : null;
    }
}
