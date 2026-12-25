<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pencocokan celah (command fms:cocokkan-outbox, per jam): jaring pengaman hook outbox. Mencari baris buku pembayaran
 * Midtrans (jenis dp atau penuh, belum di-void, dibayar pada atau sesudah go-live) yang TIDAK punya baris outbox (anti-join)
 * dan membuatkannya. Penyebab celah: hook gagal (galat sesaat, ditelan demi keselamatan uang), migrasi belum dijalankan saat
 * pembayaran terjadi, atau jendela deploy (pembayaran antara go-live FMS dan fitur menyala).
 *
 * BARIS SUSULAN TIDAK MEMICU EMAIL: baris dibuat dengan status_email = DILEWATI (FmsOutboxService::buatBaris $susulan).
 * Invoice-nya tetap dikirim ke FMS agar pembukuan lengkap, tetapi peserta tidak tiba-tiba menerima email invoice untuk
 * pembayaran lama (keputusan D11); admin dapat memakai "Kirim ulang email" per baris. Pembayaran SEBELUM go-live atau
 * sebelum --sejak tidak pernah dibuatkan baris sama sekali (tidak ada kirim, tidak ada email).
 *
 * --sejak=YYYY-MM-DD (WIB) hanya dapat MEMPERSEMPIT jendela (tidak pernah lebih awal dari go-live). --dry-run mendaftar
 * kandidat tanpa menulis apa pun dan tanpa memanggil Midtrans. Hanya baris yang berumur lebih dari 5 menit dipertimbangkan.
 * Idempoten: baris yang sudah ada tidak pernah ditimpa (UNIQUE pembayaran_pesanan_id), jadi aman dijalankan berulang
 * dan bersamaan dengan hook.
 */
final class FmsPencocokOutbox
{
    /** Baris buku yang lebih muda dari ini dibiarkan: hook mungkin masih dalam perjalanan. */
    public const UMUR_MINIMUM_MENIT = 5;

    /**
     * Jumlah baris berturut-turut yang gagal karena Midtrans tidak menjawab (FmsTransaksiMidtransTertunda) yang menghentikan
     * putaran lebih awal. "Berturut-turut" dihitung hanya di antara baris yang benar-benar bertanya ke Midtrans (kartu capture
     * atau id transaksi kosong): baris yang dibangun dari buku saja tidak membuktikan Midtrans sehat, jadi tidak mengulang
     * hitungan; baris yang dijawab Midtrans (objek atau 404 asli) mengulangnya. Tanpa batas ini Midtrans yang macet total
     * membuat tiap baris yang perlu ditanyakan menunggu habis batas waktu curl (10 detik) sampai --limit baris; dengan batas
     * ini biayanya sekitar 5 x batas waktu curl. Gangguan SELANG-SELING (sesekali dijawab) tetap dapat memakan sampai
     * --limit x batas waktu curl: pencocok tidak punya anggaran waktu. Batas ini tidak mengubah urutan antrean. Baris yang
     * tertunda TIDAK dibuat; pencocok mencobanya lagi pada putaran berikutnya.
     */
    public const BATAS_TERTUNDA_BERUNTUN = 5;

    public function __construct(private FmsKonfigurasi $konfigurasi, private FmsOutboxService $outbox) {}

    /**
     * `semuaTertunda`: ada baris yang tertunda (Midtrans tidak menjawab) dan TIDAK satu pun baris yang bertanya ke Midtrans
     * dijawab, walau kurang dari BATAS_TERTUNDA_BERUNTUN; command mengubahnya menjadi exit code 1 (seperti payments:sync-pending
     * bila semua yang dicek gagal).
     *
     * @return array{ringkasan: FmsRingkasan, kandidat: list<array{uuid: string, jenis: string, nominal: int, dibayar_at: string}>, semuaTertunda: bool}
     */
    public function jalankan(?CarbonInterface $sejak, bool $dryRun, int $limit): array
    {
        $ringkasan = new FmsRingkasan;
        $daftar = [];

        if (! $this->konfigurasi->aktif()) {
            $ringkasan->berhenti = FmsRingkasan::BERHENTI_NONAKTIF;

            return ['ringkasan' => $ringkasan, 'kandidat' => $daftar, 'semuaTertunda' => false];
        }

        $goLive = $this->konfigurasi->goLive();
        $batas = $sejak !== null && $goLive !== null && $sejak->greaterThan($goLive) ? $sejak : $goLive;

        $buku = PembayaranPesanan::query()
            ->with('pesanan')
            ->where('sumber', PembayaranPesanan::SUMBER_MIDTRANS)
            ->whereIn('jenis', [PembayaranPesanan::JENIS_DP, PembayaranPesanan::JENIS_PENUH])
            ->whereNull('dibatalkan_at')
            ->where('dibayar_at', '>=', $batas)
            ->where('created_at', '<=', Carbon::now()->subMinutes(self::UMUR_MINIMUM_MENIT))
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('fms_outbox')->whereColumn('fms_outbox.pembayaran_pesanan_id', 'pembayaran_pesanan.id');
            })
            ->orderBy('dibayar_at')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $tertundaBeruntun = 0;
        $diproses = 0;
        $dijawab = 0;

        foreach ($buku as $baris) {
            $pesanan = $baris->pesanan;
            $diproses++;

            if ($pesanan === null || ! $this->outbox->layak($pesanan, $baris)) {
                $ringkasan->tambah('dilewati');

                continue;
            }

            if ($dryRun) {
                $ringkasan->tambah('kandidat');
                $daftar[] = [
                    'uuid' => (string) $pesanan->uuid,
                    'jenis' => (string) $baris->jenis,
                    'nominal' => (int) $baris->nominal,
                    'dibayar_at' => $baris->dibayar_at->toIso8601String(),
                ];

                continue;
            }

            $menghubungiMidtrans = $this->outbox->akanMenghubungiMidtrans($baris);

            try {
                $dibuat = $this->outbox->buatBaris($pesanan, $baris, null, true);

                if ($menghubungiMidtrans && $dibuat->wasRecentlyCreated) {
                    // Hanya baris yang benar-benar bertanya dan DIJAWAB (objek atau 404 asli) membuktikan Midtrans menjawab.
                    // Baris yang sudah ada (balapan dengan putaran lain) dikembalikan sebelum Midtrans ditanya: bukan bukti.
                    $dijawab++;
                    $tertundaBeruntun = 0;
                }

                $ringkasan->tambah($dibuat->wasRecentlyCreated ? 'dibuat' : 'sudah_ada');

                if ($dibuat->wasRecentlyCreated && $dibuat->status_sinkron === FmsOutbox::NEEDS_ADMIN) {
                    $ringkasan->tambah('perlu_admin');
                }
            } catch (FmsTransaksiMidtransTertunda) {
                // Midtrans tidak menjawab saat statusnya perlu diambil: pembayaran ini BELUM diputuskan. Tidak ada baris yang
                // dibuat (bukan NEEDS_ADMIN permanen); anti-join di atas menemukannya lagi pada putaran berikutnya.
                $ringkasan->tambah('tertunda');

                if (++$tertundaBeruntun >= self::BATAS_TERTUNDA_BERUNTUN) {
                    $ringkasan->berhenti = FmsRingkasan::BERHENTI_GALAT;
                    // Hanya angka, tanpa data peserta.
                    Log::warning('FMS: pencocokan celah dihentikan: Midtrans tidak menjawab berturut-turut; pembayaran yang tertunda dicoba lagi putaran berikutnya.', [
                        'tertunda_beruntun' => $tertundaBeruntun,
                        'dibuat' => $ringkasan->dapat('dibuat'),
                        'belum_diperiksa' => $buku->count() - $diproses,
                    ]);

                    break;
                }
            } catch (QueryException $e) {
                // Kalah balapan dengan hook/command lain (UNIQUE) atau galat basis data: laporkan tanpa nilai bind.
                if ($menghubungiMidtrans) {
                    // Galat basis data muncul SESUDAH Midtrans menjawab (pembangunan payload mendahului INSERT): bukan galat Midtrans,
                    // jadi tidak boleh dihitung sebagai "Midtrans diam".
                    $dijawab++;
                    $tertundaBeruntun = 0;
                }

                $ringkasan->tambah('gagal');
                Log::warning('FMS: pencocokan celah gagal membuat satu baris outbox.', [
                    'pembayaran_id' => $baris->getKey(),
                    'sqlstate' => $e->errorInfo[0] ?? null,
                ]);
            }
        }

        return ['ringkasan' => $ringkasan, 'kandidat' => $daftar, 'semuaTertunda' => $ringkasan->dapat('tertunda') > 0 && $dijawab === 0];
    }
}
