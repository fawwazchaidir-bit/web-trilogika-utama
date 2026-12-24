<?php

namespace App\Console\Commands;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Jaring pengaman: cek ulang ke Midtrans semua pesanan yang masih menunggu
 * pembayaran. Menangkap kasus webhook gagal terkirim / user menutup tab
 * sebelum callback browser jalan. Dijadwalkan tiap 10 menit (Console\Kernel).
 *
 * Satu putaran dibatasi supaya banyak panggilan Midtrans yang lambat atau gagal tidak menumpuk tanpa akhir:
 *  - Anggaran waktu (ANGGARAN_DETIK_BAWAAN, --detik): setelah habis tidak ada pesanan baru yang dimulai. Satu pesanan
 *    selalu dicoba, jadi tiap putaran pasti maju. Anggaran sengaja jauh di bawah jarak jadwal (10 menit): putaran tidak
 *    melewatkan slot berikutnya, dan jarak antara dua catatan "terakhir berhasil" tetap di bawah batas basi
 *    app:cek-jadwal (15 menit). Sisa pesanan dikerjakan putaran berikutnya (yang paling lama belum dicek didahulukan).
 *  - BATAS_GAGAL_BERUNTUN panggilan gagal berturut-turut (kunci salah, jaringan putus, Midtrans macet), atau semua pesanan
 *    yang dicek gagal: putaran berhenti (bila perlu) dan exit code 1, supaya jelas di log dan app:cek-jadwal (tidak
 *    mencatat "terakhir berhasil") bahwa jaring pengaman tidak bekerja.
 *  - Pesanan yang gagal dicek (RESULT_ERROR atau exception tak terduga) dipindah ke belakang antrean, jadi beberapa pesanan
 *    yang terus gagal tidak menghalangi pesanan lain di putaran berikutnya.
 *
 * Anggaran dan pemutus bekerja di ANTARA panggilan. Satu panggilan yang menggantung hanya terbatasi bila
 * MidtransPaymentService::fetchStatus memasang batas waktu curl (SDK Midtrans tidak memasangnya sendiri).
 */
class SyncPendingPayments extends Command
{
    /**
     * Anggaran waktu (detik) satu putaran. 600 (jarak jadwal) + 240 + satu panggilan terlama masih di bawah 900 detik
     * (CekJadwal::BATAS_BASI_MENIT), jadi putaran yang memakai seluruh anggaran tidak memicu peringatan basi palsu.
     */
    public const ANGGARAN_DETIK_BAWAAN = 240;

    /** Jumlah panggilan gagal berturut-turut yang menghentikan putaran lebih awal. Satu hasil bukan-error mengulang hitungan. */
    public const BATAS_GAGAL_BERUNTUN = 5;

    /** Jarak jadwal (detik); anggaran di atas ini membuat putaran terjadwal melewatkan slot berikutnya. */
    private const JARAK_JADWAL_DETIK = 600;

    protected $signature = 'payments:sync-pending
                            {--hours= : Hanya pesanan yang dibuat dalam N jam terakhir (default config midtrans.reconcile_lookback_hours)}
                            {--limit=200 : Maksimal pesanan per eksekusi}
                            {--detik= : Anggaran waktu putaran dalam detik; pesanan baru tidak dimulai sesudahnya (bawaan 240, jaga di bawah 600)}';

    protected $description = 'Sinkronkan status pesanan yang belum lunas dengan API Midtrans';

    public function handle(MidtransPaymentService $payments): int
    {
        $anggaran = $this->anggaranDetik();

        if ($anggaran === null) {
            $this->error(sprintf('Opsi --detik tidak valid: "%s". Harus berupa angka lebih dari 0.', (string) $this->option('detik')));

            return self::FAILURE;
        }

        if ($anggaran > self::JARAK_JADWAL_DETIK) {
            $this->warn(sprintf('Anggaran %s detik melebihi jarak jadwal 10 menit; bila dijalankan bersamaan dengan putaran terjadwal, keduanya bisa saling menghambat.', $this->angka($anggaran)));
        }

        $hours = (int) ($this->option('hours') ?: config('midtrans.reconcile_lookback_hours', 72));
        $limit = max(1, (int) $this->option('limit'));
        // Sapu manual (--hours) tidak dilanjutkan oleh cron: jendela cron hanya reconcile_lookback_hours.
        $lanjutan = $this->option('hours') ? 'jalankan lagi perintah yang sama untuk melanjutkan' : 'dilanjutkan putaran berikutnya';

        $orders = PesanProgram::query()
            ->whereIn('status', MidtransPaymentService::PENDING_STATUSES)
            ->whereNotNull('order_id')
            // Pesanan gratis (Rp0) dan manual (dibuat admin) tidak punya transaksi di Midtrans
            ->where(fn ($q) => $q->whereNull('payment_type')->orWhereNotIn('payment_type', MidtransPaymentService::PAYMENT_TYPE_TANPA_MIDTRANS))
            ->where('created_at', '>=', now()->subHours($hours))
            // Pesanan menunggu bayar yang uang Midtrans-nya SUDAH dibukukan (di-refund penuh atau di-void) tidak akan berubah
            // oleh sinkron; menanyakannya terus hanya membuang panggilan API dan memenuhi log. Menunggu keputusan admin.
            ->whereDoesntHave('pembayaran', fn ($q) => $q->where('sumber', PembayaranPesanan::SUMBER_MIDTRANS))
            // Yang paling lama belum dicek didahulukan; id sebagai pemutus seri supaya urutannya sama di semua database
            ->orderByRaw('payment_synced_at IS NOT NULL, payment_synced_at ASC')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $summary = [];
        $diperiksa = 0;
        $gagalBeruntun = 0;
        $idGagal = [];
        $anggaranHabis = false;
        $dihentikanGagal = false;
        $mulai = hrtime(true);

        try {
            foreach ($orders as $urutan => $order) {
                // Satu pesanan selalu dicoba supaya tiap putaran pasti membuat kemajuan.
                if ($urutan > 0 && (hrtime(true) - $mulai) / 1e9 >= $anggaran) {
                    $anggaranHabis = true;

                    break;
                }

                try {
                    $result = $payments->sync($order);
                } catch (\Throwable $e) {
                    // Exception tak terduga (mis. galat database di apply()) diperlakukan seperti panggilan gagal: satu
                    // pesanan bermasalah tidak boleh menghentikan putaran maupun tetap di urutan terdepan.
                    report($e);
                    $result = MidtransPaymentService::RESULT_ERROR;
                }

                $diperiksa++;
                $summary[$result] = ($summary[$result] ?? 0) + 1;

                if ($result === MidtransPaymentService::RESULT_ERROR) {
                    $idGagal[] = $order->getKey();

                    if (++$gagalBeruntun >= self::BATAS_GAGAL_BERUNTUN) {
                        $dihentikanGagal = true;

                        break;
                    }
                } else {
                    // Midtrans menjawab (termasuk 404): jaringan dan kunci berfungsi, rangkaian gagal berakhir.
                    $gagalBeruntun = 0;
                }
            }
        } finally {
            self::geserKeBelakangAntrean($idGagal);
        }

        $sisa = $orders->count() - $diperiksa;
        // Semua pesanan yang dicek gagal: tidak ada satu pun jawaban dari Midtrans di putaran ini (mis. hanya 1 sampai 4 pesanan
        // menunggu sehingga ambang beruntun tidak tercapai), jadi jaring pengaman tidak bekerja.
        $semuaGagal = $diperiksa > 0 && count($idGagal) === $diperiksa;

        $this->info(sprintf('Dicek: %d pesanan. %s', $diperiksa, json_encode($summary)));

        if ($dihentikanGagal) {
            $this->warn(sprintf('DIHENTIKAN LEBIH AWAL: %d panggilan gagal berturut-turut. %d pesanan belum dicek, %s.', $gagalBeruntun, $sisa, $lanjutan));
            // Hanya angka, tanpa data peserta. Bawaan .env.example LOG_LEVEL=warning, jadi Log::info tidak tersimpan di produksi yang mengikutinya.
            Log::warning('payments:sync-pending dihentikan: panggilan Midtrans gagal berturut-turut.', [
                'gagal_beruntun' => $gagalBeruntun,
                'dicek' => $diperiksa,
                'belum_dicek' => $sisa,
            ]);
        } elseif ($semuaGagal) {
            $this->warn(sprintf('SEMUA %d pesanan yang dicek gagal; tidak ada jawaban dari Midtrans. Pesanan dicoba lagi putaran berikutnya.', $diperiksa));
            Log::warning('payments:sync-pending: semua panggilan Midtrans gagal.', [
                'dicek' => $diperiksa,
                'belum_dicek' => $sisa,
            ]);
        }

        if ($anggaranHabis) {
            $this->warn(sprintf('Anggaran waktu %s detik habis. %d pesanan belum dicek, %s.', $this->angka($anggaran), $sisa, $lanjutan));
            Log::warning('payments:sync-pending berhenti karena anggaran waktu habis.', [
                'anggaran_detik' => $anggaran,
                'dicek' => $diperiksa,
                'belum_dicek' => $sisa,
            ]);
        }

        // Non-nol hanya bila jaring pengaman tidak bekerja (gagal beruntun atau semua gagal). Anggaran habis saat panggilan
        // lambat tetapi berhasil adalah kemajuan biasa: sisanya dikerjakan putaran berikutnya.
        return ($dihentikanGagal || $semuaGagal) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Anggaran waktu putaran (detik) dari --detik, atau bawaan bila tidak diisi. null bila nilainya bukan angka berhingga lebih dari 0.
     */
    private function anggaranDetik(): int|float|null
    {
        $nilai = $this->option('detik');

        if ($nilai === null || $nilai === '') {
            return self::ANGGARAN_DETIK_BAWAAN;
        }

        if (! is_numeric($nilai) || ! is_finite((float) $nilai) || (float) $nilai <= 0) {
            return null;
        }

        return $nilai + 0;
    }

    /** Angka untuk pesan: tanpa notasi ilmiah dan tanpa nol di belakang (0.05, 240). */
    private function angka(int|float $nilai): string
    {
        return rtrim(rtrim(number_format($nilai, 6, '.', ''), '0'), '.');
    }

    /**
     * Pesanan yang gagal dicek dipindah ke belakang antrean dengan menandainya sebagai percobaan sinkron terakhir
     * (payment_synced_at = sekarang). sync() kembali sebelum apply() saat Midtrans error, sehingga tanpa ini pesanan yang
     * terus gagal tetap di urutan terdepan dan, bersama pemutus gagal beruntun, menghalangi pesanan lain tiap putaran.
     * Pola yang sama dengan DashboardMetrics::geserKeBelakangAntrean.
     *
     * Query dasar tanpa Eloquent: tidak menyentuh updated_at dan tidak memicu observer, karena yang berubah hanya urutan
     * antrean, bukan pesanannya.
     *
     * @param  array<int, int|string>  $idGagal
     */
    private static function geserKeBelakangAntrean(array $idGagal): void
    {
        if ($idGagal === []) {
            return;
        }

        PesanProgram::query()->whereIn('id', $idGagal)->toBase()->update(['payment_synced_at' => now()]);
    }
}
