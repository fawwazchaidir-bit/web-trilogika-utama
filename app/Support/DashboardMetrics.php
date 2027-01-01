<?php

namespace App\Support;

use App\Models\ESertif;
use App\Models\FbMessage;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\SertifikatKompetensi;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\PanelPembayaran;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Midtrans\Config as MidtransConfig;

/**
 * Satu-satunya sumber definisi angka dashboard admin/super-admin.
 *
 * Semua widget WAJIB memakai scope di sini; jangan menulis whereIn('status', [...])
 * sendiri di controller/view supaya angka antar widget tidak pernah berbeda.
 *
 * | Istilah              | Definisi                                                          |
 * |----------------------|-------------------------------------------------------------------|
 * | Lunas                | status di PAID_STATUSES dan payment_type bukan 'free'; jumlah     |
 * |                      | pesanan menurut status dan paid_at (pembayaran pertama), BUKAN    |
 * |                      | menurut uang yang diterima. Pesanan manual yang lunas IKUT        |
 * | Gratis               | payment_type = 'free' (dihitung terpisah, bukan Lunas/omzet)      |
 * | Menunggu bayar aktif | status di PENDING_STATUSES, dibuat dalam jendela sinkron (72 jam);|
 * |                      | tanpa pesanan manual (tidak ada pembayaran Midtrans yang ditunggu)|
 * | Menggantung          | status di PENDING_STATUSES, dibuat lebih lama dari jendela itu,   |
 * |                      | dan Midtrans belum pernah mengabarkan uang masuk; tanpa pesanan   |
 * |                      | manual (tidak pernah ikut Tandai batal massal)                    |
 * | Belum bayar (manual) | pesanan manual (payment_type manual) berstatus PENDING_STATUSES,  |
 * |                      | tanpa batas umur: daftar tagihan untuk admin, bukan "menggantung" |
 * | Perlu dicek          | seperti Menggantung, tetapi midtrans_status settlement/capture    |
 * |                      | (uang masuk, status belum lunas mis. nominal tidak cocok)         |
 * | Batal                | status = canceled                                                 |
 * | Omzet                | basis KAS: SUM(nilai bersih) baris pembayaran_pesanan yang        |
 * |                      | berlaku (tidak di-void) menurut dibayar_at; refund bernilai       |
 * |                      | negatif di bulan refund; admin_fee tidak masuk. Tidak memandang   |
 * |                      | status pesanan: uang yang sudah diterima tetap terhitung sampai   |
 * |                      | dikembalikan (refund) atau dibatalkan (void)                      |
 * | Piutang DP           | SUM(total_tagihan - total_dibayar) pesanan paid_dp yang masih     |
 * |                      | punya sisa, tanpa canceled dan soft-deleted (angka nyata, bukan   |
 * |                      | estimasi). Definisi tunggal: PesanProgram::scopeAdaSisaTagihan,   |
 * |                      | sama dengan filter "Ada sisa tagihan" di daftar pendaftar         |
 * | Periode              | bulan berjalan WIB (default) dengan pembanding MTD bulan lalu     |
 *
 * Pesanan lama yang belum di-backfill (total_tagihan NULL, antara migrate dan pembayaran:backfill) tidak punya baris
 * pembayaran: uangnya belum masuk omzet (dilaporkan sebagai tanpa_pembayaran), dan sisa piutangnya dihitung dari rencana
 * TagihanResolver yang sama dengan backfill (belum_dimigrasi), jadi tidak ada angka yang salah dan tidak ada error.
 *
 * Semua agregasi dikerjakan database (SUM/COUNT/GROUP BY) dan memakai SQL yang jalan di
 * MySQL (produksi) maupun SQLite (test): tanpa DATE_FORMAT/GREATEST, tanggal lewat bound parameter.
 */
class DashboardMetrics
{
    public const PERIODE_DEFAULT = 'bulan-ini';

    /** Whitelist ?periode= beserta labelnya. */
    public const PERIODE = [
        'bulan-ini' => 'Bulan ini',
        'bulan-lalu' => 'Bulan lalu',
        '30-hari' => '30 hari',
        'tahun-ini' => 'Tahun ini',
    ];

    /** Lama cache hasil hitungan (menit), supaya dashboard tetap cepat di shared hosting. */
    public const CACHE_MENIT = 5;

    /** Pesanan DP yang sudah dibayar (termasuk nilai lama 'dp'): menunggu pelunasan. */
    public const DP_STATUSES = [MidtransPaymentService::STATUS_PAID_DP, 'dp'];

    /** Jadwal yang dianggap "berjalan": pendaftaran dibuka maupun sudah ditutup. */
    public const JADWAL_BERJALAN = ['open', 'closed'];

    /** Program favorit dihitung dari pesanan lunas sekian hari terakhir. */
    public const HARI_PROGRAM_FAVORIT = 90;

    /**
     * midtrans_status yang berarti uang sudah (atau sedang ditahan) diterima Midtrans. Pesanan
     * pending dengan status ini bukan "ditinggal": butuh pengecekan manual, bukan dibatalkan massal.
     */
    public const MIDTRANS_UANG_MASUK = ['settlement', 'capture'];

    /** Form FB Ads dihitung dari lead sekian hari terakhir. */
    public const HARI_LEAD = 30;

    /**
     * Tandai batal massal: jumlah pesanan yang dicek ke Midtrans per satu klik (satu panggilan
     * jaringan per pesanan). Sisanya menunggu klik berikutnya, bukan dibatalkan tanpa dicek.
     */
    public const BATAS_SINKRON_BATAL = 50;

    /** Anggaran waktu (detik) seluruh pengecekan Midtrans dalam satu klik, di bawah batas waktu server web. */
    public const ANGGARAN_DETIK_SINKRON_BATAL = 20.0;

    /** Timeout (detik) satu panggilan status Midtrans: membuka koneksi dan keseluruhan. SDK-nya tanpa timeout bawaan. */
    public const CONNECT_TIMEOUT_MIDTRANS = 3;

    public const TIMEOUT_MIDTRANS = 8;

    /** Jumlah maksimal id/order_id dalam satu entri jejak audit; jumlah total tetap dicatat utuh. */
    public const BATAS_ID_LOG = 500;

    // v4: ditambah belum_bayar_manual (v3: omzet dari pembayaran, piutang_dp menggantikan sisa_dp); kunci lama kedaluwarsa sendiri.
    private const CACHE_PREFIX = 'dashboard:v4:';

    // ------------------------------------------------------------------
    // Periode
    // ------------------------------------------------------------------

    /** Normalisasi ?periode= ke nilai whitelist; apa pun yang tidak dikenal jatuh ke default. */
    public static function periodeValid(mixed $periode): string
    {
        return is_string($periode) && array_key_exists($periode, self::PERIODE)
            ? $periode
            : self::PERIODE_DEFAULT;
    }

    /**
     * Rentang periode terpilih beserta pembandingnya (zona waktu aplikasi = WIB).
     * Bulan ini dibanding bulan lalu pada rentang tanggal yang sama (MTD vs MTD).
     *
     * @return array{key: string, label: string, start: Carbon, end: Carbon, prev_start: Carbon, prev_end: Carbon, bucket: string}
     */
    public static function rentang(string $periode, ?CarbonInterface $sekarang = null): array
    {
        $periode = self::periodeValid($periode);
        $sekarang = ($sekarang ? Carbon::instance($sekarang) : now())->copy();

        // Pembanding "sampai tanggal yang sama" (MTD/YTD) untuk periode yang masih berjalan;
        // periode yang sudah penuh (bulan lalu, 30 hari) dibanding dengan periode penuh sebelumnya.
        switch ($periode) {
            case 'bulan-lalu':
                $mulai = $sekarang->copy()->startOfMonth()->subMonthNoOverflow();
                $akhir = $mulai->copy()->endOfMonth();
                $prevMulai = $mulai->copy()->subMonthNoOverflow();
                $prevAkhir = $prevMulai->copy()->endOfMonth();
                $bucket = 'hari';
                break;
            case '30-hari':
                $mulai = $sekarang->copy()->subDays(29)->startOfDay();
                $akhir = $sekarang->copy();
                $prevMulai = $mulai->copy()->subDays(30);
                $prevAkhir = $mulai->copy()->subSecond();
                $bucket = 'hari';
                break;
            case 'tahun-ini':
                $mulai = $sekarang->copy()->startOfYear();
                $akhir = $sekarang->copy();
                $prevMulai = $mulai->copy()->subYear();
                $prevAkhir = $prevMulai->copy()->addSeconds($mulai->diffInSeconds($akhir));
                $bucket = 'bulan';
                break;
            default: // bulan-ini
                $mulai = $sekarang->copy()->startOfMonth();
                $akhir = $sekarang->copy();
                $prevMulai = $mulai->copy()->subMonthNoOverflow();
                $prevAkhir = $prevMulai->copy()->addSeconds($mulai->diffInSeconds($akhir));
                // Tanggal 31 tidak boleh melompat ke bulan berikutnya
                if ($prevAkhir->gt($prevMulai->copy()->endOfMonth())) {
                    $prevAkhir = $prevMulai->copy()->endOfMonth();
                }
                $bucket = 'hari';
        }

        return [
            'key' => $periode,
            'label' => self::PERIODE[$periode],
            'start' => $mulai,
            'end' => $akhir,
            'prev_start' => $prevMulai,
            'prev_end' => $prevAkhir,
            'bucket' => $bucket,
        ];
    }

    // ------------------------------------------------------------------
    // Definisi (query scope). Satu-satunya tempat status pesanan disebut.
    // ------------------------------------------------------------------

    /** Lama jendela "menunggu bayar aktif" (jam) = jendela sinkron payments:sync-pending (default 72). */
    public static function jamAktif(): int
    {
        $jam = (int) config('midtrans.reconcile_lookback_hours', 72);

        return $jam > 0 ? $jam : 72;
    }

    public static function batasAktif(): Carbon
    {
        return now()->subHours(self::jamAktif());
    }

    /** Lunas: status lunas dan bukan pesanan gratis. */
    public static function lunas(): Builder
    {
        return PesanProgram::query()
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->where(function ($q) {
                $q->whereNull('payment_type')
                    ->orWhere('payment_type', '!=', MidtransPaymentService::PAYMENT_TYPE_FREE);
            });
    }

    /** Lunas yang berupa DP (belum tentu sudah dilunasi penuh). */
    public static function dpLunas(): Builder
    {
        return self::lunas()->whereIn('status', self::DP_STATUSES);
    }

    /** Gratis (Rp0): dihitung terpisah, tidak masuk Lunas maupun omzet. */
    public static function gratis(): Builder
    {
        return PesanProgram::query()
            ->where('payment_type', MidtransPaymentService::PAYMENT_TYPE_FREE);
    }

    /**
     * Menunggu bayar (aktif): masih dalam jendela sinkron, layak di-follow-up admin. Pesanan manual tidak ikut: tidak ada
     * pembayaran Midtrans yang ditunggu; tagihannya dihitung terpisah di belumBayarManual().
     */
    public static function menungguAktif(): Builder
    {
        return PesanProgram::query()
            ->online()
            ->whereIn('status', MidtransPaymentService::PENDING_STATUSES)
            ->where('created_at', '>=', self::batasAktif());
    }

    /**
     * Belum bayar (manual): pesanan yang diinput admin untuk peserta yang membayar langsung dan belum melunasi, berapa pun
     * umurnya. Daftar tagihan untuk admin; tidak pernah "menggantung" dan tidak ikut Tandai batal massal.
     */
    public static function belumBayarManual(): Builder
    {
        return PesanProgram::query()
            ->manual()
            ->whereIn('status', MidtransPaymentService::PENDING_STATUSES);
    }

    /**
     * Menggantung: pending lewat jendela sinkron dan tidak ada tanda uang masuk dari Midtrans.
     * Pesanan yang midtrans_status-nya settlement/capture dikecualikan (lihat perluDicek()),
     * supaya tidak ikut dibatalkan massal.
     */
    public static function menggantung(): Builder
    {
        return self::pendingLewatJendela()
            ->where(function ($q) {
                $q->whereNull('midtrans_status')
                    ->orWhereNotIn('midtrans_status', self::MIDTRANS_UANG_MASUK);
            });
    }

    /**
     * Perlu dicek: pending lewat jendela sinkron, tetapi Midtrans sudah mengabarkan uang masuk
     * (mis. nominal tidak cocok sehingga status tidak naik jadi lunas). Tidak dibatalkan massal.
     */
    public static function perluDicek(): Builder
    {
        return self::pendingLewatJendela()
            ->whereIn('midtrans_status', self::MIDTRANS_UANG_MASUK);
    }

    /** Dasar menggantung() dan perluDicek(): hanya pesanan online; pesanan manual tidak punya transaksi Midtrans. */
    private static function pendingLewatJendela(): Builder
    {
        return PesanProgram::query()
            ->online()
            ->whereIn('status', MidtransPaymentService::PENDING_STATUSES)
            ->where('created_at', '<', self::batasAktif());
    }

    public static function batal(): Builder
    {
        return PesanProgram::query()
            ->where('status', MidtransPaymentService::STATUS_CANCELED);
    }

    /**
     * Pendaftar yang perlu ditindaklanjuti: menunggu bayar aktif + DP lunas (menunggu pelunasan). Cabang menunggu bayar
     * sama dengan menungguAktif() (tanpa pesanan manual; tagihan manual ada di kartu Belum bayar (manual)); DP lunas
     * termasuk pesanan manual, karena pelunasannya tetap perlu ditagih.
     */
    public static function perluFollowUp(): Builder
    {
        return PesanProgram::query()
            ->where(function ($q) {
                $q->whereIn('status', self::DP_STATUSES)
                    ->orWhere(function ($q2) {
                        $q2->online()
                            ->whereIn('status', MidtransPaymentService::PENDING_STATUSES)
                            ->where('created_at', '>=', self::batasAktif());
                    });
            });
    }

    /**
     * Tandai batal pesanan menggantung (aksi super-admin), dengan pengaman uang yang sudah masuk.
     *
     * "Menggantung" memakai status LOKAL. Pesanan yang webhook-nya terlewat dan sudah lewat jendela
     * sinkron (cron payments:sync-pending hanya menjangkau 72 jam terakhir) bisa saja sudah dibayar
     * di Midtrans. Karena itu tiap kandidat ditanyakan dulu ke Midtrans lewat MidtransPaymentService::sync():
     *  - sudah dibayar: status disinkronkan jadi lunas, TIDAK dibatalkan;
     *  - Midtrans bilang gagal/kedaluwarsa: sync sendiri yang menandainya batal;
     *  - belum ada transaksi (404), masih pending, atau pesanan gratis: aman dibatalkan massal;
     *  - uang masuk tetapi tidak cocok, atau status belum jelas (authorize, refund, dst.): dilewati;
     *  - Midtrans tidak terjangkau / error: dilewati, TIDAK dibatalkan (tidak tahu = jangan batalkan).
     *
     * Kerja jaringan dibatasi supaya satu request tidak menggantung: paling banyak $batas pesanan,
     * anggaran waktu $anggaranDetik, dan timeout per panggilan. Yang belum sempat dicek tetap
     * menggantung dan dilaporkan sebagai "belum diproses"; super-admin menekan tombolnya lagi.
     *
     * Pembatalan massal terjadi dalam satu transaksi: baris dikunci, kondisi menggantung dicek ulang
     * (pesanan yang sempat lunas lewat webhook tidak tersentuh), update berdasarkan daftar id yang
     * sama dengan yang dicatat ke jejak audit. Mass update tidak memicu observer, sama seperti sebelumnya.
     *
     * @return array{dibatalkan: int, jadi_lunas: int, perlu_dicek: int, gagal_cek: int, belum_diproses: int}
     */
    public static function tandaiBatalMenggantung(User $pelaku, ?int $batas = null, ?float $anggaranDetik = null): array
    {
        $batas = max(1, $batas ?? self::BATAS_SINKRON_BATAL);
        $anggaranDetik ??= self::ANGGARAN_DETIK_SINKRON_BATAL;

        $totalKandidat = self::menggantung()->count();
        $kandidat = self::menggantung()
            // Yang paling lama belum dicek didahulukan (pola yang sama dengan payments:sync-pending),
            // sehingga klik berikutnya tidak mengulang pesanan yang baru saja dicek dan dilewati.
            // Pesanan yang gagal dicek ikut digeser ke belakang (lihat geserKeBelakangAntrean).
            ->orderByRaw('payment_synced_at IS NOT NULL, payment_synced_at ASC')
            ->orderBy('id')
            ->limit($batas)
            ->get();

        $periksa = self::periksaKeMidtrans($kandidat, $anggaranDetik);
        $belumDiproses = max(0, $totalKandidat - $periksa['diperiksa']);

        [$dibatalMassal, $berubahDiTengah] = DB::transaction(function () use ($periksa, $pelaku, $belumDiproses) {
            $dibatalMassal = [];

            if ($periksa['aman'] !== []) {
                // Dikunci dan dicek ulang di baris yang sama: pesanan yang sempat lunas di antara
                // pengecekan dan pembatalan tidak ikut. Daftar yang dicatat = daftar yang diubah.
                $baris = self::menggantung()
                    ->whereIn('id', array_keys($periksa['aman']))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id', 'order_id']);

                if ($baris->isNotEmpty()) {
                    self::menggantung()
                        ->whereIn('id', $baris->modelKeys())
                        ->update(['status' => MidtransPaymentService::STATUS_CANCELED]);

                    $dibatalMassal = $baris->pluck('order_id', 'id')->all();
                }
            }

            // Kandidat aman yang statusnya berubah di tengah proses (mis. keburu lunas lewat webhook)
            $berubahDiTengah = count($periksa['aman']) - count($dibatalMassal);

            $semuaBatal = $dibatalMassal + $periksa['batal_midtrans'];
            ksort($semuaBatal);
            $idBatal = array_keys($semuaBatal);
            $orderIdBatal = array_values(array_filter($semuaBatal, fn ($orderId) => filled($orderId)));

            // Jejak audit: AuditLog::record (tampil di halaman Log Aktivitas super-admin; pelakunya diisi dari $pelaku,
            // waktunya dari created_at). Ditulis di dalam transaksi ini, tetapi mengikuti kontrak AuditLog: kegagalan
            // menulis log tidak menggagalkan aksi (dilaporkan lewat report()), kecuali deadlock/koneksi putus yang
            // memang mematikan transaksi dan dilempar ulang. Karena itu, bila log aktivitas gagal ditulis (record()
            // mengembalikan null), rincian yang sama ditulis ke log aplikasi pada level warning (produksi memakai
            // LOG_LEVEL=warning, jadi info tidak pernah tersimpan). Bila log aplikasinya pun gagal ditulis, exception
            // merambat dan pembatalan massal di transaksi ini ikut dibatalkan.
            // Batasnya: jaminan "tanpa jejak = rollback" hanya mencakup update massal pesanan 'aman' di transaksi ini.
            // Perubahan yang sudah dikerjakan sync() sebelum transaksi dibuka (dibatalkan oleh Midtrans, atau jadi
            // lunas) sudah ter-commit dan tidak ikut di-rollback; itu pembaruan status yang memang benar menurut
            // Midtrans, dan klik berikutnya tidak lagi melihatnya sebagai pesanan menggantung.
            // Hanya ditulis bila ada pesanan yang benar-benar berubah (dibatalkan atau jadi lunas). Klik
            // yang semuanya dilewati (Midtrans error, perlu ditinjau) tidak mengubah apa pun, dan entri
            // "batal massal" berjumlah 0 hanya menyesatkan saat audit.
            if ($semuaBatal !== [] || $periksa['jadi_lunas'] !== []) {
                $rincian = [
                    'jumlah' => count($semuaBatal),
                    'terpotong' => count($idBatal) > self::BATAS_ID_LOG || count($orderIdBatal) > self::BATAS_ID_LOG,
                    'id' => array_slice($idBatal, 0, self::BATAS_ID_LOG),
                    'order_id' => array_slice($orderIdBatal, 0, self::BATAS_ID_LOG),
                    'jumlah_batal_massal' => count($dibatalMassal),
                    'jumlah_batal_midtrans' => count($periksa['batal_midtrans']),
                    'jadi_lunas_id' => array_slice(array_keys($periksa['jadi_lunas']), 0, self::BATAS_ID_LOG),
                    'jumlah_jadi_lunas' => count($periksa['jadi_lunas']),
                    'jumlah_dilewati' => $periksa['perlu_dicek'] + $berubahDiTengah,
                    'jumlah_gagal_cek' => $periksa['gagal_cek'],
                    'jumlah_belum_diproses' => $belumDiproses,
                ];

                if (AuditLog::record('pesanan_batal_massal', null, $rincian, 'admin', $pelaku) === null) {
                    Log::warning('Dashboard: pesanan menggantung ditandai batal massal (jejak di Log Aktivitas gagal ditulis)', [
                        'aksi' => 'pesanan_batal_massal',
                        'pelaku_id' => $pelaku->id,
                        'pelaku_email' => $pelaku->email,
                        'waktu' => now()->toIso8601String(),
                    ] + $rincian);
                }
            }

            return [$dibatalMassal, $berubahDiTengah];
        });

        // Sinkron bisa mengubah pesanan jadi lunas/batal juga, bukan hanya pembatalan massal
        self::lupakanCache();

        return [
            'dibatalkan' => count($dibatalMassal) + count($periksa['batal_midtrans']),
            'jadi_lunas' => count($periksa['jadi_lunas']),
            'perlu_dicek' => $periksa['perlu_dicek'] + $berubahDiTengah,
            'gagal_cek' => $periksa['gagal_cek'],
            'belum_diproses' => $belumDiproses,
        ];
    }

    /**
     * Tanyakan kandidat ke Midtrans satu per satu (berurutan, dengan batas waktu) dan kelompokkan hasilnya.
     * Tidak ada yang dibatalkan di sini kecuali yang sync() sendiri tandai batal karena Midtrans bilang gagal.
     *
     * @param  Collection<int, PesanProgram>  $kandidat
     * @return array{aman: array<int, ?string>, batal_midtrans: array<int, ?string>, jadi_lunas: array<int, ?string>, perlu_dicek: int, gagal_cek: int, diperiksa: int}
     */
    private static function periksaKeMidtrans(Collection $kandidat, float $anggaranDetik): array
    {
        $layanan = app(MidtransPaymentService::class);
        $hasil = ['aman' => [], 'batal_midtrans' => [], 'jadi_lunas' => [], 'perlu_dicek' => 0, 'gagal_cek' => 0, 'diperiksa' => 0];

        // SDK Midtrans tanpa timeout bawaan, jadi jaringan yang macet bisa menahan request tanpa batas.
        // Dipasang hanya selama aksi ini (alur pembayaran lain tidak terpengaruh) lalu dikembalikan.
        // SDK mensyaratkan kunci CURLOPT_HTTPHEADER ada begitu opsi curl diisi.
        $opsiAsli = MidtransConfig::$curlOptions;
        MidtransConfig::$curlOptions = array_replace([CURLOPT_HTTPHEADER => []], $opsiAsli, [
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_MIDTRANS,
            CURLOPT_TIMEOUT => self::TIMEOUT_MIDTRANS,
        ]);

        $mulai = microtime(true);
        $idGagalCek = [];

        try {
            foreach ($kandidat->values() as $urutan => $pesanan) {
                // Satu pesanan selalu dicoba supaya setiap klik pasti membuat kemajuan
                if ($urutan > 0 && (microtime(true) - $mulai) >= $anggaranDetik) {
                    break;
                }

                $hasil['diperiksa']++;

                // Pengaman: pesanan manual (diinput admin, bayar langsung) tidak punya transaksi Midtrans dan tidak boleh
                // dibatalkan massal. menggantung() sudah mengecualikannya; ini menjaga bila ada yang lolos ke kandidat.
                // Dihitung "dilewati" (perlu_dicek), tidak ditanyakan ke Midtrans, tidak masuk daftar aman.
                if ($pesanan->isManual()) {
                    $hasil['perlu_dicek']++;

                    continue;
                }

                try {
                    $status = $layanan->sync($pesanan);
                } catch (\Throwable $e) {
                    // Bukan hanya jaringan (sync() sudah menangkapnya): mis. baris hilang di tengah proses
                    report($e);
                    $hasil['gagal_cek']++;
                    $idGagalCek[] = $pesanan->getKey();

                    continue;
                }

                $idPesanan = $pesanan->getKey();

                if (in_array($status, [MidtransPaymentService::RESULT_NOT_FOUND, MidtransPaymentService::RESULT_FREE], true)
                    || ($status === MidtransPaymentService::RESULT_PENDING && $pesanan->midtrans_status === 'pending')) {
                    $hasil['aman'][$idPesanan] = $pesanan->order_id;
                } elseif ($status === MidtransPaymentService::RESULT_CANCELED) {
                    $hasil['batal_midtrans'][$idPesanan] = $pesanan->order_id;
                } elseif (in_array($status, [MidtransPaymentService::RESULT_PAID, MidtransPaymentService::RESULT_ALREADY_PAID], true)) {
                    $hasil['jadi_lunas'][$idPesanan] = $pesanan->order_id;
                } elseif ($status === MidtransPaymentService::RESULT_ERROR) {
                    $hasil['gagal_cek']++;
                    $idGagalCek[] = $idPesanan;
                } else {
                    // Uang masuk tetapi nominal tidak cocok, perlu ditinjau, atau status Midtrans belum jelas
                    $hasil['perlu_dicek']++;
                }
            }
        } finally {
            MidtransConfig::$curlOptions = $opsiAsli;
        }

        self::geserKeBelakangAntrean($idGagalCek);

        return $hasil;
    }

    /**
     * Pesanan yang gagal dicek dipindah ke belakang antrean dengan menandainya sebagai percobaan sinkron
     * terakhir (payment_synced_at = sekarang). sync() kembali sebelum apply() saat Midtrans error,
     * sehingga tanpa ini pesanan yang terus gagal tetap di urutan terdepan: sebanyak $batas pesanan
     * seperti itu mengisi seluruh slot tiap klik (klik kedua identik dengan pertama, padahal pesan hasil
     * menyuruh menekan lagi), dan beberapa yang menggantung sampai timeout menghabiskan anggaran waktu.
     *
     * Query dasar tanpa Eloquent: tidak menyentuh updated_at dan tidak memicu observer, karena yang
     * berubah hanya urutan antrean, bukan pesanannya.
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

    /** Label Indonesia + kelas badge untuk status pesanan (D10). @return array{0: string, 1: string} */
    public static function labelStatus(PesanProgram $pesanan): array
    {
        if ($pesanan->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            return ['Gratis', 'bg-info'];
        }

        return match ($pesanan->status) {
            MidtransPaymentService::STATUS_PROCESS_DP => ['Menunggu DP', 'bg-warning text-dark'],
            MidtransPaymentService::STATUS_PROCESS_FULL => ['Menunggu Pelunasan', 'bg-warning text-dark'],
            MidtransPaymentService::STATUS_PAID_DP, 'dp' => ['DP Lunas', 'bg-primary'],
            MidtransPaymentService::STATUS_PAID_FULL, 'full' => ['Lunas', 'bg-success'],
            MidtransPaymentService::STATUS_CANCELED => ['Batal', 'bg-danger'],
            default => [(string) $pesanan->status, 'bg-secondary'],
        };
    }

    // ------------------------------------------------------------------
    // Ringkasan (di-cache 5 menit per periode dan per peran)
    // ------------------------------------------------------------------

    /**
     * Seluruh angka dashboard. Hasil berbeda per peran: bagian 'omzet' (omzet dan rata-rata
     * transaksi) hanya dihitung dan disimpan untuk super-admin, sehingga admin biasa tidak
     * pernah menerima datanya, juga lewat cache (kunci cache dipisah per peran). Piutang DP
     * ('piutang_dp') ikut dihitung untuk kedua peran; 'batal_berbayar' memuat nominal hanya untuk super-admin.
     * Berisi skalar/array saja (aman untuk cache). Cache dilupakan PembayaranService setiap pembayaran
     * ditulis (lihat lupakanCache), jadi angka kas tidak menunggu TTL.
     *
     * @return array<string, mixed>
     */
    public static function ringkasan(string $periode, bool $superAdmin): array
    {
        $periode = self::periodeValid($periode);

        return Cache::remember(
            self::cacheKey($periode, $superAdmin),
            now()->addMinutes(self::CACHE_MENIT),
            fn () => self::hitung($periode, $superAdmin)
        );
    }

    /** Hapus cache semua periode dan peran (dipanggil setelah data berubah, mis. tandai batal massal). */
    public static function lupakanCache(): void
    {
        foreach (array_keys(self::PERIODE) as $periode) {
            foreach ([true, false] as $superAdmin) {
                Cache::forget(self::cacheKey($periode, $superAdmin));
            }
        }
    }

    private static function cacheKey(string $periode, bool $superAdmin): string
    {
        return self::CACHE_PREFIX.$periode.':'.($superAdmin ? 'super' : 'admin');
    }

    /** @return array<string, mixed> */
    private static function hitung(string $periode, bool $superAdmin): array
    {
        $r = self::rentang($periode);
        $paidAt = [$r['start'], $r['end']];

        $data = [
            'lunas' => [
                'jumlah' => self::lunas()->whereBetween('paid_at', $paidAt)->count(),
                'jumlah_sebelumnya' => self::lunas()->whereBetween('paid_at', [$r['prev_start'], $r['prev_end']])->count(),
                'dp' => self::dpLunas()->whereBetween('paid_at', $paidAt)->count(),
            ],
            'gratis' => self::gratis()->whereBetween('paid_at', $paidAt)->count(),
            'menunggu_aktif' => self::menungguAktif()->count(),
            'menggantung' => self::menggantung()->count(),
            'belum_bayar_manual' => self::belumBayarManualAngka(),
            'perlu_dicek' => self::perluDicek()->count(),
            'batal' => self::batal()->whereBetween('created_at', $paidAt)->count(),
            'piutang_dp' => self::piutangDp(),
            'batal_berbayar' => self::batalBerbayar($superAdmin),
            'grafik' => self::grafik($r),
            'program_favorit' => self::programFavorit($superAdmin),
            'fb_ads' => self::fbAdsLead(),
            'esertif' => self::hitungStatus(ESertif::query()),
            'kompetensi' => self::hitungStatus(SertifikatKompetensi::query()),
        ];

        if ($superAdmin) {
            $data['omzet'] = self::omzet($r);
        }

        return $data;
    }

    /**
     * Angka kartu "Belum bayar (manual)": jumlah pesanan dan total tagihannya (belum ada pembayaran yang masuk pada
     * status ini, jadi tagihan = sisa). Hanya angka, tanpa data peserta.
     *
     * @return array{jumlah: int, nominal: float}
     */
    private static function belumBayarManualAngka(): array
    {
        $baris = self::belumBayarManual()
            ->selectRaw('COUNT(*) as jumlah, COALESCE(SUM(CAST(pesan_programs.total_tagihan AS SIGNED) - CAST(pesan_programs.total_dibayar AS SIGNED)), 0) as nominal')
            ->toBase()
            ->first();

        return ['jumlah' => (int) $baris->jumlah, 'nominal' => max(0.0, (float) $baris->nominal)];
    }

    /**
     * Omzet = uang yang benar-benar diterima (basis kas): SUM(nilai bersih) baris pembayaran yang berlaku menurut
     * dibayar_at. Refund bernilai negatif pada tanggal refund (bukan tanggal pembayaran aslinya), baris yang di-void
     * tidak dihitung, admin_fee tidak ikut (biaya Midtrans yang dibebankan ke pembeli). Plus rata-rata, pembanding, dan
     * rincian per hari/bulan untuk grafik. Hanya untuk super-admin.
     *
     * Rata-rata nilai transaksi = omzet / jumlah pembayaran masuk (refund tidak menambah jumlah), karena satu pesanan
     * bisa punya beberapa pembayaran (DP lalu pelunasan) dan "Lunas" dihitung dari status, bukan dari uang.
     *
     * @return array<string, mixed>
     */
    private static function omzet(array $r): array
    {
        $sekarang = self::sumOmzet($r['start'], $r['end']);
        $sebelumnya = self::sumOmzet($r['prev_start'], $r['prev_end']);
        $jumlahPembayaran = self::pembayaranBerlaku()
            ->where('jenis', '!=', PembayaranPesanan::JENIS_REFUND)
            ->whereBetween('dibayar_at', [$r['start'], $r['end']])
            ->count();

        return [
            'total' => $sekarang,
            'sebelumnya' => $sebelumnya,
            'persen' => $sebelumnya > 0 ? round(($sekarang - $sebelumnya) / $sebelumnya * 100, 1) : null,
            'rata_rata' => $jumlahPembayaran > 0 ? $sekarang / $jumlahPembayaran : 0.0,
            // Pesanan lunas yang uangnya belum tercatat sebagai pembayaran (data lama sebelum backfill): tidak bisa masuk
            // omzet; dimunculkan agar selisihnya terlihat.
            'tanpa_pembayaran' => self::lunasTanpaPembayaran()->count(),
            'grafik' => self::grafikOmzet($r),
        ];
    }

    /** Pembayaran yang berlaku (belum di-void): satu-satunya dasar omzet. */
    public static function pembayaranBerlaku(): Builder
    {
        return PembayaranPesanan::query()->berlaku();
    }

    /**
     * Pesanan lunas (bukan gratis, tagihan lebih dari Rp0) yang tidak punya satu pun baris pembayaran berlaku. Normalnya
     * hanya pesanan lama sebelum pembayaran:backfill dijalankan; pesanan lunas tanpa nominal (tagihan Rp0) dikecualikan
     * karena tidak ada uang yang bisa dicatat. Untuk pesanan yang total_tagihan-nya masih NULL, nominal pertama (harga)
     * yang menentukan.
     */
    public static function lunasTanpaPembayaran(): Builder
    {
        return self::lunas()
            ->where(function ($q) {
                $q->where('total_tagihan', '>', 0)
                    ->orWhere(function ($q2) {
                        $q2->whereNull('total_tagihan')->where('harga', '>', 0);
                    });
            })
            ->whereDoesntHave('pembayaran', fn ($q) => $q->berlaku());
    }

    /**
     * SUM nilai bersih pembayaran berlaku pada rentang waktu bayar. Dikelompokkan menurut jam dinding yang tersimpan
     * (zona aplikasi, WIB), sama seperti paid_at di kode lama; rentang memakai Carbon zona aplikasi juga.
     * CAST AS SIGNED di PembayaranPesanan::SQL_NILAI_BERSIH wajib agar MySQL tidak menolak nilai negatif dari kolom UNSIGNED.
     */
    private static function sumOmzet(CarbonInterface $dari, CarbonInterface $sampai): float
    {
        $baris = self::pembayaranBerlaku()
            ->whereBetween('dibayar_at', [$dari, $sampai])
            ->selectRaw('COALESCE(SUM('.PembayaranPesanan::SQL_NILAI_BERSIH.'), 0) as omzet')
            ->toBase()
            ->first();

        return (float) $baris->omzet;
    }

    /**
     * Piutang DP = sisa tagihan nyata (total_tagihan - total_dibayar) pesanan paid_dp yang masih punya sisa, tanpa
     * canceled dan soft-deleted (menggantikan estimasi harga program - diskon - DP di #50). Definisi tunggal ada di
     * PesanProgram::scopeAdaSisaTagihan, sama dengan filter "Ada sisa tagihan" di daftar pendaftar yang dituju kartu,
     * sehingga jumlah di kartu = jumlah baris di daftar.
     *
     * Pesanan lama yang total_tagihan-nya masih NULL (belum di-backfill) ikut dihitung dengan rencana TagihanResolver
     * yang sama dengan backfill (PanelPembayaran::angkaDaftar), dan jumlahnya dilaporkan di belum_dimigrasi supaya UI
     * dapat menyebutnya. Kelompok ini hanya ada di jendela antara migrate dan backfill, jadi dikerjakan per potongan.
     *
     * @return array{jumlah: int, nominal: float, belum_dimigrasi: int}
     */
    private static function piutangDp(): array
    {
        $pasti = PesanProgram::query()
            ->adaSisaTagihan()
            ->whereNotNull('total_tagihan')
            ->selectRaw('COUNT(*) as jumlah, COALESCE(SUM(CAST(pesan_programs.total_tagihan AS SIGNED) - CAST(pesan_programs.total_dibayar AS SIGNED)), 0) as nominal')
            ->toBase()
            ->first();

        $lama = PesanProgram::query()->adaSisaTagihan()->whereNull('total_tagihan');
        $jumlahLama = (clone $lama)->count();
        $nominalLama = 0;

        if ($jumlahLama > 0) {
            $lama->with('program:id,harga')->chunkById(500, function ($baris) use (&$nominalLama) {
                foreach ($baris as $pesanan) {
                    $nominalLama += PanelPembayaran::angkaDaftar($pesanan)['sisa'];
                }
            });
        }

        return [
            'jumlah' => (int) $pasti->jumlah + $jumlahLama,
            'nominal' => (float) $pasti->nominal + $nominalLama,
            'belum_dimigrasi' => $jumlahLama,
        ];
    }

    /**
     * Pesanan batal yang masih tercatat menerima uang (total_dibayar > 0, belum direfund). Uangnya tetap masuk omzet kas
     * sampai super-admin mencatat refund, jadi dimunculkan sebagai peringatan. Nominal hanya untuk super-admin.
     *
     * @return array{jumlah: int, nominal?: float}
     */
    private static function batalBerbayar(bool $superAdmin): array
    {
        $query = PesanProgram::query()
            ->where('status', MidtransPaymentService::STATUS_CANCELED)
            ->where('total_dibayar', '>', 0);

        if (! $superAdmin) {
            return ['jumlah' => $query->count()];
        }

        $baris = $query->selectRaw('COUNT(*) as jumlah, COALESCE(SUM(total_dibayar), 0) as nominal')->toBase()->first();

        return ['jumlah' => (int) $baris->jumlah, 'nominal' => (float) $baris->nominal];
    }

    /**
     * Dua garis per hari (per bulan untuk "Tahun ini"):
     *  - masuk: pendaftaran menurut created_at, unik per email + program per hari
     *    (klik ganda dan daftar ulang di hari yang sama dihitung satu);
     *  - lunas: pesanan Lunas menurut paid_at.
     * Selisih kedua garis = kebocoran konversi.
     *
     * @return array{labels: list<string>, masuk: list<int>, lunas: list<int>}
     */
    private static function grafik(array $r): array
    {
        // COUNT(DISTINCT a, b) tidak ada di SQLite, jadi unikkan dulu di subquery.
        $unik = PesanProgram::query()
            ->selectRaw('DATE(created_at) as tgl, LOWER(TRIM(email)) as surel, id_program')
            ->whereBetween('created_at', [$r['start'], $r['end']])
            ->groupBy('tgl', 'surel', 'id_program');

        $masuk = DB::query()
            ->fromSub($unik, 'unik')
            ->selectRaw('tgl, COUNT(*) as jml')
            ->groupBy('tgl')
            ->pluck('jml', 'tgl');

        $lunas = self::lunas()
            ->selectRaw('DATE(paid_at) as tgl, COUNT(*) as jml')
            ->whereBetween('paid_at', [$r['start'], $r['end']])
            ->groupBy('tgl')
            ->pluck('jml', 'tgl');

        [$kunci, $perBulan] = self::kunciGrafik($r);

        return [
            'labels' => array_values($kunci),
            'masuk' => self::isiGrafik($masuk, $kunci, $perBulan),
            'lunas' => self::isiGrafik($lunas, $kunci, $perBulan),
        ];
    }

    /**
     * Omzet per hari (per bulan untuk "Tahun ini"), kunci dan label sama dengan garis pendaftaran. Jumlah seluruh
     * nilainya = omzet periode (rentang dan sumber yang sama).
     *
     * @return array{labels: list<string>, nilai: list<float>}
     */
    private static function grafikOmzet(array $r): array
    {
        $perHari = self::pembayaranBerlaku()
            ->selectRaw('DATE(dibayar_at) as tgl, SUM('.PembayaranPesanan::SQL_NILAI_BERSIH.') as nilai')
            ->whereBetween('dibayar_at', [$r['start'], $r['end']])
            ->groupBy('tgl')
            ->toBase()
            ->pluck('nilai', 'tgl');

        [$kunci, $perBulan] = self::kunciGrafik($r);

        return ['labels' => array_values($kunci), 'nilai' => self::isiGrafik($perHari, $kunci, $perBulan, true)];
    }

    /**
     * Kunci sumbu-x grafik (Y-m-d per hari atau Y-m per bulan) beserta labelnya.
     *
     * @return array{0: array<string, string>, 1: bool} [kunci => label, apakah per bulan]
     */
    private static function kunciGrafik(array $r): array
    {
        $perBulan = $r['bucket'] === 'bulan';
        $kunci = [];

        if ($perBulan) {
            for ($d = $r['start']->copy()->startOfMonth(); $d->lte($r['end']); $d->addMonthNoOverflow()) {
                $kunci[$d->format('Y-m')] = $d->copy()->locale('id')->translatedFormat('M Y');
            }
        } else {
            for ($d = $r['start']->copy()->startOfDay(); $d->lte($r['end']); $d->addDay()) {
                $kunci[$d->format('Y-m-d')] = $d->copy()->locale('id')->translatedFormat('d M');
            }
        }

        return [$kunci, $perBulan];
    }

    /**
     * Petakan hasil GROUP BY tanggal ke kunci grafik (bulan = 7 karakter pertama), nol untuk yang kosong.
     *
     * @param  array<string, string>  $kunci
     * @return list<int|float>
     */
    private static function isiGrafik(Collection $perHari, array $kunci, bool $perBulan, bool $desimal = false): array
    {
        $hasil = array_fill_keys(array_keys($kunci), $desimal ? 0.0 : 0);

        foreach ($perHari as $tgl => $jumlah) {
            $k = $perBulan ? substr((string) $tgl, 0, 7) : (string) $tgl;
            if (array_key_exists($k, $hasil)) {
                $hasil[$k] += $desimal ? (float) $jumlah : (int) $jumlah;
            }
        }

        return array_values($hasil);
    }

    /**
     * Program paling diminati 90 hari terakhir.
     *  - Admin biasa: urut jumlah pesanan Lunas menurut paid_at (nominal tidak diambil).
     *  - Super-admin: urut OMZET PER PROGRAM = uang yang diterima (pembayaran berlaku menurut dibayar_at, refund
     *    negatif), sumber yang sama dengan kartu omzet. 'transaksi' tetap jumlah pesanan Lunas menurut status dan
     *    paid_at (sama untuk kedua peran), jadi satu program bisa punya omzet dari pelunasan tanpa transaksi baru.
     * Program terhapus diberi label "(Program terhapus)".
     *
     * @return list<array{label: string, transaksi: int, omzet?: float}>
     */
    private static function programFavorit(bool $superAdmin): array
    {
        $mulai = now()->subDays(self::HARI_PROGRAM_FAVORIT);

        if ($superAdmin) {
            $baris = self::pembayaranBerlaku()
                ->join('pesan_programs', 'pesan_programs.id', '=', 'pembayaran_pesanan.pesan_program_id')
                ->whereNotNull('pesan_programs.id_program')
                ->where('pembayaran_pesanan.dibayar_at', '>=', $mulai)
                ->groupBy('pesan_programs.id_program')
                ->selectRaw('pesan_programs.id_program as id_program, COALESCE(SUM('.PembayaranPesanan::SQL_NILAI_BERSIH.'), 0) as omzet')
                // Program yang uangnya sudah dikembalikan seluruhnya (omzet 0 atau negatif) bukan "favorit"
                ->having('omzet', '>', 0)
                ->orderByDesc('omzet')
                ->orderBy('pesan_programs.id_program')
                ->limit(5)
                ->toBase()
                ->get();

            $transaksi = self::lunas()
                ->whereIn('id_program', $baris->pluck('id_program'))
                ->where('paid_at', '>=', $mulai)
                ->selectRaw('id_program, COUNT(*) as jml')
                ->groupBy('id_program')
                ->toBase()
                ->pluck('jml', 'id_program');

            $baris->each(fn ($b) => $b->transaksi = (int) ($transaksi[$b->id_program] ?? 0));
        } else {
            $baris = self::lunas()
                ->whereNotNull('id_program')
                ->where('paid_at', '>=', $mulai)
                ->groupBy('id_program')
                ->selectRaw('id_program, COUNT(*) as transaksi')
                ->orderByDesc('transaksi')
                ->orderBy('id_program')
                ->limit(5)
                ->toBase()
                ->get();
        }

        $program = Program::withTrashed()
            ->whereIn('id', $baris->pluck('id_program'))
            ->get(['id', 'title', 'deleted_at'])
            ->keyBy('id');

        return $baris->map(function ($b) use ($program, $superAdmin) {
            $p = $program->get($b->id_program);
            $label = match (true) {
                $p === null => '(Program terhapus)',
                $p->trashed() => self::labelProgram($p->title).' (Program terhapus)',
                default => self::labelProgram($p->title),
            };

            $item = ['label' => $label, 'transaksi' => (int) $b->transaksi];
            if ($superAdmin) {
                $item['omzet'] = (float) $b->omzet;
            }

            return $item;
        })->all();
    }

    /**
     * Label program untuk grafik: judul bisa diisi admin atau webhook LMS dan tooltip ApexCharts
     * menyisipkan label lewat innerHTML, jadi tag HTML dibuang dan panjangnya dibatasi.
     */
    private static function labelProgram(?string $judul): string
    {
        $bersih = Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $judul))), 80);

        return $bersih !== '' ? $bersih : '(Tanpa judul)';
    }

    /**
     * Form FB Ads dengan lead terbanyak dalam 30 hari terakhir (lead = fb_messages).
     *
     * @return list<array{id: int, title: string, lead: int}>
     */
    private static function fbAdsLead(): array
    {
        return FbMessage::query()
            ->join('fb_ads', 'fb_ads.id', '=', 'fb_messages.fbads_id')
            ->where('fb_messages.created_at', '>=', now()->subDays(self::HARI_LEAD))
            ->groupBy('fb_ads.id', 'fb_ads.title')
            // Alias bukan "lead": LEAD kata cadangan di MySQL 8 dan selectRaw tidak memberi tanda kutip.
            ->selectRaw('fb_ads.id as id, fb_ads.title as title, COUNT(*) as jumlah_lead')
            ->orderByDesc('jumlah_lead')
            ->orderByDesc('fb_ads.id')
            ->limit(5)
            ->toBase()
            ->get()
            ->map(fn ($b) => ['id' => (int) $b->id, 'title' => (string) $b->title, 'lead' => (int) $b->jumlah_lead])
            ->all();
    }

    /**
     * Jumlah sertifikat per status (draft = antrean ACC super-admin, published = terbit).
     *
     * @return array{draft: int, published: int, total: int}
     */
    private static function hitungStatus(Builder $query): array
    {
        $per = $query->selectRaw('status, COUNT(*) as jml')->groupBy('status')->toBase()->pluck('jml', 'status');

        return [
            'draft' => (int) ($per['draft'] ?? 0),
            'published' => (int) ($per['published'] ?? 0),
            'total' => (int) $per->sum(),
        ];
    }

    // ------------------------------------------------------------------
    // Daftar (tidak di-cache: hanya 5 baris)
    // ------------------------------------------------------------------

    /**
     * Jadwal berjalan minggu ini: status open ATAU closed (kelas yang pendaftarannya sudah
     * ditutup tetap berjalan), beserta jumlah peserta lunas dan gratis per jadwal.
     *
     * Yang TIDAK dihitung: jadwal belajar mandiri (self-paced; jadwal bawaan program LMS berlaku 10 tahun sehingga
     * "berjalan" setiap pekan dan dulu memenuhi daftar, mendorong kelas yang sungguh berlangsung keluar) dan jadwal
     * milik program yang sudah dihapus. Mengembalikan SEMUA jadwal yang memenuhi syarat, urut menurut waktu mulai;
     * pembatasan baris tampilan (dan petunjuk "+N lainnya") dilakukan view.
     */
    public static function jadwalMingguIni(): Collection
    {
        $awal = now()->startOfWeek();
        $akhir = now()->endOfWeek();

        $jadwal = ProgramSchedule::with('program:id,title')
            ->whereHas('program')
            ->whereIn('status', self::JADWAL_BERJALAN)
            ->where(function ($q) use ($awal, $akhir) {
                $q->whereBetween('start_time', [$awal, $akhir])
                    ->orWhereBetween('end_time', [$awal, $akhir])
                    ->orWhere(function ($q2) use ($awal, $akhir) {
                        $q2->where('start_time', '<=', $awal)
                            ->where('end_time', '>=', $akhir);
                    });
            })
            ->orderBy('start_time', 'asc')
            ->orderBy('id', 'asc')
            ->get()
            ->reject(fn (ProgramSchedule $j) => $j->isSelfPaced())
            ->values();

        $ids = $jadwal->pluck('id');
        $lunas = self::lunas()->whereIn('program_schedule_id', $ids)
            ->selectRaw('program_schedule_id, COUNT(*) as jml')->groupBy('program_schedule_id')
            ->toBase()->pluck('jml', 'program_schedule_id');
        $gratis = self::gratis()->whereIn('program_schedule_id', $ids)
            ->selectRaw('program_schedule_id, COUNT(*) as jml')->groupBy('program_schedule_id')
            ->toBase()->pluck('jml', 'program_schedule_id');

        return $jadwal->each(function (ProgramSchedule $j) use ($lunas, $gratis) {
            $j->setAttribute('peserta_lunas', (int) ($lunas[$j->id] ?? 0));
            $j->setAttribute('peserta_gratis', (int) ($gratis[$j->id] ?? 0));
            $j->setAttribute('label_status', $j->status === 'open' ? 'Open' : 'Closed');
            $j->setAttribute('kelas_status', $j->status === 'open' ? 'bg-success' : 'bg-secondary');
        });
    }
}
