<?php

namespace App\Console\Commands;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\TagihanResolver;
use App\Support\AmankanSelExcel;
use App\Support\Rupiah;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Midtrans\Config as MidtransConfig;
use Throwable;

/**
 * Laporan pesanan "lunas" lama yang tidak punya bukti pembayaran di Midtrans (Tugas 0.4).
 *
 * Sebelum Fase 0, route pay-success menandai pesanan lunas berdasarkan panggilan dari browser tanpa mengecek Midtrans,
 * sehingga ada kemungkinan pesanan lunas palsu. Command ini HANYA MEMBUAT LAPORAN; keputusan per pesanan diambil
 * Finance/CEO setelah dicocokkan dengan mutasi bank/kas, dan perubahan status dilakukan manual oleh admin.
 *
 * READ-ONLY TOTAL. Tidak ada save()/update()/forceFill(), PembayaranService::catat(), maupun MidtransPaymentService::sync()
 * dan apply() di sini. Satu-satunya panggilan ke Midtrans adalah fetchStatus($orderId), dan semua akses database hanya
 * SELECT (model PesanProgram hanya dibaca; info pendukung lewat query builder). Satu-satunya tulisan adalah berkas CSV di
 * disk 'local' (storage/app/audit), bukan public, karena memuat nama, email, dan telepon. Dijaga tes AuditPaidOrdersTest
 * (snapshot semua tabel terkait, tanpa pernyataan SQL tulis, tanpa event model).
 *
 * Jalankan dengan server key produksi di server produksi (jangan di lokal dengan key produksi):
 *   php artisan payments:audit-paid --tanpa-midtrans   (ringkasan cepat tanpa API)
 *   php artisan payments:audit-paid --limit=20         (uji 20 pesanan pertama)
 *   php artisan payments:audit-paid                    (semua)
 *   php artisan payments:audit-paid --mulai-id=<id>    (lanjutkan/ulangi mulai id tertentu, mis. id GAGAL_CEK terkecil)
 *
 * Kategori (satu per pesanan):
 *  - OK                         settlement/capture (fraud accept) dan gross_amount = tagihan.
 *  - NOMINAL_BEDA               settlement/capture tetapi gross_amount berbeda dari tagihan.
 *  - BELUM_DIBAYAR_DI_MIDTRANS  pending, authorize, expire, cancel, deny, failure, atau capture dengan fraud_status
 *                               selain accept (paling mencurigakan).
 *  - TIDAK_ADA_DI_MIDTRANS      order_id terisi, tetapi Midtrans menjawab 404 (transaksi tidak ada).
 *  - TANPA_ORDER_ID             order_id kosong (kemungkinan ditandai lunas manual oleh admin).
 *  - REFUND                     refund, partial_refund, chargeback, partial_chargeback.
 *  - GAGAL_CEK                  exception (jaringan/otentikasi/respons tak terbaca) atau respons yang tidak bisa dinilai.
 *                               BUKAN berarti tidak dibayar; ulangi nanti.
 *  - BELUM_DICEK                hanya dengan --tanpa-midtrans: pesanan ber-order_id yang tidak ditanyakan ke Midtrans.
 *
 * "OK dengan catatan": kategori OK tetap OK (aturan dokumen), tetapi bila Midtrans hanya membuktikan sebagian (DP yang
 * dilunasi lewat jalur lain, harga program naik) atau buku pembayaran memuat transaksi Midtrans lain yang tidak diaudit,
 * barisnya diberi catatan. Baris OK tidak ditulis ke CSV utama, jadi ringkasan di layar menyebut jumlahnya (sub-baris di
 * bawah OK) supaya tidak lolos sebagai "sah, tidak perlu tindakan"; daftarnya ada di berkas OK (--sertakan-ok).
 *
 * Tagihan yang diharapkan = MidtransPaymentService::tagihanMidtrans() (rumus yang sama dengan pengecekan nominal
 * markPaid). Untuk pesanan DP, kolom `harga` menyimpan NOMINAL DP (transaksi Midtrans pertama) dan biaya admin dihitung
 * dari nominal itu (CreateRegistration/PricingService), sehingga tagihan DP = nominal DP + biaya admin, persis yang dikirim
 * ke Snap. Pelunasan DP TIDAK mengubah `harga` maupun `order_id`: pelunasan dicatat admin sebagai baris pembayaran manual
 * (PembayaranService::catat), bukan transaksi Midtrans kedua. Karena itu pesanan DP yang sudah dilunasi tetap OK bila
 * transaksi DP-nya sah, dan catatan menyebut bila total tagihan lebih besar dari nominal transaksi Midtrans itu.
 *
 * Dilewati dan hanya dihitung di ringkasan: pesanan gratis (payment_type free dan tagihan Rp0) dan pesanan manual
 * (payment_type manual, dibuat admin lewat fitur Pendaftar Manual).
 *
 * Ketahanan run panjang (±14 ribu panggilan, belasan sampai puluhan menit lewat SSH):
 *  - SDK Midtrans tidak punya batas waktu curl bawaan, jadi selama run dipasang CURLOPT_CONNECTTIMEOUT/CURLOPT_TIMEOUT
 *    (dikembalikan sesudahnya). Koneksi macet menjadi GAGAL_CEK, bukan command yang menggantung.
 *  - Bila BATAS_GAGAL_BERUNTUN panggilan Midtrans gagal berturut-turut (kunci salah, jaringan putus, batas laju), run berhenti
 *    lebih awal dengan exit code non-nol dan petunjuk --mulai-id; mengulang ribuan panggilan yang pasti gagal tidak berguna.
 *  - Kemajuan dicetak per potongan 100 pesanan beserta --mulai-id untuk melanjutkan bila proses terputus.
 */
class AuditPaidOrders extends Command
{
    protected $signature = 'payments:audit-paid
                            {--sampai= : Hanya pesanan yang dibuat sampai tanggal ini, inklusif (YYYY-MM-DD). Kosong = semua.}
                            {--dari= : Hanya pesanan yang dibuat sejak tanggal ini, inklusif (YYYY-MM-DD).}
                            {--mulai-id=0 : Lanjutkan dari id pesanan ini, inklusif (untuk resume).}
                            {--limit= : Maksimal pesanan yang dicek (uji coba); pesanan yang dilewati tidak dihitung.}
                            {--jeda=250 : Jeda antarpanggilan Midtrans (ms).}
                            {--tanpa-midtrans : Klasifikasi tanpa memanggil Midtrans (cepat, untuk ringkasan awal).}
                            {--sertakan-ok : Tulis juga baris OK ke berkas CSV terpisah (arsip).}';

    protected $description = 'Laporan pesanan lunas lama yang tidak terbukti di Midtrans (READ-ONLY; hasil CSV ke storage/app/audit)';

    public const KATEGORI_OK = 'OK';

    public const KATEGORI_NOMINAL_BEDA = 'NOMINAL_BEDA';

    public const KATEGORI_BELUM_DIBAYAR = 'BELUM_DIBAYAR_DI_MIDTRANS';

    public const KATEGORI_TIDAK_ADA = 'TIDAK_ADA_DI_MIDTRANS';

    public const KATEGORI_TANPA_ORDER_ID = 'TANPA_ORDER_ID';

    public const KATEGORI_REFUND = 'REFUND';

    public const KATEGORI_GAGAL_CEK = 'GAGAL_CEK';

    public const KATEGORI_BELUM_DICEK = 'BELUM_DICEK';

    /** Urutan baris ringkasan di layar. */
    public const URUTAN_KATEGORI = [
        self::KATEGORI_OK,
        self::KATEGORI_NOMINAL_BEDA,
        self::KATEGORI_BELUM_DIBAYAR,
        self::KATEGORI_TIDAK_ADA,
        self::KATEGORI_TANPA_ORDER_ID,
        self::KATEGORI_REFUND,
        self::KATEGORI_GAGAL_CEK,
        self::KATEGORI_BELUM_DICEK,
    ];

    /** Kolom CSV, persis urutan di spesifikasi tugas. */
    public const KOLOM_CSV = [
        'id', 'uuid', 'dibuat', 'paid_at', 'dihapus', 'nama', 'email', 'telepon', 'program', 'status', 'harga', 'admin_fee',
        'tagihan', 'order_id', 'kategori', 'midtrans_status', 'midtrans_gross', 'midtrans_tipe', 'midtrans_waktu',
        'ledger_ringkas', 'kode_promo', 'kode_referral', 'cashback_dihitung', 'lms_enrolled', 'sertifikat_terbit', 'catatan',
    ];

    /** Folder keluaran di disk 'local' (private; tidak bisa diakses lewat URL publik). */
    public const FOLDER_KELUARAN = 'audit';

    private const UKURAN_POTONGAN = 100;

    /** Batas waktu curl (detik) untuk menyambung ke Midtrans dan untuk satu panggilan penuh. SDK tidak memasangnya sendiri. */
    public const CONNECT_TIMEOUT_MIDTRANS = 5;

    public const TIMEOUT_MIDTRANS = 15;

    /** Jumlah panggilan Midtrans gagal berturut-turut yang menghentikan run lebih awal. */
    public const BATAS_GAGAL_BERUNTUN = 50;

    /**
     * payment_type pesanan Pendaftar Manual: dibuat admin untuk peserta yang membayar langsung (tunai, transfer, EDC) dan
     * tidak punya transaksi Midtrans, jadi pesanan itu sah tanpa Midtrans (uangnya ada di riwayat pembayaran) dan hanya akan
     * menjadi TIDAK_ADA_DI_MIDTRANS palsu. Konstanta lokal privat: fitur itu belum ada di main, dan konstanta
     * MidtransPaymentService::PAYMENT_TYPE_MANUAL milik cabangnya tidak boleh dibuat dobel di sini.
     */
    private const PAYMENT_TYPE_MANUAL = 'manual';

    private const STATUS_BELUM_DIBAYAR = ['pending', 'authorize', 'expire', 'cancel', 'deny', 'failure'];

    private const STATUS_REFUND = ['refund', 'partial_refund', 'chargeback', 'partial_chargeback'];

    /** Batas panjang catatan dari teks exception di CSV (teks mentah SDK bisa memuat badan respons). */
    private const MAKS_PESAN_EXCEPTION = 200;

    /** Berapa id GAGAL_CEK yang dicetak di layar. */
    private const MAKS_ID_GAGAL_DICETAK = 30;

    /** Jumlah pesanan per kategori dan nilai tagihannya. @var array<string, array{jumlah: int, nilai: int}> */
    private array $tally = [];

    /** @var list<int> */
    private array $idGagalCek = [];

    /** @var array<string, int> kelas exception => jumlah (untuk log ringkasan, tanpa data pribadi) */
    private array $kelasException = [];

    private int $gratisDilewati = 0;

    private int $manualDilewati = 0;

    private int $dicek = 0;

    /** Pesanan OK yang barisnya membawa catatan bukti (DP dilunasi lewat jalur lain, transaksi Midtrans lain, dsb.). */
    private int $okDenganCatatan = 0;

    private ?string $tanggalAwal = null;

    private ?string $tanggalAkhir = null;

    private bool $sudahMemanggilMidtrans = false;

    private ?bool $adaTabelLog = null;

    /** Sudah memperingatkan bahwa info sertifikat tidak bisa dimuat (cukup sekali per jalan). */
    private bool $sertifikatGagal = false;

    /** Panggilan Midtrans yang gagal berturut-turut sampai saat ini, dan id pesanan pertama/terakhir dari rangkaian itu. */
    private int $gagalBeruntun = 0;

    private ?int $awalRangkaianGagal = null;

    private ?int $akhirRangkaianGagal = null;

    private bool $dihentikanDini = false;

    public function handle(MidtransPaymentService $payments, TagihanResolver $resolver): int
    {
        $opsi = $this->bacaOpsi();

        if ($opsi === null) {
            return self::FAILURE;
        }

        $this->tally = array_fill_keys(self::URUTAN_KATEGORI, ['jumlah' => 0, 'nilai' => 0]);
        $this->idGagalCek = [];
        $this->kelasException = [];
        $this->gratisDilewati = $this->manualDilewati = $this->dicek = $this->okDenganCatatan = 0;
        $this->tanggalAwal = $this->tanggalAkhir = null;
        $this->sudahMemanggilMidtrans = false;
        $this->adaTabelLog = null;
        $this->sertifikatGagal = false;
        $this->gagalBeruntun = 0;
        $this->awalRangkaianGagal = $this->akhirRangkaianGagal = null;
        $this->dihentikanDini = false;

        $this->cetakPembuka($opsi['tanpaMidtrans']);

        $stem = $this->pilihNamaBerkas($opsi['sertakanOk']);
        $berkasUtama = $this->bukaCsv($stem.'.csv');
        $berkasOk = null;
        $opsiCurlAsli = MidtransConfig::$curlOptions;

        try {
            $berkasOk = $opsi['sertakanOk'] ? $this->bukaCsv($stem.'-ok.csv') : null;

            if (! $opsi['tanpaMidtrans']) {
                $this->pasangBatasWaktuMidtrans();
            }

            $this->telusuri($opsi, $payments, $resolver, $berkasUtama['handle'], $berkasOk['handle'] ?? null);
        } finally {
            MidtransConfig::$curlOptions = $opsiCurlAsli;
            fclose($berkasUtama['handle']);
            if ($berkasOk !== null) {
                fclose($berkasOk['handle']);
            }
        }

        $this->cetakRingkasan($berkasUtama['path'], $berkasOk['path'] ?? null);
        $this->catatLog();

        // GAGAL_CEK biasa tetap exit code 0; hanya run yang berhenti sebelum selesai (laporan tidak lengkap) yang non-nol.
        return $this->dihentikanDini ? self::FAILURE : self::SUCCESS;
    }

    /**
     * SDK Midtrans tidak memasang batas waktu curl, jadi koneksi yang macet (half-open, server tak menjawab) menahan command
     * tanpa batas dan PHP CLI tidak punya max_execution_time. Dipasang hanya selama run ini dan dikembalikan di finally
     * (pola DashboardMetrics::periksaKeMidtrans). SDK mensyaratkan kunci CURLOPT_HTTPHEADER ada begitu opsi curl diisi.
     */
    private function pasangBatasWaktuMidtrans(): void
    {
        MidtransConfig::$curlOptions = array_replace([CURLOPT_HTTPHEADER => []], MidtransConfig::$curlOptions, [
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_MIDTRANS,
            CURLOPT_TIMEOUT => self::TIMEOUT_MIDTRANS,
        ]);
    }

    // ------------------------------------------------------------------
    // Opsi
    // ------------------------------------------------------------------

    /**
     * null bila ada opsi yang tidak valid (pesan galat sudah dicetak).
     *
     * @return array{dari: ?Carbon, sampaiAkhirHari: ?Carbon, mulaiId: int, limit: ?int, jeda: int, tanpaMidtrans: bool, sertakanOk: bool}|null
     */
    private function bacaOpsi(): ?array
    {
        $galat = [];

        $dari = $this->bacaTanggal('dari', $galat);
        $sampai = $this->bacaTanggal('sampai', $galat);
        $mulaiId = $this->bacaBilangan('mulai-id', 0, 0, $galat);
        $limit = $this->bacaBilangan('limit', null, 1, $galat);
        $jeda = $this->bacaBilangan('jeda', 250, 0, $galat);

        if ($dari !== null && $sampai !== null && $dari->gt($sampai)) {
            $galat[] = 'Opsi --dari ('.$dari->toDateString().') tidak boleh setelah --sampai ('.$sampai->toDateString().').';
        }

        if ($galat !== []) {
            foreach ($galat as $pesan) {
                $this->error($pesan);
            }

            return null;
        }

        return [
            'dari' => $dari,
            // Akhir hari (23:59:59), bukan awal hari berikutnya: --sampai=9999-12-31 + 1 hari menjadi tahun 10000 yang tidak
            // terbaca MariaDB (perbandingan salah, laporan kosong tanpa galat). Kolom created_at berpresisi detik.
            'sampaiAkhirHari' => $sampai?->copy()->endOfDay(),
            'mulaiId' => $mulaiId,
            'limit' => $limit,
            'jeda' => $jeda,
            'tanpaMidtrans' => (bool) $this->option('tanpa-midtrans'),
            'sertakanOk' => (bool) $this->option('sertakan-ok'),
        ];
    }

    /** @param  list<string>  $galat */
    private function bacaTanggal(string $nama, array &$galat): ?Carbon
    {
        $nilai = trim((string) $this->option($nama));

        if ($nilai === '') {
            return null;
        }

        $tanggal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $nilai) === 1
            ? Carbon::createFromFormat('!Y-m-d', $nilai, config('app.timezone'))
            : false;

        // Tanggal yang tidak ada di kalender (2026-02-31) tidak ditolak createFromFormat, tetapi bergeser; bandingkan balik.
        if ($tanggal === false || $tanggal->format('Y-m-d') !== $nilai) {
            $galat[] = "Opsi --{$nama} tidak valid: \"{$nilai}\". Gunakan format YYYY-MM-DD, mis. 2026-12-03.";

            return null;
        }

        return $tanggal;
    }

    /** @param  list<string>  $galat */
    private function bacaBilangan(string $nama, ?int $bawaan, int $minimal, array &$galat): ?int
    {
        $nilai = trim((string) $this->option($nama));

        if ($nilai === '') {
            return $bawaan;
        }

        if (preg_match('/^\d{1,12}$/', $nilai) !== 1 || (int) $nilai < $minimal) {
            $galat[] = "Opsi --{$nama} tidak valid: \"{$nilai}\". Harus bilangan bulat {$minimal} atau lebih.";

            return $bawaan;
        }

        return (int) $nilai;
    }

    // ------------------------------------------------------------------
    // Penelusuran pesanan
    // ------------------------------------------------------------------

    /**
     * @param  array{dari: ?Carbon, sampaiAkhirHari: ?Carbon, mulaiId: int, limit: ?int, jeda: int, tanpaMidtrans: bool, sertakanOk: bool}  $opsi
     * @param  resource  $csvUtama
     * @param  resource|null  $csvOk
     */
    private function telusuri(array $opsi, MidtransPaymentService $payments, TagihanResolver $resolver, $csvUtama, $csvOk): void
    {
        $limit = $opsi['limit'];

        PesanProgram::withTrashed()
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->where('id', '>=', $opsi['mulaiId'])
            ->when($opsi['dari'], fn ($q, $dari) => $q->where('created_at', '>=', $dari->toDateTimeString()))
            ->when($opsi['sampaiAkhirHari'], fn ($q, $batas) => $q->where('created_at', '<=', $batas->toDateTimeString()))
            ->chunkById(self::UKURAN_POTONGAN, function (Collection $potongan) use ($opsi, $payments, $resolver, $limit, $csvUtama, $csvOk) {
                if ($limit !== null && $this->dicek >= $limit) {
                    return false;
                }

                $kandidat = [];
                $berhenti = false;

                foreach ($potongan as $order) {
                    $dilewati = $this->alasanDilewati($order, $payments);

                    if ($dilewati !== null) {
                        $dilewati === 'gratis' ? $this->gratisDilewati++ : $this->manualDilewati++;

                        continue;
                    }

                    if ($limit !== null && $this->dicek + count($kandidat) >= $limit) {
                        $berhenti = true;

                        break;
                    }

                    $kandidat[] = $order;
                }

                if ($kandidat !== []) {
                    $info = $this->muatInfoPendukung(collect($kandidat));

                    foreach ($kandidat as $order) {
                        $this->periksa($order, $opsi, $payments, $resolver, $info, $csvUtama, $csvOk);

                        if ($this->gagalBeruntun >= self::BATAS_GAGAL_BERUNTUN) {
                            $this->dihentikanDini = true;
                            $berhenti = true;

                            break;
                        }
                    }

                    // Hanya untuk potongan yang selesai: pada potongan terakhir (--limit atau berhenti dini) id terakhir potongan
                    // bisa melampaui pesanan yang benar-benar dicek, dan petunjuk lanjutnya akan melewatkan pesanan.
                    if (! $opsi['tanpaMidtrans'] && ! $berhenti) {
                        $idTerakhir = (int) $potongan->last()->getKey();
                        $this->line("  ... {$this->dicek} pesanan dicek (id terakhir {$idTerakhir}; bila terputus lanjutkan dengan --mulai-id=".($idTerakhir + 1).')');
                    }
                }

                return $berhenti ? false : null;
            });
    }

    /** 'gratis' | 'manual' | null. Pesanan yang dilewati tidak pernah memanggil Midtrans dan tidak dihitung ke --limit. */
    private function alasanDilewati(PesanProgram $order, MidtransPaymentService $payments): ?string
    {
        if ($order->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE && $payments->tagihanMidtrans($order) === 0) {
            return 'gratis';
        }

        if ($order->payment_type === self::PAYMENT_TYPE_MANUAL) {
            return 'manual';
        }

        return null;
    }

    /**
     * @param  array{jeda: int, tanpaMidtrans: bool, sertakanOk: bool}  $opsi
     * @param  array<string, mixed>  $info
     * @param  resource  $csvUtama
     * @param  resource|null  $csvOk
     */
    private function periksa(PesanProgram $order, array $opsi, MidtransPaymentService $payments, TagihanResolver $resolver, array $info, $csvUtama, $csvOk): void
    {
        $tagihan = $payments->tagihanMidtrans($order);
        $catatan = [];

        [$kategori, $trx, $catatanKategori] = $this->tentukanKategori($order, $tagihan, $opsi, $payments);
        array_push($catatan, ...$catatanKategori);

        $this->dicek++;
        $this->tally[$kategori]['jumlah']++;
        $this->tally[$kategori]['nilai'] += $tagihan;

        if ($kategori === self::KATEGORI_GAGAL_CEK) {
            $this->idGagalCek[] = (int) $order->getKey();
        }

        $tanggal = $order->created_at?->toDateString();
        if ($tanggal !== null) {
            $this->tanggalAwal = $this->tanggalAwal === null || $tanggal < $this->tanggalAwal ? $tanggal : $this->tanggalAwal;
            $this->tanggalAkhir = $this->tanggalAkhir === null || $tanggal > $this->tanggalAkhir ? $tanggal : $this->tanggalAkhir;
        }

        [$baris, $adaCatatanBukti] = $this->susunBaris($order, $tagihan, $kategori, $trx, $catatan, $info, $resolver);

        if ($kategori === self::KATEGORI_OK && $adaCatatanBukti) {
            $this->okDenganCatatan++;
        }

        if ($kategori !== self::KATEGORI_OK) {
            $this->tulisCsv($csvUtama, $baris);
        } elseif ($csvOk !== null) {
            $this->tulisCsv($csvOk, $baris);
        }
    }

    /**
     * @param  array{jeda: int, tanpaMidtrans: bool}  $opsi
     * @return array{0: string, 1: ?object, 2: list<string>} kategori, respons Midtrans (bila ada), catatan
     */
    private function tentukanKategori(PesanProgram $order, int $tagihan, array $opsi, MidtransPaymentService $payments): array
    {
        $orderId = trim((string) $order->order_id);

        if ($orderId === '') {
            return [self::KATEGORI_TANPA_ORDER_ID, null, ['order_id kosong; kemungkinan ditandai lunas manual. Cocokkan dengan bank/kas.']];
        }

        if ($opsi['tanpaMidtrans']) {
            return [self::KATEGORI_BELUM_DICEK, null, ['Tidak ditanyakan ke Midtrans (--tanpa-midtrans).']];
        }

        // Jeda hanya di antara panggilan Midtrans (tidak sebelum panggilan pertama, tidak untuk pesanan yang tidak memanggil).
        if ($this->sudahMemanggilMidtrans && $opsi['jeda'] > 0) {
            Sleep::for($opsi['jeda'])->milliseconds();
        }
        $this->sudahMemanggilMidtrans = true;

        try {
            $trx = $payments->fetchStatus($orderId);
        } catch (Throwable $e) {
            $kelas = $e::class;
            $this->kelasException[$kelas] = ($this->kelasException[$kelas] ?? 0) + 1;
            $this->catatPanggilanGagal((int) $order->getKey());

            return [
                self::KATEGORI_GAGAL_CEK,
                null,
                ['Gagal menghubungi Midtrans ('.$kelas.', kode '.(int) $e->getCode().'): '.$this->potong($this->bersih($e->getMessage()), self::MAKS_PESAN_EXCEPTION).'. Jalankan ulang untuk id ini; jangan disimpulkan.'],
            ];
        }

        // Midtrans menjawab (termasuk 404): jaringan dan kunci berfungsi, rangkaian gagal berakhir.
        $this->gagalBeruntun = 0;

        if ($trx === null) {
            return [self::KATEGORI_TIDAK_ADA, null, ['Midtrans menjawab 404: tidak ada transaksi untuk order_id ini.']];
        }

        [$kategori, $catatan] = $this->klasifikasiRespons($trx, $tagihan);

        return [$kategori, $trx, $catatan];
    }

    private function catatPanggilanGagal(int $idPesanan): void
    {
        if ($this->gagalBeruntun === 0) {
            $this->awalRangkaianGagal = $idPesanan;
        }

        $this->gagalBeruntun++;
        $this->akhirRangkaianGagal = $idPesanan;
    }

    /** @return array{0: string, 1: list<string>} */
    private function klasifikasiRespons(object $trx, int $tagihan): array
    {
        // Status dan fraud_status yang bukan teks (array/objek dari proxy atau galat di sisi Midtrans) tidak bisa dinilai dan
        // tidak boleh dilempar sebagai exception ke atas (satu respons aneh menghentikan seluruh run): GAGAL_CEK. Jangan
        // dianggap kosong, sebab fraud_status kosong dibaca "tanpa fraud" dan capture-nya jadi lolos.
        foreach (['transaction_status', 'fraud_status'] as $kolom) {
            $nilai = $trx->{$kolom} ?? null;

            if ($nilai !== null && ! is_scalar($nilai)) {
                return [self::KATEGORI_GAGAL_CEK, ["Respons Midtrans: {$kolom} bukan teks (".get_debug_type($nilai).'); tidak bisa dinilai. Jalankan ulang untuk id ini.']];
            }
        }

        $status = strtolower(trim((string) ($trx->transaction_status ?? '')));
        $fraud = strtolower(trim((string) ($trx->fraud_status ?? '')));
        $ket = $this->potong($this->bersih($status), 40);
        $ketFraud = $fraud === '' ? '' : ', fraud_status='.$this->potong($this->bersih($fraud), 40);

        if ($status === '') {
            return [self::KATEGORI_GAGAL_CEK, ['Respons Midtrans tidak memuat transaction_status; tidak bisa dinilai. Jalankan ulang untuk id ini.']];
        }

        $dibayar = $status === 'settlement' || ($status === 'capture' && ($fraud === '' || $fraud === 'accept'));

        if ($dibayar) {
            $gross = $trx->gross_amount ?? null;

            if (! is_numeric($gross)) {
                return [self::KATEGORI_GAGAL_CEK, ["Midtrans {$ket}, tetapi gross_amount tidak terbaca; nominal tidak bisa dibandingkan. Jalankan ulang untuk id ini."]];
            }

            $diterima = (int) round((float) $gross);

            if ($diterima === $tagihan) {
                return [self::KATEGORI_OK, []];
            }

            $selisih = $diterima - $tagihan;

            return [self::KATEGORI_NOMINAL_BEDA, [
                "Midtrans {$ket}: gross_amount Rp {$this->angka($diterima)} berbeda dari tagihan Rp {$this->angka($tagihan)} (selisih ".($selisih > 0 ? '+' : '-')."Rp {$this->angka(abs($selisih))}). Cek DP vs lunas, promo, atau manipulasi harga.",
            ]];
        }

        if ($status === 'capture' || in_array($status, self::STATUS_BELUM_DIBAYAR, true)) {
            return [self::KATEGORI_BELUM_DIBAYAR, ["Midtrans {$ket}{$ketFraud}: transaksi tidak berakhir sebagai pembayaran yang diterima. Sah hanya bila ada bukti bayar tunai/transfer langsung."]];
        }

        if (in_array($status, self::STATUS_REFUND, true)) {
            return [self::KATEGORI_REFUND, ["Midtrans {$ket}: uang sudah dikembalikan tetapi status pesanan masih lunas."]];
        }

        return [self::KATEGORI_GAGAL_CEK, ["transaction_status Midtrans tidak dikenal (\"{$ket}\"); tidak bisa dinilai. Jalankan ulang untuk id ini."]];
    }

    // ------------------------------------------------------------------
    // Info pendukung (satu query per jenis untuk satu potongan, bukan per baris)
    // ------------------------------------------------------------------

    /**
     * @param  Collection<int, PesanProgram>  $orders
     * @return array<string, mixed>
     */
    private function muatInfoPendukung(Collection $orders): array
    {
        $ids = $orders->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idProgram = $orders->pluck('id_program')->filter()->unique()->values()->all();
        $idPromo = $orders->pluck('promo_code_id')->filter()->unique()->values()->all();
        $idReferral = $orders->pluck('referral_code_id')->filter()->unique()->values()->all();
        $email = $orders->map(fn ($o) => $this->normalEmail($o->email))->filter()->unique()->values()->all();

        $program = $idProgram === []
            ? collect()
            : DB::table('programs')->whereIn('id', $idProgram)->get(['id', 'title', 'harga'])->keyBy('id');

        $ledger = DB::table('pembayaran_pesanan')
            ->whereIn('pesan_program_id', $ids)
            ->orderBy('id')
            ->get(['id', 'pesan_program_id', 'jenis', 'nominal', 'sumber', 'metode', 'midtrans_order_id', 'no_kwitansi', 'bukti_bayar', 'catatan', 'dibatalkan_at'])
            ->groupBy('pesan_program_id');

        return [
            'program' => $program,
            'ledger' => $ledger,
            'promo' => $idPromo === [] ? collect() : DB::table('promo_codes')->whereIn('id', $idPromo)->pluck('code', 'id'),
            'referral' => $idReferral === [] ? collect() : DB::table('referral_codes')->whereIn('id', $idReferral)->pluck('code', 'id'),
            'sertifikat' => $this->muatSertifikat($email),
            'log' => $this->muatLogAktivitas($ids, $ledger),
        ];
    }

    /**
     * Program (id) yang sudah punya sertifikat TERBIT (status published) untuk email tertentu: e-sertifikat dan sertifikat
     * kompetensi, dicocokkan lewat email peserta (pesertas.email, tanpa membedakan huruf besar/kecil).
     *
     * @param  list<string>  $email
     * @return array<string, list<int>> email => daftar id program
     */
    private function muatSertifikat(array $email): ?array
    {
        if ($email === []) {
            return [];
        }

        $hasil = [];

        try {
            foreach (['e_sertifs', 'sertifikat_kompetensis'] as $tabel) {
                $baris = DB::table($tabel)
                    ->join('pesertas', 'pesertas.id', '=', $tabel.'.peserta_id')
                    ->where($tabel.'.status', 'published')
                    ->whereIn(DB::raw('LOWER(TRIM(pesertas.email))'), $email)
                    ->get([DB::raw('LOWER(TRIM(pesertas.email)) as email_peserta'), $tabel.'.program_id']);

                foreach ($baris as $b) {
                    $hasil[$b->email_peserta][] = (int) $b->program_id;
                }
            }
        } catch (QueryException $e) {
            // Pesan QueryException memuat SQL dengan nilai binding (di sini email peserta). Dibiarkan lolos, pesan itu
            // tercetak ke layar dan masuk laravel.log, padahal keluaran command tidak boleh memuat data pribadi. Info
            // sertifikat hanya pendukung (tidak mengubah kategori), jadi kegagalannya tidak menghentikan laporan: baris
            // CSV menulis "tidak bisa diperiksa" dan hanya kelas serta kode galat yang dicatat.
            if (! $this->sertifikatGagal) {
                $this->sertifikatGagal = true;
                $this->warn('Info sertifikat tidak bisa dimuat (galat basis data '.$e->getCode().'); kolom sertifikat_terbit ditulis "tidak bisa diperiksa". Kategori tidak terpengaruh.');
                Log::warning('Audit pesanan lunas: info sertifikat tidak bisa dimuat.', ['kelas' => $e::class, 'kode' => (string) $e->getCode()]);
            }

            return null;
        }

        return $hasil;
    }

    /**
     * Entri log aktivitas pesanan (perubahan status oleh admin, hapus/pulihkan) dan pembayarannya (pembayaran_*), dikelompokkan
     * per id pesanan. Log baru ada sejak 8 Des 2026, jadi kosong untuk pesanan lama bukan bukti apa pun. Tabel `audit_logs`
     * yang disebut dokumen tugas tidak ada di aplikasi ini; log aktivitas hanya di tabel activity_log (spatie).
     *
     * @param  list<int>  $ids
     * @return array<int, list<object>>
     */
    private function muatLogAktivitas(array $ids, Collection $ledger): array
    {
        $tabel = (string) config('activitylog.table_name', 'activity_log');
        $this->adaTabelLog ??= Schema::hasTable($tabel);

        if (! $this->adaTabelLog) {
            return [];
        }

        $pemilikBayar = [];
        foreach ($ledger as $idPesanan => $baris) {
            foreach ($baris as $b) {
                $pemilikBayar[(int) $b->id] = (int) $idPesanan;
            }
        }

        // Nama tipe yang tersimpan di kolom subject_type (kelas, atau alias bila ada morph map).
        $tipePesanan = $this->namaTipeMorph(PesanProgram::class);
        $tipeBayar = $this->namaTipeMorph(PembayaranPesanan::class);

        $log = DB::table($tabel)
            ->where(function ($q) use ($ids, $pemilikBayar, $tipePesanan, $tipeBayar) {
                $q->where(fn ($w) => $w->where('subject_type', $tipePesanan)->whereIn('subject_id', $ids));

                if ($pemilikBayar !== []) {
                    $q->orWhere(fn ($w) => $w->where('subject_type', $tipeBayar)->whereIn('subject_id', array_keys($pemilikBayar)));
                }
            })
            ->orderBy('id')
            ->get(['subject_type', 'subject_id', 'causer_id', 'event', 'properties', 'created_at']);

        $hasil = [];
        foreach ($log as $entri) {
            $entri->subjek = $entri->subject_type === $tipePesanan ? 'pesanan' : 'pembayaran';
            $idPesanan = $entri->subjek === 'pesanan' ? (int) $entri->subject_id : ($pemilikBayar[(int) $entri->subject_id] ?? null);

            if ($idPesanan !== null) {
                $hasil[$idPesanan][] = $entri;
            }
        }

        return $hasil;
    }

    private function namaTipeMorph(string $kelas): string
    {
        $alias = array_search($kelas, Relation::morphMap(), true);

        return $alias === false ? $kelas : (string) $alias;
    }

    // ------------------------------------------------------------------
    // Baris CSV
    // ------------------------------------------------------------------

    /**
     * @param  list<string>  $catatan
     * @param  array<string, mixed>  $info
     * @return array{0: list<mixed>, 1: bool} baris CSV, dan apakah ada catatan bukti (catatanTambahan) pada baris ini
     */
    private function susunBaris(PesanProgram $order, int $tagihan, string $kategori, ?object $trx, array $catatan, array $info, TagihanResolver $resolver): array
    {
        $id = (int) $order->getKey();
        $program = $info['program']->get($order->id_program);
        $ledger = $info['ledger']->get($id, collect());

        [$ringkasLedger, $trxLain] = $this->ringkasLedger($ledger, (string) $order->order_id);

        $tambahan = $this->catatanTambahan($order, $tagihan, $trxLain, $program, $resolver);

        $catatan = array_merge($catatan, $tambahan, $this->ringkasLog($info['log'][$id] ?? []));

        $gross = $trx !== null && is_numeric($trx->gross_amount ?? null) ? (int) round((float) $trx->gross_amount) : '';

        $baris = [
            $id,
            $order->uuid,
            $this->waktu($order->created_at),
            $this->waktu($order->paid_at),
            $this->waktu($order->deleted_at),
            $this->bersih((string) $order->nama),
            $this->bersih((string) $order->email),
            $this->bersih((string) $order->no_hp),
            $program !== null ? $this->bersih((string) $program->title) : '',
            $order->status,
            (int) round((float) $order->harga),
            (int) round((float) ($order->admin_fee ?? 0)),
            $tagihan,
            $order->order_id,
            $kategori,
            $trx !== null ? $this->teksRespons($trx, 'transaction_status') : '',
            $gross,
            $trx !== null ? $this->teksRespons($trx, 'payment_type') : '',
            $trx !== null ? $this->teksRespons($trx, 'settlement_time', 'transaction_time') : '',
            $ringkasLedger,
            $this->teksKode($order->promo_code_id ? $info['promo']->get($order->promo_code_id) : null, $order->promo_code_id, $order->code_usage_counted_at),
            $this->teksKode($order->referral_code_id ? $info['referral']->get($order->referral_code_id) : null, $order->referral_code_id, $order->code_usage_counted_at),
            $this->teksCashback($order),
            $this->waktu($order->lms_enrolled_at),
            $this->teksSertifikat($order, $info['sertifikat']),
            implode(' | ', array_filter($catatan, fn ($c) => $c !== '')),
        ];

        return [AmankanSelExcel::baris($baris), $tambahan !== []];
    }

    /**
     * Catatan pendukung yang tidak mengubah kategori.
     *
     * @param  list<string>  $trxLain  midtrans_order_id lain di buku pembayaran (bukan order_id pesanan)
     * @return list<string>
     */
    private function catatanTambahan(PesanProgram $order, int $tagihan, array $trxLain, ?object $program, TagihanResolver $resolver): array
    {
        $catatan = [];

        if ($order->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE && $tagihan > 0) {
            $catatan[] = 'payment_type free tetapi tagihan Rp '.$this->angka($tagihan).' (tidak dilewati sebagai gratis).';
        }

        if ($tagihan === 0 && $order->payment_type !== MidtransPaymentService::PAYMENT_TYPE_FREE) {
            $catatan[] = 'Tagihan Rp0 tetapi payment_type bukan free (mungkin gratis/promo 100% sebelum payment_type dikenal).';
        }

        // Pesanan DP yang kemudian dilunasi: harga tetap nominal DP (transaksi Midtrans pertama), sisanya dibayar lewat jalur
        // lain (catatan manual admin). Midtrans hanya membuktikan bagian pertama, jadi dikatakan terang-terangan.
        if (in_array($order->status, [MidtransPaymentService::STATUS_PAID_FULL, 'full'], true)) {
            $hargaProgram = $program?->harga !== null ? $resolver->rupiah($program->harga) : null;
            $totalTagihan = $order->total_tagihan !== null
                ? (int) $order->total_tagihan
                : $resolver->rencana($order, $hargaProgram)->totalTagihan;
            $nominalMidtrans = $resolver->rupiah($order->harga);

            if ($totalTagihan > $nominalMidtrans) {
                $catatan[] = 'Total tagihan Rp '.$this->angka($totalTagihan).' lebih besar dari nominal transaksi Midtrans Rp '.$this->angka($nominalMidtrans)
                    .' (dulunya DP lalu dilunasi lewat jalur lain, atau harga program naik); Midtrans hanya membuktikan bagian pertama, lihat ledger_ringkas.';
            }
        }

        if ($trxLain !== []) {
            $catatan[] = 'Buku pembayaran memuat transaksi Midtrans lain ('.implode(', ', array_slice($trxLain, 0, 5)).'); command ini hanya mengaudit order_id pesanan.';
        }

        return $catatan;
    }

    /**
     * Ringkasan buku pembayaran (pembayaran_pesanan): jumlah baris berlaku per sumber dengan jenis, metode dan penanda bukti,
     * total aktif (refund mengurangi), dan jumlah baris yang di-void.
     *
     * @param  Collection<int, object>  $baris
     * @return array{0: string, 1: list<string>} ringkasan, dan midtrans_order_id yang bukan order_id pesanan
     */
    private function ringkasLedger(Collection $baris, string $orderId): array
    {
        if ($baris->isEmpty()) {
            return ['tidak ada baris pembayaran', []];
        }

        $aktif = $baris->whereNull('dibatalkan_at');
        $void = $baris->count() - $aktif->count();
        $bagian = [];
        $totalAktif = 0;

        foreach ($aktif->groupBy('sumber') as $sumber => $kelompok) {
            $nilai = $kelompok->sum(fn ($b) => $b->jenis === PembayaranPesanan::JENIS_REFUND ? -(int) $b->nominal : (int) $b->nominal);
            $totalAktif += $nilai;
            $metode = $kelompok->pluck('metode')->filter()->unique();
            $rinci = array_filter([
                'jenis '.$kelompok->pluck('jenis')->unique()->implode('+'),
                $metode->isNotEmpty() ? 'metode '.$metode->implode(',') : null,
                $kelompok->contains(fn ($b) => trim((string) $b->no_kwitansi) !== '') ? 'kwitansi' : null,
                $kelompok->contains(fn ($b) => trim((string) $b->catatan) !== '') ? 'catatan' : null,
                $kelompok->contains(fn ($b) => trim((string) $b->bukti_bayar) !== '') ? 'bukti' : null,
            ]);
            $bagian[] = $this->bersih("{$sumber} {$kelompok->count()}x Rp ".$this->angka($nilai).' ('.implode('; ', $rinci).')');
        }

        $bagian[] = 'aktif Rp '.$this->angka($totalAktif);

        if ($void > 0) {
            $bagian[] = "void {$void}x";
        }

        $lain = $baris
            ->where('sumber', PembayaranPesanan::SUMBER_MIDTRANS)
            ->pluck('midtrans_order_id')
            ->filter(fn ($m) => $m !== null && trim((string) $m) !== '' && trim((string) $m) !== trim($orderId))
            ->map(fn ($m) => $this->bersih((string) $m))
            ->unique()
            ->values()
            ->all();

        return [implode(' | ', $bagian), $lain];
    }

    /**
     * Ringkasan log aktivitas pesanan: jumlah per event dan perubahan status (dari/ke, id pelaku, waktu). Tanpa nama pelaku.
     *
     * @param  list<object>  $entri  baris activity_log dengan properti tambahan `subjek` (pesanan|pembayaran)
     * @return list<string>
     */
    private function ringkasLog(array $entri): array
    {
        if ($entri === []) {
            return [];
        }

        $hitung = [];
        $perubahan = [];

        foreach ($entri as $e) {
            $kunci = $e->subjek.' '.($e->event ?? '-');
            $hitung[$kunci] = ($hitung[$kunci] ?? 0) + 1;

            $prop = is_string($e->properties) ? json_decode($e->properties, true) : null;
            $baru = $prop['attributes']['status'] ?? null;

            if (is_array($prop) && $baru !== null && $e->subjek === 'pesanan' && ($e->event ?? null) === 'updated') {
                $lama = $prop['old']['status'] ?? '?';
                $pelaku = $e->causer_id !== null ? 'user#'.$e->causer_id : 'sistem';
                $perubahan[] = $this->bersih("status {$lama} -> {$baru} oleh {$pelaku} pada ".substr((string) $e->created_at, 0, 16));
            }
        }

        $teks = [];
        foreach ($hitung as $kunci => $jumlah) {
            $teks[] = $this->bersih((string) $kunci).' '.$jumlah.'x';
        }

        $catatan = ['Log aktivitas: '.implode(', ', $teks)];

        if ($perubahan !== []) {
            $catatan[] = 'Perubahan status di log: '.implode('; ', array_slice($perubahan, -5));
        }

        return $catatan;
    }

    private function teksKode(mixed $kode, mixed $idKode, mixed $dihitungAt): string
    {
        if (! $idKode) {
            return '';
        }

        $label = $kode !== null ? $this->bersih((string) $kode) : 'id '.$idKode.' (kode tidak ditemukan)';

        return $label.($dihitungAt !== null ? ' (kuota dihitung '.$this->waktu($dihitungAt).')' : ' (kuota belum dihitung)');
    }

    private function teksCashback(PesanProgram $order): string
    {
        $nilai = (int) round((float) ($order->cashback_amount ?? 0));

        if (! $order->referral_code_id || $nilai <= 0) {
            return '';
        }

        return (string) $nilai.($order->cashback_transferred ? ' (sudah ditransfer '.$this->waktu($order->cashback_transferred_at).')' : ' (belum ditransfer)');
    }

    /** @param  array<string, list<int>>|null  $sertifikat  null = pengecekan sertifikat gagal (lihat muatSertifikat) */
    private function teksSertifikat(PesanProgram $order, ?array $sertifikat): string
    {
        if ($sertifikat === null) {
            return 'tidak bisa diperiksa';
        }

        $program = $sertifikat[$this->normalEmail($order->email)] ?? [];

        if ($program === []) {
            return 'tidak';
        }

        return in_array((int) $order->id_program, $program, true) ? 'ya (program ini)' : 'ya (program lain)';
    }

    // ------------------------------------------------------------------
    // Berkas CSV
    // ------------------------------------------------------------------

    /**
     * Nama dasar berkas yang belum dipakai (baik {nama}.csv maupun {nama}-ok.csv): audit-paid-YmdHi, lalu YmdHis, lalu
     * dengan penghitung. Berkas lama tidak pernah ditimpa (dua kali jalan dalam satu menit).
     */
    private function pilihNamaBerkas(bool $denganOk): string
    {
        $disk = Storage::disk('local');
        $sekarang = now();
        $kandidat = ['audit-paid-'.$sekarang->format('YmdHi'), 'audit-paid-'.$sekarang->format('YmdHis')];

        for ($i = 2; $i < 100; $i++) {
            $kandidat[] = 'audit-paid-'.$sekarang->format('YmdHis').'-'.$i;
        }

        foreach ($kandidat as $stem) {
            $dipakai = $disk->exists(self::FOLDER_KELUARAN.'/'.$stem.'.csv')
                || ($denganOk && $disk->exists(self::FOLDER_KELUARAN.'/'.$stem.'-ok.csv'));

            if (! $dipakai) {
                return $stem;
            }
        }

        // Praktis tidak tercapai (100 kali jalan dalam satu detik); akhiran acak menjamin tidak menimpa.
        return 'audit-paid-'.$sekarang->format('YmdHis').'-'.bin2hex(random_bytes(4));
    }

    /**
     * Buka berkas baru (mode 'x': gagal bila sudah ada, tidak pernah menimpa), tulis BOM UTF-8 dan header. Izin 0600 karena
     * isinya nama, email, dan telepon.
     *
     * @return array{handle: resource, path: string}
     */
    private function bukaCsv(string $nama): array
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::FOLDER_KELUARAN);
        $path = $disk->path(self::FOLDER_KELUARAN.'/'.$nama);

        $handle = @fopen($path, 'x');

        if ($handle === false) {
            throw new \RuntimeException('Tidak bisa membuat berkas laporan baru di '.self::FOLDER_KELUARAN.'/ (sudah ada atau folder tidak bisa ditulis).');
        }

        @chmod($path, 0600);
        fwrite($handle, "\xEF\xBB\xBF");
        $this->tulisCsv($handle, self::KOLOM_CSV);

        return ['handle' => $handle, 'path' => $path];
    }

    /**
     * @param  resource  $handle
     * @param  list<mixed>  $baris
     */
    private function tulisCsv($handle, array $baris): void
    {
        fputcsv($handle, $baris, ';', '"', '');
    }

    // ------------------------------------------------------------------
    // Keluaran layar dan log
    // ------------------------------------------------------------------

    private function cetakPembuka(bool $tanpaMidtrans): void
    {
        $produksi = (bool) config('midtrans.is_production');

        $this->line('Audit pesanan lunas lama (READ-ONLY: tidak ada data yang diubah).');
        $this->line('Lingkungan Midtrans: '.($produksi ? 'PRODUKSI' : 'SANDBOX'));

        if ($tanpaMidtrans) {
            $this->line('Mode: --tanpa-midtrans (tidak ada panggilan ke Midtrans; pesanan ber-order_id dicatat BELUM_DICEK).');

            return;
        }

        $this->line('Bila proses terputus, lanjutkan dengan --mulai-id=<angka pada baris kemajuan terakhir> (dicetak tiap '.self::UKURAN_POTONGAN.' pesanan).');

        if (! $produksi) {
            $this->warn('PERINGATAN: lingkungan Midtrans bukan produksi. Transaksi pesanan asli tidak ada di sandbox, sehingga hasilnya akan didominasi TIDAK_ADA_DI_MIDTRANS. Jalankan dengan server key produksi di server produksi.');
        }

        if (trim((string) config('midtrans.server_key')) === '') {
            $this->warn('PERINGATAN: MIDTRANS_SERVER_KEY kosong; semua pengecekan akan GAGAL_CEK.');
        }
    }

    private function cetakRingkasan(string $pathUtama, ?string $pathOk): void
    {
        $rentang = $this->dicek > 0 && $this->tanggalAwal !== null
            ? " (dari {$this->tanggalAwal} s.d. {$this->tanggalAkhir})"
            : '';

        $this->newLine();

        if ($this->dihentikanDini) {
            $this->warn("DIHENTIKAN LEBIH AWAL: {$this->gagalBeruntun} panggilan Midtrans gagal berturut-turut (id {$this->awalRangkaianGagal} s.d. {$this->akhirRangkaianGagal}); pesanan sesudahnya, bila ada, belum dicek.");
            $this->warn("Periksa MIDTRANS_SERVER_KEY, lingkungan (produksi/sandbox), koneksi, atau batas laju Midtrans, lalu lanjutkan dengan --mulai-id={$this->awalRangkaianGagal}.");
            $this->newLine();
        }

        $this->line("Dicek: {$this->dicek} pesanan lunas{$rentang}");

        $tampil = array_filter(
            self::URUTAN_KATEGORI,
            fn (string $k) => $k !== self::KATEGORI_BELUM_DICEK || $this->tally[$k]['jumlah'] > 0 || $this->option('tanpa-midtrans'),
        );

        $lebarAngka = 1;
        foreach ($tampil as $k) {
            $lebarAngka = max($lebarAngka, strlen($this->angka($this->tally[$k]['nilai'])));
        }

        foreach ($tampil as $kategori) {
            $jumlah = $this->tally[$kategori]['jumlah'];

            if ($kategori === self::KATEGORI_GAGAL_CEK) {
                $akhir = $jumlah > 0 ? '   (ulangi: --mulai-id='.min($this->idGagalCek).')' : '';
                $this->line(sprintf('%-25s%6d%s', $kategori, $jumlah, $akhir));

                continue;
            }

            $this->line(sprintf('%-25s%6d   Rp %s', $kategori, $jumlah, str_pad($this->angka($this->tally[$kategori]['nilai']), $lebarAngka, ' ', STR_PAD_LEFT)));

            if ($kategori === self::KATEGORI_OK && $this->okDenganCatatan > 0) {
                $this->line(sprintf('%-25s%6d   %s', '  OK dengan catatan', $this->okDenganCatatan, $this->petunjukOkDenganCatatan($pathOk)));
            }
        }

        $this->line(sprintf('%-25s%6d', 'Gratis dilewati', $this->gratisDilewati));
        $this->line(sprintf('%-25s%6d', 'Manual dilewati', $this->manualDilewati));
        $this->line('Nilai Rp = jumlah tagihan (harga + biaya admin) pesanan pada kategori itu.');

        if ($this->idGagalCek !== []) {
            $daftar = array_slice($this->idGagalCek, 0, self::MAKS_ID_GAGAL_DICETAK);
            $this->line('Id GAGAL_CEK: '.implode(', ', $daftar).(count($this->idGagalCek) > count($daftar) ? ', ...' : ''));
        }

        $this->line('File: '.$this->pathTampil($pathUtama));

        if ($pathOk !== null) {
            $this->line('File OK: '.$this->pathTampil($pathOk));
        }

        $this->line('Berkas memuat nama, email, dan telepon (semua kategori kecuali OK): unduh lewat File Manager, lalu hapus dari server.');
    }

    /** Penjelasan sub-baris "OK dengan catatan": Midtrans hanya membuktikan sebagian, dan di mana daftarnya. */
    private function petunjukOkDenganCatatan(?string $pathOk): string
    {
        $arah = $pathOk !== null
            ? 'lihat File OK di bawah'
            : 'baris OK tidak ditulis ke CSV, ulangi dengan --sertakan-ok untuk daftarnya';

        return '(Midtrans hanya membuktikan sebagian: DP lalu dilunasi lewat jalur lain, atau ada transaksi Midtrans lain; '.$arah.')';
    }

    /** Path relatif terhadap folder aplikasi bila bisa (mis. storage/app/audit/audit-paid-20261213-1530.csv). */
    private function pathTampil(string $path): string
    {
        $dasar = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, $dasar) ? substr($path, strlen($dasar)) : $path;
    }

    /** Satu baris log: hitungan, id GAGAL_CEK, dan kelas exception. Tanpa nama, email, atau telepon. */
    private function catatLog(): void
    {
        $ringkasan = array_map(fn (array $t) => $t['jumlah'], $this->tally);

        $konteks = [
            'dicek' => $this->dicek,
            'kategori' => $ringkasan,
            'gratis_dilewati' => $this->gratisDilewati,
            'manual_dilewati' => $this->manualDilewati,
            'ok_dengan_catatan' => $this->okDenganCatatan,
        ];

        if ($this->idGagalCek !== []) {
            $konteks['id_gagal_cek'] = array_slice($this->idGagalCek, 0, 200);
            $konteks['kelas_exception'] = $this->kelasException;
        }

        if ($this->dihentikanDini) {
            $konteks['dihentikan_dini'] = true;
            $konteks['gagal_beruntun'] = $this->gagalBeruntun;
            $konteks['mulai_ulang_dari_id'] = $this->awalRangkaianGagal;
        }

        Log::info('payments:audit-paid selesai', $konteks);
    }

    // ------------------------------------------------------------------
    // Pembantu teks
    // ------------------------------------------------------------------

    /**
     * Teks dari kolom respons Midtrans untuk sel CSV: nilai pertama yang ada dan berupa skalar. Array/objek (respons tak lazim)
     * dikosongkan, karena dikonversi ke teks melempar exception dan menghentikan seluruh run.
     */
    private function teksRespons(object $trx, string ...$kunci): string
    {
        foreach ($kunci as $kunciIni) {
            $nilai = $trx->{$kunciIni} ?? null;

            if (is_scalar($nilai)) {
                return $this->bersih((string) $nilai);
            }
        }

        return '';
    }

    private function waktu(mixed $nilai): string
    {
        if ($nilai === null || $nilai === '') {
            return '';
        }

        return Carbon::parse($nilai)->format('Y-m-d H:i:s');
    }

    private function angka(int $nilai): string
    {
        return substr(Rupiah::format($nilai), 3);
    }

    private function normalEmail(mixed $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /** Karakter kontrol (tab, baris baru, dst.) diganti spasi: sel CSV tetap satu baris dan tidak bisa menyamar sebagai rumus. */
    private function bersih(string $teks): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $teks));
    }

    private function potong(string $teks, int $maks): string
    {
        return mb_strlen($teks) > $maks ? mb_substr($teks, 0, $maks).'...' : $teks;
    }
}
