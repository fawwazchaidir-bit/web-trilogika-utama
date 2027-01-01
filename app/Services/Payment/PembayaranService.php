<?php

namespace App\Services\Payment;

use App\Exceptions\PembayaranDitolak;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use App\Services\Fms\FmsOutboxService;
use App\Support\AuditLog;
use App\Support\DashboardMetrics;
use Closure;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * SATU PINTU TULIS pembayaran pesanan. Webhook/sinkron Midtrans, tombol admin, pendaftar manual, dan backfill semuanya
 * lewat sini; tidak ada kode lain yang boleh menulis status lunas (paid_dp/paid_full), total_dibayar, atau lunas_at
 * (dijaga tes PembayaranSatuPintuTest).
 *
 * Prinsip:
 *  - Status pesanan DITURUNKAN dari pembayaran (hitungUlang): total_dibayar >= total_tagihan => paid_full; ada tetapi
 *    kurang => paid_dp. Kolom status tetap berisi nilai yang sama, jadi Enrollment LMS, ekspor, cashback, dan Meta Pixel
 *    tidak berubah. Perubahan status memakai save() sehingga PesanProgramObserver menghitung kuota kode tepat sekali.
 *  - Setiap method tulis berjalan dalam DB::transaction dan mengunci baris pesan_programs (lockForUpdate) lebih dulu,
 *    selalu dalam urutan yang sama (pesanan, lalu pembayaran) supaya tidak ada deadlock. Aman dipanggil dari luar
 *    transaksi maupun dari dalam transaksi yang sudah mengunci baris yang sama (MidtransPaymentService::apply): kunci
 *    kedua pada baris yang sama dalam koneksi/transaksi yang sama tidak menunggu dirinya sendiri. Hasil (status,
 *    paid_at, total_dibayar, dst.) disalin balik ke objek $pesanan milik pemanggil tanpa menyentuh atribut lain yang
 *    belum disimpan pemanggil (mis. midtrans_status di apply()).
 *  - Kegagalan bisnis dilempar sebagai PembayaranDitolak (pesan Indonesia siap tampil) SEBELUM ada yang ditulis.
 *  - Cache dashboard dilupakan SETELAH commit terluar (DB::afterCommit), supaya pembaca lain tidak mengisi ulang cache
 *    dengan angka lama di antara penghapusan cache dan commit.
 *
 * Data untuk catat() (array):
 *  - jenis        : dp | pelunasan | penuh | refund (wajib)
 *  - nominal      : rupiah bulat > 0, tanpa biaya admin (wajib)
 *  - dibayar_at   : Carbon/DateTime/string; "Y-m-d" saja = jam 12:00 (tidak bergeser hari di laporan), hari ini
 *                   dibatasi sampai sekarang; kosong = sekarang. Tidak boleh di masa depan dan tidak boleh sebelum
 *                   TANGGAL_TERAWAL (1 Januari 2000).
 *  - metode       : tunai | transfer_langsung | edc | lainnya (wajib untuk sumber manual)
 *  - sumber       : hanya 'manual' (bawaan); Midtrans dan migrasi punya jalur sendiri
 *  - no_kwitansi  : opsional, maks 100 karakter
 *  - bukti_bayar  : opsional; UploadedFile (jpg/jpeg/png/pdf, maks 2 MB; disimpan ke disk private bukti-bayar/Y/m
 *                   dengan nama acak) atau path string yang sudah tersimpan di bawah bukti-bayar/
 *  - catatan      : opsional, maks 2000 karakter; untuk refund ALASAN WAJIB (kunci 'alasan' juga diterima)
 */
class PembayaranService
{
    public const EVENT_DICATAT = 'pembayaran_dicatat';

    public const EVENT_DIBATALKAN = 'pembayaran_dibatalkan';

    public const EVENT_REFUND = 'pembayaran_refund';

    public const EVENT_ANGGAP_LUNAS = 'pembayaran_anggap_lunas';

    public const EVENT_BUKAN_PELUNASAN = 'pembayaran_bukan_pelunasan';

    public const EVENT_DIKOREKSI = 'pembayaran_dikoreksi';

    public const EVENT_DIKONFIRMASI = 'pembayaran_dikonfirmasi';

    public const EVENT_BACKFILL = 'pembayaran_backfill';

    public const EVENT_STATUS_DITURUNKAN = 'status_pesanan_diturunkan';

    public const EVENT_PESANAN_DIBATALKAN = 'pesanan_dibatalkan';

    /** Uang Midtrans yang masuk tetapi tidak bisa dibukukan otomatis (lihat laporkanMidtransPerluDitinjau). */
    public const EVENT_MIDTRANS_PERLU_DITINJAU = 'pembayaran_midtrans_perlu_ditinjau';

    public const SEBAB_SUDAH_LUNAS_TANPA_CATATAN = 'sudah_lunas_tanpa_catatan_midtrans';

    public const SEBAB_PESANAN_TIDAK_MENUNGGU = 'pesanan_tidak_menunggu_bayar';

    public const SEBAB_DI_VOID = 'pembayaran_midtrans_di_void';

    public const SEBAB_DIKEMBALIKAN = 'seluruh_pembayaran_dikembalikan';

    /** Seluruh event yang ditulis service ini; WAJIB terdaftar di ActivityLogController::EVENTS (dijaga tes). */
    public const EVENTS = [
        self::EVENT_DICATAT,
        self::EVENT_DIBATALKAN,
        self::EVENT_REFUND,
        self::EVENT_ANGGAP_LUNAS,
        self::EVENT_BUKAN_PELUNASAN,
        self::EVENT_DIKOREKSI,
        self::EVENT_DIKONFIRMASI,
        self::EVENT_BACKFILL,
        self::EVENT_STATUS_DITURUNKAN,
        self::EVENT_PESANAN_DIBATALKAN,
        self::EVENT_MIDTRANS_PERLU_DITINJAU,
    ];

    /** Ekstensi bukti bayar yang diterima (ditentukan dari isi berkas, bukan nama yang dikirim klien). */
    public const EKSTENSI_BUKTI = ['jpg', 'jpeg', 'png', 'pdf'];

    /** Batas ukuran bukti bayar (KB), sama dengan aturan form: max:2048. */
    public const MAKS_BUKTI_KB = 2048;

    /**
     * Tanggal bayar terawal yang diterima (tanggal, bukan jam). Bukan aturan bisnis yang rumit: tahun di bawah 1000
     * ditolak MySQL/MariaDB strict dengan error SQL (halaman 500 untuk admin yang salah ketik tahun di kolom tanggal,
     * mis. "0026"), dan tanggal sejauh itu hanya merusak grafik omzet dan ekspor. Dipakai juga oleh Form Request.
     */
    public const TANGGAL_TERAWAL = '2000-01-01';

    /**
     * Pembayaran manual yang IDENTIK (pesanan, jenis, nominal, metode, dan tanggal bayar yang sama) dengan baris yang
     * baru dicatat dalam jendela ini dianggap kiriman ganda (klik dua kali, formulir dikirim ulang karena halaman terasa
     * macet) dan ditolak. Kunci baris hanya mencegah kelebihan bayar; pelunasan SEBAGIAN dua kali tetap lolos aturan sisa
     * sehingga tercatat ganda tanpa penjaga ini. Dua cicilan sungguhan dengan angka dan tanggal yang persis sama dalam
     * hitungan detik tidak realistis; bila memang terjadi, cukup dicatat lagi setelah jendela lewat.
     */
    public const JENDELA_KEMBAR_DETIK = 15;

    /** Folder bukti bayar di disk 'local' (private; tidak bisa diakses lewat URL publik). */
    public const FOLDER_BUKTI = 'bukti-bayar';

    /**
     * Kedalaman pemanggilan method tulis service ini. Lebih dari 0 berarti penulisan model pesanan yang sedang terjadi
     * datang lewat pintu yang sah; PesanProgramObserver memakainya untuk mengenali penulis liar (sedangDiPintu()).
     */
    private static int $kedalamanPintu = 0;

    private const ATRIBUT_MILIK_SERVICE = [
        'status', 'paid_at', 'lunas_at', 'total_tagihan', 'total_dibayar', 'discount_amount', 'code_usage_counted_at', 'updated_at',
    ];

    /** Memo per instans: apakah kolom id/status transaksi Midtrans (migrasi integrasi FMS) sudah ada di pembayaran_pesanan. */
    private ?bool $kolomTransaksiAda = null;

    public function __construct(private TagihanResolver $resolver) {}

    // ------------------------------------------------------------------
    // Pencatatan
    // ------------------------------------------------------------------

    /**
     * Catat satu pembayaran (dp, pelunasan, penuh) atau refund (hanya super-admin).
     *
     * @param  array<string, mixed>  $data  lihat docblock kelas
     *
     * @throws PembayaranDitolak
     */
    public function catat(PesanProgram $pesanan, array $data, ?User $oleh = null): PembayaranPesanan
    {
        $input = $this->rapikanInput($data);

        if ($input['jenis'] === PembayaranPesanan::JENIS_REFUND) {
            $this->wajibSuperAdmin($oleh, 'Refund');
            if ($input['catatan'] === null) {
                throw PembayaranDitolak::alasanWajib('Alasan refund');
            }
        }

        // Berkas disimpan SEBELUM transaksi (IO tidak menahan kunci baris) dan dihapus bila pencatatan gagal.
        [$pathBukti, $buktiBaru] = $this->olahBukti($data['bukti_bayar'] ?? null);

        try {
            return $this->transaksi(function () use ($pesanan, $input, $pathBukti, $oleh) {
                $locked = $this->kunci($pesanan);
                $this->siapkan($locked);
                // Sebelum aturan lain: kiriman ganda mendapat pesan yang menjelaskan sebabnya, bukan "DP sudah ada" atau
                // "melebihi sisa" yang membingungkan admin yang baru saja berhasil mencatat.
                $this->tolakBilaKembar($locked, $input);
                $this->periksaCatat($locked, $input);

                $statusSebelumnya = $locked->status;

                $pembayaran = $this->simpanBaris($locked, [
                    'jenis' => $input['jenis'],
                    'nominal' => $input['nominal'],
                    'admin_fee' => 0,
                    'sumber' => PembayaranPesanan::SUMBER_MANUAL,
                    'metode' => $input['metode'],
                    'dibayar_at' => $input['dibayar_at'],
                    'no_kwitansi' => $input['no_kwitansi'],
                    'bukti_bayar' => $pathBukti,
                    'catatan' => $input['catatan'],
                    'dicatat_oleh' => $oleh?->getKey(),
                ]);

                $this->terapkanHitungUlang($locked);

                AuditLog::record(
                    $input['jenis'] === PembayaranPesanan::JENIS_REFUND ? self::EVENT_REFUND : self::EVENT_DICATAT,
                    $pembayaran,
                    $this->rincianLog($locked, $pembayaran) + ['status_sebelumnya' => $statusSebelumnya],
                    'admin',
                    $oleh,
                );

                $this->salin($locked, $pesanan);

                return $pembayaran;
            });
        } catch (Throwable $e) {
            if ($buktiBaru && $pathBukti !== null) {
                Storage::disk('local')->delete($pathBukti);
            }

            throw $e;
        }
    }

    /**
     * Refund: hanya super-admin, alasan wajib, maksimal sebesar total_dibayar. Boleh pada pesanan canceled.
     *
     * @param  array<string, mixed>  $data  kunci opsional catat() (dibayar_at, metode, no_kwitansi, bukti_bayar)
     *
     * @throws PembayaranDitolak
     */
    public function catatRefund(PesanProgram $pesanan, int $nominal, string $alasan, User $superAdmin, array $data = []): PembayaranPesanan
    {
        return $this->catat($pesanan, [
            ...$data,
            'jenis' => PembayaranPesanan::JENIS_REFUND,
            'nominal' => $nominal,
            'catatan' => $alasan,
        ], $superAdmin);
    }

    /**
     * Catat pembayaran dari transaksi Midtrans yang SUDAH LOLOS pengecekan nominal (gross_amount = harga + admin_fee,
     * dilakukan MidtransPaymentService::markPaid dan tidak diubah). Idempoten lewat midtrans_order_id yang unik:
     * dipanggil dua kali (webhook ganda, sinkron susulan) tetap satu baris.
     *
     * Jenis = dp bila status process_dp, selain itu penuh. Nominal = harga, admin_fee = admin_fee, metode = payment_type
     * Midtrans yang sebenarnya, dibayar_at = settlement_time/transaction_time Midtrans (zona Asia/Jakarta, tidak melewati
     * sekarang) atau sekarang. Uang Midtrans yang sampai ke method ini dicatat apa adanya, tanpa aturan "melebihi sisa".
     * Method ini hanya dipanggil untuk pesanan yang masih menunggu bayar (MidtransPaymentService::markPaid); uang yang
     * datang SETELAH pesanan lunas lewat jalur lain, dibatalkan, atau pembayarannya di-void tidak dibukukan di sini
     * melainkan dilaporkan (laporkanMidtransPerluDitinjau), supaya total dibayar tidak melampaui tagihan diam-diam.
     *
     * Mengembalikan baris pembayaran (baris lama bila sudah ada; periksa isVoid() bila baris itu pernah di-void), atau
     * null bila harga 0 sehingga tidak ada nominal untuk dicatat (kasus lama: lunas hanya karena biaya layanan).
     *
     * Integrasi FMS: bila fitur menyala (FmsKonfigurasi::aktif()) dan pembayaran layak dilaporkan, SATU baris outbox
     * (fms_outbox) ditulis di transaksi yang sama dengan baris buku (FmsOutboxService::catatAman). Hanya cabang baris
     * BARU yang menulisnya; kegagalannya tidak pernah menahan pencatatan uang; tidak ada HTTP atau email di sini.
     */
    public function catatDariMidtrans(PesanProgram $pesanan, object $transaction): ?PembayaranPesanan
    {
        return $this->transaksi(function () use ($pesanan, $transaction) {
            $locked = $this->kunci($pesanan);
            $this->siapkan($locked);

            $midtransOrderId = (string) ($transaction->order_id ?? $locked->order_id);

            $ada = $midtransOrderId === '' ? null : PembayaranPesanan::query()->where('midtrans_order_id', $midtransOrderId)->first();

            if ($ada !== null) {
                if ((int) $ada->pesan_program_id !== (int) $locked->getKey()) {
                    throw new PembayaranDitolak('Transaksi Midtrans ini sudah tercatat pada pesanan lain.', 'pesanan');
                }

                // Pulihkan status bila sebelumnya terhenti di tengah (seharusnya tidak terjadi dalam satu transaksi).
                $this->terapkanHitungUlang($locked);
                $this->salin($locked, $pesanan);

                return $ada;
            }

            $nominal = $this->resolver->rupiah($locked->harga);
            $dibayarAt = $this->waktuMidtrans($transaction);
            $jenis = $locked->status === MidtransPaymentService::STATUS_PROCESS_DP
                ? PembayaranPesanan::JENIS_DP
                : PembayaranPesanan::JENIS_PENUH;

            if ($nominal <= 0) {
                $this->tandaiLunasTanpaNominal($locked, $jenis, $dibayarAt);
                $this->salin($locked, $pesanan);

                return null;
            }

            $statusSebelumnya = $locked->status;

            $pembayaran = $this->simpanBaris($locked, [
                'jenis' => $jenis,
                'nominal' => $nominal,
                'admin_fee' => $this->resolver->rupiah($locked->admin_fee),
                'sumber' => PembayaranPesanan::SUMBER_MIDTRANS,
                'metode' => $this->metodeMidtrans($transaction),
                'midtrans_order_id' => $midtransOrderId !== '' ? $midtransOrderId : null,
                'dibayar_at' => $dibayarAt,
                'dicatat_oleh' => null,
            ] + $this->kolomTransaksiMidtrans($transaction));

            $this->terapkanHitungUlang($locked);

            AuditLog::record(
                self::EVENT_DICATAT,
                $pembayaran,
                $this->rincianLog($locked, $pembayaran) + ['status_sebelumnya' => $statusSebelumnya],
            );

            // Outbox integrasi FMS: satu INSERT dalam transaksi yang sama dengan baris buku ini (hanya cabang baris BARU;
            // cabang idempoten di atas tidak sampai sini). Hook ini tidak pernah menahan atau menggagalkan pencatatan
            // uang (kegagalannya ditelan dan dipulihkan fms:cocokkan-outbox), dan TIDAK ada HTTP/email di jalur webhook.
            // Fitur mati secara bawaan: tanpa FMS_ENABLED dan go-live, baris berikut kembali seketika tanpa query.
            FmsOutboxService::catatAman($locked, $pembayaran, $transaction);

            $this->salin($locked, $pesanan);

            return $pembayaran;
        });
    }

    /**
     * Apakah uang transaksi Midtrans ini sudah punya tempat di buku pembayaran pesanan? Dipakai MidtransPaymentService
     * saat settlement datang untuk pesanan yang SUDAH lunas, untuk membedakan pengulangan biasa (webhook ganda, halaman
     * sukses dibuka lagi: aman diabaikan) dari uang yang belum pernah dibukukan (pesanan sudah dilunasi admin secara
     * manual, lalu peserta ternyata membayar lewat Midtrans juga).
     *
     * Dianggap sudah dibukukan bila: tidak ada nominal yang bisa dibukukan (harga pesanan 0, atau gross_amount 0); pesanan
     * lama yang belum di-backfill (belum ada buku sama sekali); ada baris dengan midtrans_order_id transaksi ini (berlaku
     * maupun void); atau pesanan sudah punya baris sumber midtrans/migrasi (baris migrasi mewakili pembayaran lama, yang
     * dulu bisa lewat Midtrans maupun diubah admin dan tidak bisa dibedakan lagi, jadi tidak dituduh).
     *
     * Patokan "tidak ada nominal" adalah HARGA pesanan, bukan hanya gross_amount: pesanan harga 0 yang lunas karena biaya
     * layanan saja (kasus lama yang sah) punya gross_amount > 0 tetapi memang tidak pernah punya baris Midtrans
     * (catatDariMidtrans mengembalikan null), jadi ketiadaan barisnya bukan tanda uang yang belum dibukukan.
     */
    public function midtransSudahDibukukan(PesanProgram $pesanan, object $transaction): bool
    {
        if ($this->resolver->rupiah($transaction->gross_amount ?? 0) <= 0
            || $this->resolver->rupiah($pesanan->harga) <= 0
            || $pesanan->total_tagihan === null) {
            return true;
        }

        $midtransOrderId = (string) ($transaction->order_id ?? $pesanan->order_id);

        if ($midtransOrderId !== '' && PembayaranPesanan::query()->where('midtrans_order_id', $midtransOrderId)->exists()) {
            return true;
        }

        return PembayaranPesanan::query()
            ->where('pesan_program_id', $pesanan->getKey())
            ->whereIn('sumber', [PembayaranPesanan::SUMBER_MIDTRANS, PembayaranPesanan::SUMBER_MIGRASI])
            ->exists();
    }

    /**
     * Uang Midtrans (settlement) yang TIDAK dibukukan otomatis harus terlihat oleh admin, bukan hilang diam-diam: peringatan
     * di log aplikasi dan satu catatan di Log Aktivitas (pembayaran_midtrans_perlu_ditinjau, dengan sebabnya). Tidak ada
     * baris pembayaran dibuat dan status pesanan tidak diubah; admin memutuskan (mis. mengembalikan uang lewat dashboard
     * Midtrans, atau mencatat refund). Catatan log dibatasi satu per pesanan per sebab per 24 jam karena webhook dan
     * halaman sukses mengulang pemanggilan yang sama.
     *
     * @param  string  $sebab  salah satu konstanta SEBAB_*
     */
    public function laporkanMidtransPerluDitinjau(PesanProgram $pesanan, object $transaction, string $sebab): void
    {
        $rincian = [
            'pesan_program_id' => $pesanan->getKey(),
            'order_id' => $pesanan->order_id,
            'sebab' => $sebab,
            'status_pesanan' => $pesanan->status,
            'gross_amount' => $this->resolver->rupiah($transaction->gross_amount ?? 0),
            'metode_midtrans' => $this->metodeMidtrans($transaction),
            'total_tagihan' => $pesanan->total_tagihan === null ? null : (int) $pesanan->total_tagihan,
            'total_dibayar' => (int) $pesanan->total_dibayar,
        ];

        Log::warning('Midtrans: uang masuk tidak bisa dibukukan otomatis, perlu ditinjau admin', $rincian);

        $sudahDilaporkan = Activity::query()
            ->where('event', self::EVENT_MIDTRANS_PERLU_DITINJAU)
            ->where('subject_type', $pesanan->getMorphClass())
            ->where('subject_id', $pesanan->getKey())
            ->where('properties->sebab', $sebab)
            ->where('created_at', '>', now()->subDay())
            ->exists();

        if (! $sudahDilaporkan) {
            AuditLog::record(self::EVENT_MIDTRANS_PERLU_DITINJAU, $pesanan, $rincian);
        }
    }

    // ------------------------------------------------------------------
    // Pembatalan, koreksi, dan aksi super-admin
    // ------------------------------------------------------------------

    /**
     * Void satu pembayaran (baris tetap ada): hanya super-admin, alasan wajib. Total dibayar dan status diturunkan lagi.
     * Void yang membuat total dibayar negatif (mis. membatalkan pembayaran yang sudah di-refund) ditolak.
     *
     * @throws PembayaranDitolak
     */
    public function batalkan(PembayaranPesanan $pembayaran, string $alasan, User $superAdmin): PembayaranPesanan
    {
        $this->wajibSuperAdmin($superAdmin, 'Pembatalan pembayaran');
        $alasan = $this->alasanWajib($alasan, 'Alasan pembatalan');

        return $this->transaksi(function () use ($pembayaran, $alasan, $superAdmin) {
            [$locked, $baris] = $this->kunciPembayaran($pembayaran);
            $this->siapkan($locked);

            if ($baris->isVoid()) {
                throw PembayaranDitolak::aturanJenis('Pembayaran ini sudah dibatalkan sebelumnya.', 'pembayaran');
            }

            $tanpaBaris = $this->tolakBilaTotalNegatif(
                $locked,
                $baris,
                'Pembatalan ini membuat total dibayar menjadi negatif. Batalkan refund terkait terlebih dahulu.',
            );

            if ($tanpaBaris->totalDibayar > (int) $locked->total_tagihan) {
                throw PembayaranDitolak::aturanJenis('Pembatalan ini membuat total dibayar melebihi total tagihan.', 'pembayaran');
            }

            $statusSebelumnya = $locked->status;

            $baris->forceFill([
                'dibatalkan_at' => now(),
                'dibatalkan_oleh' => $superAdmin->getKey(),
                'alasan_batal' => $alasan,
                // Baris yang sudah gugur tidak punya nominal/tanggal yang perlu dipastikan lagi (koreksi dan konfirmasi
                // menolak baris void), jadi flagnya ikut dikosongkan. Tanpa ini, flag menempel selamanya pada baris
                // yang tidak lagi bisa dibereskan lewat halaman rekonsiliasi dan menyesatkan hitungan di basis data.
                'perlu_rekonsiliasi' => false,
            ])->save();

            $this->terapkanHitungUlang($locked);

            AuditLog::record(
                self::EVENT_DIBATALKAN,
                $baris,
                $this->rincianLog($locked, $baris) + ['status_sebelumnya' => $statusSebelumnya, 'alasan' => $alasan],
                'admin',
                $superAdmin,
            );

            $pembayaran->setRawAttributes($baris->getAttributes(), true);

            return $pembayaran;
        });
    }

    /**
     * "Bukan pelunasan (harga program naik)": koreksi untuk baris pelunasan hasil backfill yang sebenarnya tidak pernah ada.
     *
     * Aturan backfill (TagihanResolver) menganggap pesanan paid_full yang harganya di bawah harga program saat ini sebagai
     * "dulu DP lalu diubah Full", lalu membuat baris pelunasan fiktif sebesar selisihnya. Itu keliru bila yang terjadi
     * adalah HARGA PROGRAM NAIK sesudah pesanan lunas: omzet historis bertambah palsu, dan satu-satunya jalan keluar yang
     * ada (void lalu "Anggap lunas") merusak data lain (discount_amount palsu, lunas_at hari ini, status sempat paid_dp).
     *
     * Efek (satu transaksi, satu kali tulis pada pesanan, hanya super-admin, alasan wajib):
     *  - baris pelunasan di-void (baris tetap ada) dan flag perlu_rekonsiliasinya dikosongkan;
     *  - total_tagihan turun menjadi uang masuk yang berlaku (pembayaran bukan refund, tanpa baris ini). Dibuat bruto,
     *    bukan total_dibayar: refund yang sudah dicatat tidak boleh menghilang diam-diam menjadi "diskon", jadi tetap
     *    tampil sebagai sisa seperti refund pada pesanan lunas lainnya;
     *  - discount_amount TIDAK disentuh (kenaikan harga bukan potongan harga);
     *  - status diturunkan sekali dari angka akhir (paid_full tetap paid_full), tidak pernah singgah di paid_dp;
     *  - paid_at tidak ditulis ulang (jejak "mulai bayar" lama tetap, termasuk yang kosong); lunas_at = tanggal bayar
     *    pembayaran yang tersisa;
     *  - bila yang tersisa hanya satu baris berjenis DP, jenisnya menjadi pembayaran penuh: uang itu memang pelunasan
     *    tagihan sebenarnya, dan jenis awal dipakai jenisAwal() bila pembayarannya kelak gugur;
     *  - omzet kembali ke nilai sebelum backfill (satu baris pada tanggal bayar lama) dan cache dashboard dilupakan.
     *
     * Ditolak (seperti batalkan()) bila refund yang sudah dicatat lebih besar daripada uang masuk yang tersisa, karena
     * buku akan negatif: refund terkait harus dibatalkan lebih dulu.
     *
     * @throws PembayaranDitolak
     */
    public function bukanPelunasan(PembayaranPesanan $pelunasan, string $alasan, User $superAdmin): PembayaranPesanan
    {
        $this->wajibSuperAdmin($superAdmin, 'Aksi "Bukan pelunasan"');
        $alasan = $this->alasanWajib($alasan, 'Alasan');

        return $this->transaksi(function () use ($pelunasan, $alasan, $superAdmin) {
            [$locked, $baris] = $this->kunciPembayaran($pelunasan);
            $this->siapkan($locked);

            if ($baris->isVoid()) {
                throw PembayaranDitolak::aturanJenis('Pembayaran ini sudah dibatalkan sebelumnya.', 'pembayaran');
            }

            if (! $baris->perlu_rekonsiliasi) {
                throw PembayaranDitolak::aturanJenis('Pembayaran ini tidak sedang menunggu rekonsiliasi.', 'pembayaran');
            }

            if ($baris->sumber !== PembayaranPesanan::SUMBER_MIGRASI) {
                throw PembayaranDitolak::aturanJenis('Aksi ini hanya untuk pembayaran hasil migrasi data lama (backfill).', 'pembayaran');
            }

            if ($baris->jenis !== PembayaranPesanan::JENIS_PELUNASAN) {
                throw PembayaranDitolak::aturanJenis('Aksi ini hanya untuk baris pelunasan hasil backfill. Baris ini berjenis '.$baris->labelJenis().'.', 'pembayaran');
            }

            // Sama dengan batalkan(): baris ini ikut gugur, jadi buku tanpa baris ini tidak boleh jatuh di bawah nol. Tanpa
            // pengaman ini refund yang lebih besar dari sisa uang membuat total_dibayar (dijepit 0) berbeda dari jumlah
            // baris yang berlaku, dan omzet kas bulan refund memuat angka negatif.
            // Pesan khusus aksi ini: yang diklik super-admin adalah "Bukan pelunasan", bukan "Batalkan", jadi kata
            // "pembatalan" membingungkan dan pesan lama tidak menyebut apa yang harus dilakukan.
            $this->tolakBilaTotalNegatif(
                $locked,
                $baris,
                'Pelunasan ini belum bisa dibuang karena refund yang sudah tercatat melebihi uang yang akan tersisa, '
                .'sehingga total dibayar menjadi negatif. Periksa dulu baris refund dan pembayaran yang dibatalkan (void) '
                .'di halaman pesanan, batalkan refund yang keliru, lalu ulangi aksi ini.',
            );

            // Uang masuk lain yang masih berlaku (bukan refund). Dengan ini tagihan baru ditentukan; tanpa pembayaran lain
            // tidak ada yang bisa dijadikan tagihan, dan void biasa (Batalkan pembayaran) adalah jalan yang benar.
            $sisaBaris = PembayaranPesanan::query()
                ->where('pesan_program_id', $locked->getKey())
                ->berlaku()
                ->where('id', '!=', $baris->getKey())
                ->where('jenis', '!=', PembayaranPesanan::JENIS_REFUND)
                ->orderBy('dibayar_at')
                ->orderBy('id')
                ->get();
            $uangMasuk = (int) $sisaBaris->sum('nominal');
            $tagihanLama = (int) $locked->total_tagihan;

            if ($uangMasuk <= 0) {
                throw PembayaranDitolak::aturanJenis('Tidak ada pembayaran lain yang berlaku pada pesanan ini, jadi tagihannya tidak bisa diturunkan. Gunakan Batalkan pembayaran biasa.', 'pembayaran');
            }

            if ($uangMasuk >= $tagihanLama) {
                throw PembayaranDitolak::aturanJenis('Pembayaran lain sudah memenuhi tagihan pesanan ini, jadi baris ini bukan penyebab selisih. Gunakan Batalkan pembayaran biasa.', 'pembayaran');
            }

            $statusSebelumnya = $locked->status;
            $jenisTersisaSebelumnya = $sisaBaris->count() === 1 ? $sisaBaris->first()->jenis : null;

            $baris->forceFill([
                'dibatalkan_at' => now(),
                'dibatalkan_oleh' => $superAdmin->getKey(),
                'alasan_batal' => 'Bukan pelunasan (harga program naik): '.$alasan,
                'perlu_rekonsiliasi' => false,
            ])->save();

            if ($jenisTersisaSebelumnya === PembayaranPesanan::JENIS_DP) {
                $sisaBaris->first()->forceFill(['jenis' => PembayaranPesanan::JENIS_PENUH])->save();
            }

            // total_tagihan diisi SEBELUM hitung ulang supaya status diturunkan sekali dari angka akhir (tidak singgah di paid_dp)
            $locked->forceFill(['total_tagihan' => $uangMasuk]);
            $this->terapkanHitungUlang($locked, jagaPaidAt: true);

            AuditLog::record(self::EVENT_BUKAN_PELUNASAN, $baris, [
                'pesan_program_id' => $locked->getKey(),
                'order_id' => $locked->order_id,
                'pembayaran_id' => $baris->getKey(),
                'alasan' => $alasan,
                'nominal_dibatalkan' => (int) $baris->nominal,
                'dibayar_at_dibatalkan' => $baris->dibayar_at?->toIso8601String(),
                'jenis_baris_tersisa_sebelumnya' => $jenisTersisaSebelumnya,
                'jenis_baris_tersisa_sesudahnya' => $jenisTersisaSebelumnya === PembayaranPesanan::JENIS_DP ? PembayaranPesanan::JENIS_PENUH : $jenisTersisaSebelumnya,
                'total_tagihan_sebelumnya' => $tagihanLama,
                'total_tagihan_sesudahnya' => (int) $locked->total_tagihan,
                'total_dibayar' => (int) $locked->total_dibayar,
                'discount_amount' => (float) $locked->discount_amount,
                'status_sebelumnya' => $statusSebelumnya,
                'status_sesudahnya' => $locked->status,
                'lunas_at' => $locked->lunas_at ? Carbon::parse($locked->lunas_at)->toIso8601String() : null,
            ], 'admin', $superAdmin);

            $pelunasan->setRawAttributes($baris->getAttributes(), true);

            return $pelunasan;
        });
    }

    /**
     * "Anggap lunas": sisa tagihan ditutup sebagai potongan harga (hanya super-admin, alasan wajib). total_tagihan turun
     * sebesar sisa, discount_amount bertambah sebesar itu, status menjadi paid_full, lunas_at = sekarang. Hanya untuk
     * pesanan yang sudah menerima pembayaran dan masih punya sisa.
     *
     * @throws PembayaranDitolak
     */
    public function anggapLunas(PesanProgram $pesanan, string $alasan, User $superAdmin): PesanProgram
    {
        $this->wajibSuperAdmin($superAdmin, 'Menganggap pesanan lunas');
        $alasan = $this->alasanWajib($alasan, 'Alasan');

        return $this->transaksi(function () use ($pesanan, $alasan, $superAdmin) {
            $locked = $this->kunci($pesanan);
            $this->siapkan($locked);
            $this->tolakBilaGratisAtauBatal($locked, 'Pesanan yang sudah dibatalkan tidak bisa dianggap lunas.');

            $tagihan = (int) $locked->total_tagihan;
            $ringkas = $this->ringkasan($locked);
            $sisa = max(0, $tagihan - $ringkas->totalDibayar);

            if ($ringkas->totalDibayar <= 0) {
                throw PembayaranDitolak::aturanJenis('Belum ada pembayaran yang diterima. Catat pembayaran terlebih dahulu sebelum menutup sisa sebagai potongan.', 'pesanan');
            }

            if ($sisa <= 0) {
                throw PembayaranDitolak::aturanJenis('Pesanan ini tidak punya sisa tagihan.', 'pesanan');
            }

            $diskonSebelumnya = (float) $locked->discount_amount;
            $statusSebelumnya = $locked->status;

            $locked->forceFill([
                'total_tagihan' => $tagihan - $sisa,
                'discount_amount' => round($diskonSebelumnya + $sisa, 2),
            ]);

            $this->terapkanHitungUlang($locked, lunasAtPaksa: now());

            AuditLog::record(self::EVENT_ANGGAP_LUNAS, $locked, [
                'pesan_program_id' => $locked->getKey(),
                'order_id' => $locked->order_id,
                'alasan' => $alasan,
                'sisa_dijadikan_potongan' => $sisa,
                'total_tagihan_sebelumnya' => $tagihan,
                'total_tagihan_sesudahnya' => (int) $locked->total_tagihan,
                'discount_amount_sebelumnya' => $diskonSebelumnya,
                'discount_amount_sesudahnya' => (float) $locked->discount_amount,
                'total_dibayar' => (int) $locked->total_dibayar,
                'status_sebelumnya' => $statusSebelumnya,
                'status_sesudahnya' => $locked->status,
            ], 'admin', $superAdmin);

            $this->salin($locked, $pesanan);

            return $pesanan;
        });
    }

    /**
     * Koreksi nominal dan/atau tanggal bayar satu pembayaran (halaman rekonsiliasi; hanya super-admin, alasan wajib).
     * Invarian tetap dijaga: nominal > 0, total dibayar tidak melebihi tagihan dan tidak negatif, tanggal tidak di masa
     * depan. Pembayaran Midtrans tidak bisa dikoreksi (uangnya sudah diverifikasi Midtrans). Koreksi sekaligus
     * menyelesaikan rekonsiliasi baris itu.
     *
     * @throws PembayaranDitolak
     */
    public function koreksi(PembayaranPesanan $pembayaran, int $nominal, DateTimeInterface|string $dibayarAt, string $alasan, User $superAdmin): PembayaranPesanan
    {
        $this->wajibSuperAdmin($superAdmin, 'Koreksi pembayaran');
        $alasan = $this->alasanWajib($alasan, 'Alasan koreksi');

        if ($nominal <= 0) {
            throw PembayaranDitolak::nominalTidakValid();
        }

        $tanggal = $this->waktuBayar($dibayarAt);

        return $this->transaksi(function () use ($pembayaran, $nominal, $tanggal, $alasan, $superAdmin) {
            [$locked, $baris] = $this->kunciPembayaran($pembayaran);
            $this->siapkan($locked);

            if ($baris->isVoid()) {
                throw PembayaranDitolak::aturanJenis('Pembayaran yang sudah dibatalkan tidak bisa dikoreksi.', 'pembayaran');
            }

            if ($baris->sumber === PembayaranPesanan::SUMBER_MIDTRANS) {
                throw PembayaranDitolak::aturanJenis('Pembayaran Midtrans tidak bisa dikoreksi karena uangnya sudah diverifikasi Midtrans.', 'pembayaran');
            }

            $tagihan = (int) $locked->total_tagihan;
            $tanpaBaris = $this->ringkasan($locked, $baris->getKey())->totalDibayar;
            $nilaiBaru = $baris->isRefund() ? -$nominal : $nominal;
            $totalBaru = $tanpaBaris + $nilaiBaru;

            if ($totalBaru < 0) {
                throw $baris->isRefund()
                    ? PembayaranDitolak::refundMelebihiDibayar($tanpaBaris)
                    : PembayaranDitolak::aturanJenis('Koreksi ini membuat total dibayar menjadi negatif.', 'nominal');
            }

            if ($totalBaru > $tagihan) {
                throw PembayaranDitolak::melebihiSisa(max(0, $tagihan - $tanpaBaris));
            }

            $lama = [
                'nominal' => (int) $baris->nominal,
                'dibayar_at' => $baris->dibayar_at?->toIso8601String(),
                'perlu_rekonsiliasi' => (bool) $baris->perlu_rekonsiliasi,
            ];
            $statusSebelumnya = $locked->status;

            $baris->forceFill([
                'nominal' => $nominal,
                'dibayar_at' => $tanggal,
                'perlu_rekonsiliasi' => false,
            ])->save();

            $this->terapkanHitungUlang($locked);

            AuditLog::record(self::EVENT_DIKOREKSI, $baris, $this->rincianLog($locked, $baris) + [
                'alasan' => $alasan,
                'sebelumnya' => $lama,
                'sesudahnya' => ['nominal' => $nominal, 'dibayar_at' => $tanggal->toIso8601String()],
                'status_sebelumnya' => $statusSebelumnya,
            ], 'admin', $superAdmin);

            $pembayaran->setRawAttributes($baris->getAttributes(), true);

            return $pembayaran;
        });
    }

    /**
     * Konfirmasi rekonsiliasi: nominal dan tanggal baris sudah benar, tandai selesai (hanya super-admin).
     *
     * @throws PembayaranDitolak
     */
    public function konfirmasiRekonsiliasi(PembayaranPesanan $pembayaran, User $superAdmin): PembayaranPesanan
    {
        $this->wajibSuperAdmin($superAdmin, 'Konfirmasi rekonsiliasi');

        return $this->transaksi(function () use ($pembayaran, $superAdmin) {
            [$locked, $baris] = $this->kunciPembayaran($pembayaran);

            if (! $baris->perlu_rekonsiliasi) {
                throw PembayaranDitolak::aturanJenis('Pembayaran ini tidak sedang menunggu rekonsiliasi.', 'pembayaran');
            }

            $baris->forceFill(['perlu_rekonsiliasi' => false])->save();

            AuditLog::record(self::EVENT_DIKONFIRMASI, $baris, [
                'pesan_program_id' => $locked->getKey(),
                'order_id' => $locked->order_id,
                'jenis' => $baris->jenis,
                'nominal' => (int) $baris->nominal,
                'dibayar_at' => $baris->dibayar_at?->toIso8601String(),
            ], 'admin', $superAdmin);

            $pembayaran->setRawAttributes($baris->getAttributes(), true);

            return $pembayaran;
        });
    }

    /**
     * Tombol Canceled: status menjadi canceled DAN pembayaran yang sudah masuk TIDAK dihapus (uang dikembalikan lewat
     * refund oleh super-admin). Idempoten. Hanya mengubah status; total_dibayar tetap menggambarkan uang yang diterima.
     */
    public function tandaiBatal(PesanProgram $pesanan, ?User $oleh = null): PesanProgram
    {
        return $this->transaksi(function () use ($pesanan, $oleh) {
            $locked = $this->kunci($pesanan);
            $this->siapkan($locked);

            if ($locked->status !== MidtransPaymentService::STATUS_CANCELED) {
                $statusSebelumnya = $locked->status;

                $locked->forceFill(['status' => MidtransPaymentService::STATUS_CANCELED])->save();

                AuditLog::record(self::EVENT_PESANAN_DIBATALKAN, $locked, [
                    'pesan_program_id' => $locked->getKey(),
                    'order_id' => $locked->order_id,
                    'status_sebelumnya' => $statusSebelumnya,
                    'total_dibayar' => (int) $locked->total_dibayar,
                    'ada_pembayaran' => (int) $locked->total_dibayar > 0,
                ], 'admin', $oleh);
            }

            $this->salin($locked, $pesanan);

            return $pesanan;
        });
    }

    /**
     * Hitung ulang total_dibayar, status, paid_at, dan lunas_at dari baris pembayaran yang berlaku. SATU-SATUNYA tempat
     * (bersama jalur internal service ini) yang menulis keempatnya. Pesanan canceled tidak ditimpa statusnya; pesanan
     * gratis dan total_tagihan 0 dilewati.
     *
     * Ini sentuhan TANPA uang baru, jadi pesanan lama yang barisnya hanya hasil migrasi diperlakukan seperti backfill:
     * hanya total_dibayar dan lunas_at yang dihitung, status dan paid_at dibiarkan. Tanpa itu, kategori "Status tidak
     * cocok" di laporan backfill (mis. paid_dp yang tagihannya sama dengan DP) diam-diam naik menjadi paid_full, dan
     * paid_at yang kosong terisi, hanya karena pesanannya tersentuh. Status baru mengikuti uang begitu ada pembayaran
     * nyata (catat, koreksi, refund, void, Midtrans), yang memakai jalur penuh.
     */
    public function hitungUlang(PesanProgram $pesanan): PesanProgram
    {
        return $this->transaksi(function () use ($pesanan) {
            $locked = $this->kunci($pesanan);
            $this->siapkan($locked);
            $this->terapkanHitungUlang($locked, jagaStatusMigrasi: true);
            $this->salin($locked, $pesanan);

            return $pesanan;
        });
    }

    // ------------------------------------------------------------------
    // Pesanan lama (backfill dan sentuhan pertama)
    // ------------------------------------------------------------------

    /**
     * Rencana backfill satu pesanan TANPA menulis apa pun (dry-run).
     *
     * @param  array<int|string, mixed>|null  $petaHargaProgram  id_program => programs.harga (untuk satu potongan pesanan);
     *                                                           null = cari sendiri
     */
    public function rencanaMigrasi(PesanProgram $pesanan, ?array $petaHargaProgram = null): RencanaTagihan
    {
        $harga = $petaHargaProgram !== null
            ? ($petaHargaProgram[$pesanan->id_program] ?? null)
            : $this->resolver->hargaProgram($pesanan->id_program);

        return $this->resolver->rencana($pesanan, $harga === null ? null : $this->resolver->rupiah($harga));
    }

    /**
     * Terapkan backfill ke SATU pesanan lama (dipakai command pembayaran:backfill, satu transaksi per pesanan):
     * isi total_tagihan, buat baris pembayaran awal (sumber migrasi), dan hitung total_dibayar serta lunas_at.
     * Status dan paid_at TIDAK diubah. Tidak melakukan apa pun (null) bila total_tagihan sudah terisi.
     *
     * @param  array<int|string, mixed>|null  $petaHargaProgram  lihat rencanaMigrasi()
     */
    public function migrasikanPesananLama(PesanProgram $pesanan, ?array $petaHargaProgram = null): ?RencanaTagihan
    {
        return $this->transaksi(function () use ($pesanan, $petaHargaProgram) {
            $locked = $this->kunci($pesanan);

            if ($locked->total_tagihan !== null) {
                return null;
            }

            $rencana = $this->rencanaMigrasi($locked, $petaHargaProgram);
            $this->terapkanRencana($locked, $rencana);

            return $rencana;
        });
    }

    /**
     * Pesanan lama yang belum di-backfill tidak punya total_tagihan, padahal webhook, sinkron, atau tombol admin bisa
     * menyentuhnya di antara migrate dan backfill. Pada sentuhan pertama, pesanan itu dimigrasikan DULU dengan resolver
     * yang sama persis dengan backfill (hasilnya identik), baru aksi yang diminta dijalankan di atasnya. Tanpa ini,
     * pesanan lunas lama yang disentuh akan terlihat "tanpa pembayaran" dan statusnya turun salah.
     */
    private function siapkan(PesanProgram $locked): void
    {
        if ($locked->total_tagihan !== null) {
            return;
        }

        $rencana = $this->rencanaMigrasi($locked);
        $barisDibuat = $this->terapkanRencana($locked, $rencana);

        if ($barisDibuat > 0) {
            AuditLog::record(self::EVENT_BACKFILL, $locked, [
                'pesan_program_id' => $locked->getKey(),
                'pemicu' => 'sentuhan_pertama',
                'kategori' => $rencana->kategori,
                'total_tagihan' => $rencana->totalTagihan,
                'jumlah_baris' => $barisDibuat,
            ]);
        }
    }

    /**
     * Tulis rencana: baris awal (hanya bila pesanan belum punya baris), lalu total_tagihan, total_dibayar, lunas_at lewat
     * update langsung (tanpa event model, tanpa updated_at, tanpa PesanProgramObserver: backfill tidak boleh mengubah
     * jejak waktu pesanan maupun memicu hitung kuota kode). Mengembalikan jumlah baris yang dibuat.
     */
    private function terapkanRencana(PesanProgram $locked, RencanaTagihan $rencana): int
    {
        $dibuat = 0;
        $sudahAdaBaris = PembayaranPesanan::query()->where('pesan_program_id', $locked->getKey())->exists();

        if (! $sudahAdaBaris) {
            foreach ($rencana->baris as $b) {
                $baris = new PembayaranPesanan;
                $baris->forceFill([
                    'pesan_program_id' => $locked->getKey(),
                    'jenis' => $b['jenis'],
                    'nominal' => $b['nominal'],
                    'admin_fee' => 0,
                    'sumber' => PembayaranPesanan::SUMBER_MIGRASI,
                    'metode' => null,
                    'dibayar_at' => $b['dibayar_at'],
                    'catatan' => $b['catatan'],
                    'perlu_rekonsiliasi' => $b['perlu_rekonsiliasi'],
                    'dicatat_oleh' => null,
                ]);
                // Satu ringkasan backfill menggantikan ribuan log per-baris
                $baris->saveQuietly();
                $dibuat++;
            }
        }

        $ringkas = RingkasanPembayaran::hitung(
            PembayaranPesanan::query()->where('pesan_program_id', $locked->getKey())->berlaku()->get(['id', 'jenis', 'nominal', 'dibayar_at']),
            $rencana->totalTagihan,
        );

        $perubahan = [
            'total_tagihan' => $rencana->totalTagihan,
            'total_dibayar' => max(0, $ringkas->totalDibayar),
            'lunas_at' => $ringkas->lunas() ? $ringkas->lunasAt?->format('Y-m-d H:i:s') : null,
        ];

        PesanProgram::withTrashed()->whereKey($locked->getKey())->toBase()->update($perubahan);
        $locked->setRawAttributes(array_merge($locked->getAttributes(), $perubahan), true);

        return $dibuat;
    }

    // ------------------------------------------------------------------
    // Hitung ulang (inti)
    // ------------------------------------------------------------------

    /**
     * @param  Carbon|null  $lunasAtPaksa  hanya untuk "anggap lunas": tidak ada pembayaran yang membuat lunas, jadi
     *                                     saat lunas = saat sisa dijadikan potongan
     * @param  bool  $jagaPaidAt  koreksi data lama ("bukan pelunasan"): paid_at (arti lama "mulai bayar") tidak ditulis ulang
     */
    private function terapkanHitungUlang(PesanProgram $locked, ?Carbon $lunasAtPaksa = null, bool $jagaStatusMigrasi = false, bool $jagaPaidAt = false): void
    {
        $tagihan = (int) $locked->total_tagihan;
        $ringkas = $this->ringkasan($locked);

        if ($jagaStatusMigrasi && $this->hanyaBarisMigrasi($locked)) {
            // Sama persis dengan yang ditulis terapkanRencana: status dan paid_at pesanan lama bukan urusan hitung ulang.
            $locked->forceFill([
                'total_dibayar' => max(0, $ringkas->totalDibayar),
                'lunas_at' => $ringkas->lunas() ? $ringkas->lunasAt : null,
            ])->save();

            return;
        }

        if ($ringkas->totalDibayar < 0) {
            Log::warning('Total dibayar negatif setelah hitung ulang; dipakai 0', [
                'pesan_program_id' => $locked->getKey(),
                'total' => $ringkas->totalDibayar,
            ]);
        }

        $perubahan = ['total_dibayar' => max(0, $ringkas->totalDibayar)];

        // Pesanan gratis (total_tagihan 0): tidak ada yang diturunkan, status dan tanggalnya milik jalur gratis.
        if ($locked->payment_type !== MidtransPaymentService::PAYMENT_TYPE_FREE && $tagihan > 0) {
            $statusLama = (string) $locked->status;
            $statusBaru = $statusLama;

            if ($statusLama !== MidtransPaymentService::STATUS_CANCELED) {
                $turunan = $ringkas->statusTurunan();

                if ($turunan !== null) {
                    $statusBaru = $turunan;
                } elseif (in_array($statusLama, MidtransPaymentService::PAID_STATUSES, true)) {
                    // Seluruh pembayaran gugur (void/refund): kembali menunggu bayar sesuai jenis awal, bukan tetap lunas.
                    $statusBaru = $this->jenisAwal($locked, $tagihan) === PembayaranPesanan::JENIS_DP
                        ? MidtransPaymentService::STATUS_PROCESS_DP
                        : MidtransPaymentService::STATUS_PROCESS_FULL;
                }
            }

            $perubahan['status'] = $statusBaru;
            // String 'Y-m-d H:i:s' (bukan Carbon): kolom paid_at tidak di-cast, dan membandingkan Carbon dengan string
            // asli membuat atribut selalu terbaca berubah sehingga tiap hitung ulang menulis log perubahan palsu.
            if (! $jagaPaidAt) {
                $perubahan['paid_at'] = $ringkas->paidAt?->format('Y-m-d H:i:s');
            }
            $perubahan['lunas_at'] = $ringkas->lunas() ? ($lunasAtPaksa ?? $ringkas->lunasAt) : null;

            $locked->forceFill($perubahan)->save();

            if ($statusBaru !== $statusLama && in_array($statusLama, MidtransPaymentService::PAID_STATUSES, true)
                && in_array($statusBaru, MidtransPaymentService::PENDING_STATUSES, true)) {
                AuditLog::record(self::EVENT_STATUS_DITURUNKAN, $locked, [
                    'pesan_program_id' => $locked->getKey(),
                    'order_id' => $locked->order_id,
                    'status_sebelumnya' => $statusLama,
                    'status_sesudahnya' => $statusBaru,
                    'alasan' => 'Seluruh pembayaran yang berlaku gugur (void atau refund); pesanan kembali menunggu pembayaran.',
                ]);
            }

            return;
        }

        $locked->forceFill($perubahan)->save();
    }

    /** Pesanan punya baris yang berlaku, dan seluruhnya hasil migrasi (belum ada uang nyata yang dicatat di atasnya). */
    private function hanyaBarisMigrasi(PesanProgram $locked): bool
    {
        $berlaku = PembayaranPesanan::query()->where('pesan_program_id', $locked->getKey())->berlaku();

        return (clone $berlaku)->exists()
            && ! (clone $berlaku)->where('sumber', '!=', PembayaranPesanan::SUMBER_MIGRASI)->exists();
    }

    /**
     * Ringkasan pesanan TANPA baris yang akan digugurkan; ditolak bila total dibayarnya negatif (refund yang sudah
     * dicatat lebih besar daripada uang masuk yang tersisa). Dipakai bersama oleh setiap aksi yang membuat satu baris
     * pembayaran gugur supaya invarian total_dibayar == jumlah bersih baris yang berlaku tidak putus. Pesan penolakan
     * ditulis oleh pemanggil karena tiap aksi punya istilah dan langkah lanjutan yang berbeda.
     *
     * @throws PembayaranDitolak
     */
    private function tolakBilaTotalNegatif(PesanProgram $locked, PembayaranPesanan $baris, string $pesanDitolak): RingkasanPembayaran
    {
        $tanpaBaris = $this->ringkasan($locked, $baris->getKey());

        if ($tanpaBaris->totalDibayar < 0) {
            throw PembayaranDitolak::aturanJenis($pesanDitolak, 'pembayaran');
        }

        return $tanpaBaris;
    }

    private function ringkasan(PesanProgram $locked, ?int $kecualiId = null): RingkasanPembayaran
    {
        $baris = PembayaranPesanan::query()
            ->where('pesan_program_id', $locked->getKey())
            ->berlaku()
            ->when($kecualiId !== null, fn ($q) => $q->where('id', '!=', $kecualiId))
            ->get(['id', 'jenis', 'nominal', 'dibayar_at']);

        return RingkasanPembayaran::hitung($baris, (int) $locked->total_tagihan);
    }

    /** DP atau pembayaran penuh semula: dari baris pembayaran paling awal (termasuk yang di-void), selain itu dari pesanan. */
    private function jenisAwal(PesanProgram $locked, int $tagihan): string
    {
        $pertama = PembayaranPesanan::query()
            ->where('pesan_program_id', $locked->getKey())
            ->orderBy('dibayar_at')
            ->orderBy('id')
            ->value('jenis');

        if (in_array($pertama, [PembayaranPesanan::JENIS_DP, PembayaranPesanan::JENIS_PENUH], true)) {
            return $pertama;
        }

        return $this->resolver->jenisAwal($locked, $tagihan);
    }

    /**
     * Kasus lama: transaksi Midtrans yang lunas padahal harga 0 (hanya biaya layanan yang dibayar), jadi tidak ada nominal
     * untuk baris pembayaran. Status tetap harus naik seperti perilaku lama; ditulis di sini supaya service ini tetap
     * satu-satunya penulis status lunas.
     */
    private function tandaiLunasTanpaNominal(PesanProgram $locked, string $jenis, Carbon $dibayarAt): void
    {
        $statusSebelumnya = $locked->status;

        $locked->forceFill([
            'status' => $jenis === PembayaranPesanan::JENIS_DP
                ? MidtransPaymentService::STATUS_PAID_DP
                : MidtransPaymentService::STATUS_PAID_FULL,
            'paid_at' => $dibayarAt->format('Y-m-d H:i:s'),
        ])->save();

        AuditLog::record(self::EVENT_DICATAT, $locked, [
            'pesan_program_id' => $locked->getKey(),
            'order_id' => $locked->order_id,
            'sumber' => PembayaranPesanan::SUMBER_MIDTRANS,
            'tanpa_nominal' => true,
            'status_sebelumnya' => $statusSebelumnya,
            'status_sesudahnya' => $locked->status,
        ]);
    }

    // ------------------------------------------------------------------
    // Pemeriksaan
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $in */
    private function periksaCatat(PesanProgram $locked, array $in): void
    {
        $jenis = $in['jenis'];
        $refund = $jenis === PembayaranPesanan::JENIS_REFUND;

        if ($refund) {
            // Refund tetap boleh pada pesanan canceled (uang dikembalikan sesudah pembatalan), tetapi tidak pada pesanan gratis
            if ($locked->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
                throw PembayaranDitolak::statusPesanan('Pesanan gratis tidak menerima pembayaran.');
            }
        } else {
            $this->tolakBilaGratisAtauBatal($locked, 'Pesanan ini sudah dibatalkan, jadi pembayaran baru tidak bisa dicatat. Hanya refund yang diperbolehkan.');
        }

        $tagihan = (int) $locked->total_tagihan;
        $baris = PembayaranPesanan::query()
            ->where('pesan_program_id', $locked->getKey())
            ->berlaku()
            ->get(['id', 'jenis', 'nominal', 'dibayar_at']);
        $ringkas = RingkasanPembayaran::hitung($baris, $tagihan);
        $adaPembayaran = $baris->contains(fn (PembayaranPesanan $b) => $b->jenis !== PembayaranPesanan::JENIS_REFUND);

        if ($refund) {
            if ($in['nominal'] > $ringkas->totalDibayar) {
                throw PembayaranDitolak::refundMelebihiDibayar(max(0, $ringkas->totalDibayar));
            }

            return;
        }

        if ($jenis === PembayaranPesanan::JENIS_DP && $adaPembayaran) {
            throw PembayaranDitolak::aturanJenis('DP hanya bisa dicatat bila belum ada pembayaran lain yang berlaku. Gunakan jenis pelunasan.');
        }

        if ($jenis === PembayaranPesanan::JENIS_PENUH && $adaPembayaran) {
            throw PembayaranDitolak::aturanJenis('Pesanan ini sudah menerima pembayaran. Catat sebagai pelunasan.');
        }

        if ($jenis === PembayaranPesanan::JENIS_PELUNASAN && ! $adaPembayaran) {
            throw PembayaranDitolak::aturanJenis('Pelunasan hanya bisa dicatat setelah ada pembayaran (DP) yang berlaku. Gunakan jenis DP atau pembayaran penuh.');
        }

        $sisa = max(0, $tagihan - $ringkas->totalDibayar);

        if ($in['nominal'] > $sisa) {
            throw PembayaranDitolak::melebihiSisa($sisa);
        }
    }

    /**
     * Tolak pembayaran manual yang kembar dengan baris yang baru dicatat (lihat JENDELA_KEMBAR_DETIK). Hanya baris yang
     * masih berlaku dihitung: pembayaran kembar yang sudah di-void boleh dicatat ulang.
     *
     * @param  array<string, mixed>  $in
     */
    private function tolakBilaKembar(PesanProgram $locked, array $in): void
    {
        $kembar = PembayaranPesanan::query()
            ->where('pesan_program_id', $locked->getKey())
            ->berlaku()
            ->where('sumber', PembayaranPesanan::SUMBER_MANUAL)
            ->where('jenis', $in['jenis'])
            ->where('nominal', $in['nominal'])
            ->when($in['metode'] === null, fn ($q) => $q->whereNull('metode'), fn ($q) => $q->where('metode', $in['metode']))
            ->whereBetween('dibayar_at', [$in['dibayar_at']->copy()->startOfDay(), $in['dibayar_at']->copy()->endOfDay()])
            ->where('created_at', '>', now()->subSeconds(self::JENDELA_KEMBAR_DETIK))
            ->exists();

        if ($kembar) {
            throw PembayaranDitolak::aturanJenis(
                'Pembayaran yang sama (jenis, nominal, tanggal, dan metode) baru saja dicatat. Muat ulang halaman untuk memeriksa riwayat; '
                .'bila memang ada pembayaran kedua dengan angka yang sama, coba lagi beberapa detik lagi.',
                'pembayaran',
            );
        }
    }

    /** Pesanan gratis, sudah dihapus (soft delete), atau sudah dibatalkan tidak menerima aksi pembayaran biasa. */
    private function tolakBilaGratisAtauBatal(PesanProgram $locked, string $pesanBatal): void
    {
        if ($locked->payment_type === MidtransPaymentService::PAYMENT_TYPE_FREE) {
            throw PembayaranDitolak::statusPesanan('Pesanan gratis tidak menerima pembayaran.');
        }

        if ($locked->trashed()) {
            throw PembayaranDitolak::statusPesanan('Pesanan ini sudah dihapus. Pulihkan pesanan terlebih dahulu.');
        }

        if ($locked->status === MidtransPaymentService::STATUS_CANCELED) {
            throw PembayaranDitolak::statusPesanan($pesanBatal);
        }
    }

    private function wajibSuperAdmin(?User $user, string $aksi): void
    {
        if ($user === null || ! $user->hasRole('super-admin')) {
            throw PembayaranDitolak::tidakBerwenang($aksi);
        }
    }

    private function alasanWajib(string $alasan, string $label): string
    {
        $alasan = trim($alasan);

        if ($alasan === '') {
            throw PembayaranDitolak::alasanWajib($label);
        }

        if (mb_strlen($alasan) > 500) {
            throw new PembayaranDitolak($label.' terlalu panjang (maksimal 500 karakter).', 'alasan');
        }

        return $alasan;
    }

    // ------------------------------------------------------------------
    // Masukan
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     * @return array{jenis: string, nominal: int, dibayar_at: Carbon, metode: ?string, no_kwitansi: ?string, catatan: ?string}
     */
    private function rapikanInput(array $data): array
    {
        $jenis = (string) ($data['jenis'] ?? '');
        if (! in_array($jenis, PembayaranPesanan::JENIS, true)) {
            throw PembayaranDitolak::aturanJenis('Jenis pembayaran tidak valid.');
        }

        $sumber = (string) ($data['sumber'] ?? PembayaranPesanan::SUMBER_MANUAL);
        if ($sumber !== PembayaranPesanan::SUMBER_MANUAL) {
            throw PembayaranDitolak::aturanJenis('Sumber pembayaran tidak valid untuk pencatatan manual.', 'sumber');
        }

        $nominal = $data['nominal'] ?? null;
        $nominal = match (true) {
            is_int($nominal) => $nominal,
            is_string($nominal) && ctype_digit($nominal) => (int) $nominal,
            is_float($nominal) && floor($nominal) === $nominal => (int) $nominal,
            default => 0,
        };
        if ($nominal <= 0) {
            throw PembayaranDitolak::nominalTidakValid();
        }

        // Metode wajib untuk uang masuk (laporan per metode). Refund boleh tanpa metode: admin sering hanya tahu alasan dan
        // jumlahnya, dan metode pengembalian tidak dipakai laporan mana pun; bila diisi tetap harus dari daftar.
        $metode = $this->teks($data['metode'] ?? null, 30);
        $refund = $jenis === PembayaranPesanan::JENIS_REFUND;
        if (($metode === null && ! $refund) || ($metode !== null && ! in_array($metode, PembayaranPesanan::METODE_MANUAL, true))) {
            throw new PembayaranDitolak('Metode pembayaran wajib dipilih (tunai, transfer langsung, EDC, atau lainnya).', 'metode');
        }

        $kwitansi = $this->teks($data['no_kwitansi'] ?? null, 100, 'Nomor kwitansi', 'no_kwitansi');
        $catatan = $this->teks($data['catatan'] ?? $data['alasan'] ?? null, 2000, 'Catatan', 'catatan');

        return [
            'jenis' => $jenis,
            'nominal' => $nominal,
            'dibayar_at' => $this->waktuBayar($data['dibayar_at'] ?? null),
            'metode' => $metode,
            'no_kwitansi' => $kwitansi,
            'catatan' => $catatan,
        ];
    }

    private function teks(mixed $nilai, int $maks, string $label = 'Isian', string $field = 'metode'): ?string
    {
        if ($nilai === null) {
            return null;
        }

        $nilai = trim((string) $nilai);

        if ($nilai === '') {
            return null;
        }

        if (mb_strlen($nilai) > $maks) {
            throw new PembayaranDitolak($label.' terlalu panjang (maksimal '.$maks.' karakter).', $field);
        }

        return $nilai;
    }

    /**
     * Tanggal bayar yang tidak boleh di masa depan maupun sebelum TANGGAL_TERAWAL. "Y-m-d" tanpa jam dibaca sebagai jam 12:00 (zona aplikasi) supaya
     * tidak bergeser hari di laporan; bila itu hari ini dan jam 12:00 belum tiba, dibatasi sampai sekarang.
     */
    private function waktuBayar(mixed $nilai): Carbon
    {
        if ($nilai === null || $nilai === '') {
            return now();
        }

        try {
            if ($nilai instanceof DateTimeInterface) {
                $waktu = Carbon::instance($nilai);
            } elseif (is_string($nilai) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($nilai), $m) === 1) {
                if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw PembayaranDitolak::tanggalTidakValid();
                }

                $waktu = Carbon::createFromFormat('Y-m-d H:i:s', trim($nilai).' 12:00:00');

                if ($waktu->isFuture() && $waktu->isToday()) {
                    $waktu = now();
                }
            } elseif (is_string($nilai)) {
                $waktu = Carbon::parse($nilai);
            } else {
                throw PembayaranDitolak::tanggalTidakValid();
            }
        } catch (PembayaranDitolak $e) {
            throw $e;
        } catch (Throwable) {
            throw PembayaranDitolak::tanggalTidakValid();
        }

        if ($waktu->isFuture()) {
            throw PembayaranDitolak::tanggalMasaDepan();
        }

        $waktu = $waktu->setTimezone(config('app.timezone'));

        // Diperiksa di sini (bukan dibiarkan sampai INSERT) supaya penolakannya berupa pesan di field, bukan error SQL.
        if ($waktu->lt(Carbon::parse(self::TANGGAL_TERAWAL, config('app.timezone')))) {
            throw PembayaranDitolak::tanggalTerlaluLama();
        }

        return $waktu;
    }

    /** Waktu settlement Midtrans (Asia/Jakarta), tidak pernah melewati sekarang (jam Midtrans bisa sedikit berbeda). */
    private function waktuMidtrans(object $transaction): Carbon
    {
        $waktu = MidtransPaymentService::parseTime($transaction->settlement_time ?? $transaction->transaction_time ?? null);

        return $waktu->isFuture() ? now() : $waktu;
    }

    private function metodeMidtrans(object $transaction): ?string
    {
        $metode = trim((string) ($transaction->payment_type ?? ''));

        return $metode === '' ? null : mb_substr($metode, 0, 30);
    }

    /**
     * Id dan status transaksi Midtrans untuk disimpan di buku, HANYA bila kolomnya sudah ada. Kode ini dapat terpasang sebelum
     * `php artisan migrate` dijalankan (jendela deploy, atau migrasi terlewat): menulis kolom yang belum ada membuat INSERT gagal
     * dan SETIAP settlement Midtrans berhenti dibukukan (webhook 500), padahal integrasi FMS bawaannya mati dan tidak boleh
     * menahan uang. Tanpa kolomnya baris tetap dicatat seperti sebelum integrasi ada; id transaksi untuk payload FMS lalu
     * datang dari objek transaksi yang dibawa hook (FmsPayloadBuilder membacanya bila buku tidak menyimpannya).
     *
     * @return array<string, ?string>
     */
    private function kolomTransaksiMidtrans(object $transaction): array
    {
        $this->kolomTransaksiAda ??= $this->kolomTransaksiTersedia();

        if (! $this->kolomTransaksiAda) {
            return [];
        }

        return [
            'midtrans_transaction_id' => $this->idTransaksiMidtrans($transaction),
            'midtrans_transaction_status' => $this->statusTransaksiMidtrans($transaction),
        ];
    }

    /** Kolom transaksi ada di skema? Pemeriksaan skema yang gagal dianggap "ada" (keadaan normal sesudah migrate): INSERT yang gagal tetap dilaporkan apa adanya. */
    private function kolomTransaksiTersedia(): bool
    {
        try {
            return Schema::hasColumn('pembayaran_pesanan', 'midtrans_transaction_id')
                && Schema::hasColumn('pembayaran_pesanan', 'midtrans_transaction_status');
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * transaction_id Midtrans, disimpan PERMANEN di buku (kontrak FMS mewajibkan midtrans.transactionId; sebelumnya nilai
     * ini hanya hidup di objek transaksi). Kosong = NULL. Kolom 100 karakter, sama dengan batas FMS.
     */
    private function idTransaksiMidtrans(object $transaction): ?string
    {
        $id = trim((string) ($transaction->transaction_id ?? ''));

        return $id === '' ? null : mb_substr($id, 0, 100);
    }

    /** transaction_status Midtrans saat uang dicatat (settlement atau capture). Kosong = NULL. */
    private function statusTransaksiMidtrans(object $transaction): ?string
    {
        $status = trim((string) ($transaction->transaction_status ?? ''));

        return $status === '' ? null : mb_substr($status, 0, 20);
    }

    /**
     * Simpan bukti bayar ke disk private. Isi berkas diperiksa (bukan nama dari klien): hanya jpg/jpeg/png/pdf, maks 2 MB.
     * String dianggap path yang sudah tersimpan dan harus di bawah folder bukti-bayar/.
     *
     * @return array{0: ?string, 1: bool} path dan apakah berkas baru dibuat (perlu dihapus bila pencatatan gagal)
     */
    private function olahBukti(mixed $bukti): array
    {
        if ($bukti === null || $bukti === '') {
            return [null, false];
        }

        if (is_string($bukti)) {
            if (preg_match('#^'.self::FOLDER_BUKTI.'/[A-Za-z0-9_./-]+$#', $bukti) !== 1 || str_contains($bukti, '..')) {
                throw new PembayaranDitolak('Lokasi bukti pembayaran tidak valid.', 'bukti_bayar');
            }

            return [$bukti, false];
        }

        if (! $bukti instanceof UploadedFile || ! $bukti->isValid()) {
            throw new PembayaranDitolak('Berkas bukti pembayaran tidak valid.', 'bukti_bayar');
        }

        if (! in_array(strtolower((string) $bukti->guessExtension()), self::EKSTENSI_BUKTI, true)) {
            throw new PembayaranDitolak('Bukti pembayaran harus berupa berkas JPG, PNG, atau PDF.', 'bukti_bayar');
        }

        if ($bukti->getSize() > self::MAKS_BUKTI_KB * 1024) {
            throw new PembayaranDitolak('Bukti pembayaran maksimal '.(self::MAKS_BUKTI_KB / 1024).' MB.', 'bukti_bayar');
        }

        $path = Storage::disk('local')->putFile(self::FOLDER_BUKTI.'/'.now()->format('Y/m'), $bukti);

        if ($path === false) {
            throw new PembayaranDitolak('Bukti pembayaran gagal disimpan. Coba lagi.', 'bukti_bayar');
        }

        return [$path, true];
    }

    // ------------------------------------------------------------------
    // Infrastruktur
    // ------------------------------------------------------------------

    /**
     * @template T
     *
     * @param  Closure(): T  $kerjakan
     * @return T
     */
    private function transaksi(Closure $kerjakan): mixed
    {
        self::$kedalamanPintu++;

        try {
            return DB::transaction(function () use ($kerjakan) {
                $hasil = $kerjakan();

                // Setelah commit TERLUAR (bukan sebelumnya): pembaca lain tidak boleh mengisi ulang cache dengan angka lama
                // di antara penghapusan cache dan commit. Kegagalan cache tidak boleh membatalkan pembayaran yang sudah tercatat.
                DB::afterCommit(fn () => AuditLog::tahanGagal(fn () => DashboardMetrics::lupakanCache(), 'lupakan cache dashboard setelah pembayaran'));

                return $hasil;
            });
        } finally {
            self::$kedalamanPintu--;
        }
    }

    /**
     * Apakah kode yang sedang berjalan ada di dalam salah satu method tulis service ini? Dipakai PesanProgramObserver untuk
     * membedakan penulisan ringkasan pembayaran yang sah (lewat pintu) dari penulis liar.
     */
    public static function sedangDiPintu(): bool
    {
        return self::$kedalamanPintu > 0;
    }

    /** Ambil ulang baris pesanan (termasuk yang di-soft-delete) sambil mengunci; query pertama di dalam transaksi. */
    private function kunci(PesanProgram $pesanan): PesanProgram
    {
        return PesanProgram::withTrashed()->whereKey($pesanan->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Kunci pesanan DULU, baru baris pembayarannya (urutan yang sama di semua method, sehingga dua aksi serentak pada
     * pesanan yang sama tidak bisa saling menunggu dalam lingkaran).
     *
     * @return array{0: PesanProgram, 1: PembayaranPesanan}
     */
    private function kunciPembayaran(PembayaranPesanan $pembayaran): array
    {
        $locked = PesanProgram::withTrashed()->whereKey($pembayaran->pesan_program_id)->lockForUpdate()->firstOrFail();
        $baris = PembayaranPesanan::query()->whereKey($pembayaran->getKey())->lockForUpdate()->firstOrFail();

        return [$locked, $baris];
    }

    /** @param array<string, mixed> $atribut */
    private function simpanBaris(PesanProgram $locked, array $atribut): PembayaranPesanan
    {
        $baris = new PembayaranPesanan;
        $baris->forceFill(['pesan_program_id' => $locked->getKey(), 'perlu_rekonsiliasi' => false] + $atribut)->save();

        return $baris;
    }

    /**
     * Salin atribut milik service dari baris terkunci ke objek pemanggil. Hanya atribut ini (dan hanya sebagai nilai
     * "sudah tersimpan"): atribut lain yang masih berubah di objek pemanggil (mis. midtrans_status di apply()) tidak disentuh.
     */
    private function salin(PesanProgram $dari, PesanProgram $ke): void
    {
        $nilai = array_intersect_key($dari->getAttributes(), array_flip(self::ATRIBUT_MILIK_SERVICE));

        $ke->setRawAttributes(array_merge($ke->getAttributes(), $nilai));
        $ke->syncOriginalAttributes(array_keys($nilai));
    }

    /** @return array<string, mixed> */
    private function rincianLog(PesanProgram $locked, PembayaranPesanan $pembayaran): array
    {
        return [
            'pesan_program_id' => $locked->getKey(),
            'order_id' => $locked->order_id,
            'jenis' => $pembayaran->jenis,
            'nominal' => (int) $pembayaran->nominal,
            'sumber' => $pembayaran->sumber,
            'metode' => $pembayaran->metode,
            'no_kwitansi' => $pembayaran->no_kwitansi,
            'dibayar_at' => $pembayaran->dibayar_at?->toIso8601String(),
            'total_tagihan' => (int) $locked->total_tagihan,
            'total_dibayar' => (int) $locked->total_dibayar,
            'sisa_tagihan' => max(0, (int) $locked->total_tagihan - (int) $locked->total_dibayar),
            'status_sesudahnya' => $locked->status,
        ];
    }
}
