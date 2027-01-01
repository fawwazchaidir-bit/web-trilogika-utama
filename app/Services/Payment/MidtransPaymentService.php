<?php

namespace App\Services\Payment;

use App\Models\PesanProgram;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Midtrans\Config as MidtransConfig;
use Midtrans\Transaction as MidtransTransaction;

/**
 * Satu-satunya pintu untuk menentukan status pembayaran pesanan.
 *
 * Prinsip: status LUNAS hanya boleh berasal dari data yang diambil langsung
 * dari API Midtrans (server-to-server), tidak pernah dari browser atau dari
 * isi payload webhook mentah. Method ini aman dipanggil berkali-kali
 * (idempoten) oleh webhook, callback browser, maupun job terjadwal.
 */
class MidtransPaymentService
{
    public const STATUS_PROCESS_FULL = 'process_full';

    public const STATUS_PROCESS_DP = 'process_dp';

    public const STATUS_PAID_FULL = 'paid_full';

    public const STATUS_PAID_DP = 'paid_dp';

    public const STATUS_CANCELED = 'canceled';

    /**
     * payment_type (dan midtrans_status) pesanan total Rp0 yang langsung lunas tanpa Midtrans.
     * Pesanan seperti ini tidak punya transaksi di Midtrans, jadi tidak boleh disinkronkan.
     */
    public const PAYMENT_TYPE_FREE = 'free';

    /**
     * payment_type (dan midtrans_status) pesanan manual: dibuat admin untuk peserta yang membayar langsung di kantor atau
     * lokasi (tunai, transfer ke rekening, EDC). Pesanan seperti ini tidak punya transaksi di Midtrans dan TIDAK PERNAH
     * boleh disentuh Midtrans (sinkron, webhook, cron, Tandai batal massal, halaman bayar). Pembayarannya dicatat lewat
     * PembayaranService (baris sumber manual). Bukan payment_type bawaan Midtrans, jadi tidak tertimpa oleh apply().
     */
    public const PAYMENT_TYPE_MANUAL = 'manual';

    /** payment_type yang tidak punya transaksi Midtrans, untuk kondisi query (whereIn/whereNotIn). */
    public const PAYMENT_TYPE_TANPA_MIDTRANS = [self::PAYMENT_TYPE_FREE, self::PAYMENT_TYPE_MANUAL];

    /** Status pesanan yang masih menunggu pembayaran. */
    public const PENDING_STATUSES = [self::STATUS_PROCESS_FULL, self::STATUS_PROCESS_DP];

    /** Status pesanan yang sudah lunas (termasuk nilai lama 'dp'/'full'). */
    public const PAID_STATUSES = [self::STATUS_PAID_FULL, self::STATUS_PAID_DP, 'dp', 'full'];

    /** Status Midtrans yang berarti transaksi gagal/berakhir tanpa pembayaran. */
    private const MIDTRANS_FAILED = ['deny', 'cancel', 'expire', 'failure'];

    /**
     * Batas waktu (detik) fetchStatus bila config/midtrans.php tidak menyebutnya: membuka koneksi, dan seluruh panggilan.
     * Status transaksi Midtrans normalnya dijawab dalam hitungan detik; yang melewati batas dianggap gagal dan dicoba lagi
     * oleh webhook (retry Midtrans), cron sinkron (10 menit), atau admin.
     */
    public const CONNECT_TIMEOUT_STATUS_BAWAAN = 5;

    public const TIMEOUT_STATUS_BAWAAN = 10;

    // Hasil sinkronisasi (untuk log, response, dan test)
    public const RESULT_PAID = 'paid';

    public const RESULT_ALREADY_PAID = 'already_paid';

    /** Pesanan gratis (Rp0): tidak ada transaksi Midtrans, tidak diproses. */
    public const RESULT_FREE = 'free';

    /** Pesanan manual: tidak ada transaksi Midtrans, tidak diproses. */
    public const RESULT_MANUAL = 'manual';

    public const RESULT_PENDING = 'pending';

    public const RESULT_CANCELED = 'canceled';

    public const RESULT_NOT_FOUND = 'not_found';

    public const RESULT_AMOUNT_MISMATCH = 'amount_mismatch';

    public const RESULT_NEEDS_REVIEW = 'needs_review';

    public const RESULT_ERROR = 'error';

    /**
     * Pesanan yang tidak punya transaksi di Midtrans: gratis (Rp0) atau manual. SATU helper untuk setiap tempat yang
     * menyaring pesanan sebelum memanggil API Midtrans; jangan menulis perbandingan payment_type sendiri.
     *
     * @param  PesanProgram|string|null  $pesananAtauPaymentType  pesanan, atau nilai payment_type-nya
     */
    public static function tanpaMidtrans(PesanProgram|string|null $pesananAtauPaymentType): bool
    {
        $tipe = $pesananAtauPaymentType instanceof PesanProgram
            ? $pesananAtauPaymentType->payment_type
            : $pesananAtauPaymentType;

        return in_array($tipe, self::PAYMENT_TYPE_TANPA_MIDTRANS, true);
    }

    /** Hasil sync()/apply() untuk pesanan yang tidak punya transaksi Midtrans (lihat tanpaMidtrans): manual atau gratis. */
    private static function hasilTanpaMidtrans(PesanProgram $order): string
    {
        return $order->payment_type === self::PAYMENT_TYPE_MANUAL ? self::RESULT_MANUAL : self::RESULT_FREE;
    }

    /**
     * Set konfigurasi global SDK Midtrans dari config/midtrans.php.
     * Dipanggil sekali di AppServiceProvider::boot().
     */
    public static function configure(): void
    {
        MidtransConfig::$serverKey = (string) config('midtrans.server_key');
        MidtransConfig::$isProduction = (bool) config('midtrans.is_production');
        MidtransConfig::$isSanitized = (bool) config('midtrans.is_sanitized');
        MidtransConfig::$is3ds = (bool) config('midtrans.is_3ds');
    }

    /**
     * Detik dari config('midtrans.'.$kunci). Nilai kosong, nol, atau negatif memakai $bawaan, karena curl memaknai 0
     * sebagai "tanpa batas" dan itu persis yang mau dicegah.
     */
    private static function batasWaktuStatus(string $kunci, int $bawaan): int
    {
        $nilai = (int) config('midtrans.'.$kunci, $bawaan);

        return $nilai >= 1 ? $nilai : $bawaan;
    }

    /**
     * Verifikasi signature_key notifikasi Midtrans.
     * signature = SHA512(order_id + status_code + gross_amount + server_key)
     */
    public function isValidSignature(array $payload): bool
    {
        $serverKey = (string) config('midtrans.server_key');

        if ($serverKey === '' || empty($payload['signature_key'])) {
            return false;
        }

        $expected = hash('sha512',
            ($payload['order_id'] ?? '')
            .($payload['status_code'] ?? '')
            .($payload['gross_amount'] ?? '')
            .$serverKey
        );

        return hash_equals($expected, (string) $payload['signature_key']);
    }

    /**
     * Ambil status transaksi langsung dari API Midtrans.
     * Mengembalikan null jika transaksi belum ada di Midtrans (HTTP 404),
     * yaitu ketika user belum memilih metode pembayaran di popup Snap.
     *
     * "Belum ada" hanya dikenali dari KODE exception, tidak dari isi pesannya. SDK memberi kode 404
     * untuk dua bentuk 404 asli (HTTP 404, atau HTTP 200 dengan status_code "404" di body), sedangkan
     * pesan exception memuat body respons dan pesan curl mentah, yang bisa memuat angka 404 secara
     * kebetulan (UUID, Ray ID, nomor port, jumlah byte). Pencocokan teks membuat error 401/5xx atau
     * jaringan gagal terbaca sebagai "belum ada transaksi", padahal hasil ini dipakai sebagai gerbang
     * aman pembatalan pesanan (DashboardMetrics::tandaiBatalMenggantung).
     *
     * Respons HTTP 200 yang bukan JSON objek (body kosong, halaman HTML dari proxy/WAF/pemeliharaan,
     * JSON null atau skalar) juga dilempar, bukan dikembalikan sebagai null: SDK memanggil json_decode
     * tanpa JSON_THROW_ON_ERROR sehingga body seperti itu menjadi null, identik dengan "belum ada
     * transaksi", padahal Midtrans sama sekali tidak menjawab soal transaksi (bisa jadi sudah dibayar).
     * Prinsipnya: tidak tahu = jangan batalkan. Null hanya boleh berasal dari 404 asli di blok catch.
     *
     * Panggilan dibatasi waktu: SDK Midtrans 2.6.1 tidak memasang timeout curl sama sekali, jadi koneksi yang macet
     * (half-open, server tak menjawab) menahan pemanggil tanpa batas: webhook, callback browser, payments:sync-pending
     * (CLI tanpa max_execution_time, sampai 200 pesanan per putaran), dan aksi Kirim ulang FMS yang memanggilnya di
     * dalam transaksi database berkunci (FmsKirimUlang). Batas waktu dilempar sebagai exception (kode curl 28, bukan
     * 404), sama seperti jaringan gagal lain, sehingga tetap berarti "tidak tahu" dan bukan "belum ada transaksi".
     * Batas ini per panggilan, bukan per putaran: putaran yang memanggil banyak pesanan tetap bisa lama bila Midtrans
     * macet (setiap panggilan habis waktu).
     *
     * Opsi curl dipasang hanya selama panggilan ini lalu dikembalikan di finally, jadi panggilan SDK lain (mis. token
     * Snap) tidak terpengaruh. Opsi yang sudah dipasang pemanggil dipertahankan, apa pun nilainya: DashboardMetrics
     * 3/8 detik lebih ketat dari bawaan, AuditPaidOrders 5/15 detik sengaja lebih longgar untuk run CLI yang panjang.
     * SDK mensyaratkan kunci CURLOPT_HTTPHEADER ada begitu opsi curl diisi.
     *
     * @throws \Throwable untuk error jaringan/otentikasi/respons tak terbaca (agar bisa di-retry)
     */
    public function fetchStatus(string $orderId): ?object
    {
        $opsiAsli = MidtransConfig::$curlOptions;
        MidtransConfig::$curlOptions = array_replace([
            CURLOPT_HTTPHEADER => [],
            CURLOPT_CONNECTTIMEOUT => self::batasWaktuStatus('status_connect_timeout', self::CONNECT_TIMEOUT_STATUS_BAWAAN),
            CURLOPT_TIMEOUT => self::batasWaktuStatus('status_timeout', self::TIMEOUT_STATUS_BAWAAN),
        ], $opsiAsli);

        try {
            $response = MidtransTransaction::status($orderId);
        } catch (\Throwable $e) {
            if ((int) $e->getCode() === 404) {
                return null;
            }
            throw $e;
        } finally {
            MidtransConfig::$curlOptions = $opsiAsli;
        }

        if (! is_array($response) && ! is_object($response)) {
            throw new \UnexpectedValueException('Respons Midtrans bukan JSON objek (tipe: '.get_debug_type($response).')');
        }

        return (object) $response;
    }

    /**
     * Cek status ke Midtrans lalu terapkan ke pesanan.
     */
    public function sync(PesanProgram $order): string
    {
        // Pesanan gratis dan manual tidak punya transaksi di Midtrans; jangan tanya API dan jangan ubah apa pun.
        if (self::tanpaMidtrans($order)) {
            return self::hasilTanpaMidtrans($order);
        }

        if (empty($order->order_id)) {
            return self::RESULT_NOT_FOUND;
        }

        try {
            $transaction = $this->fetchStatus($order->order_id);
        } catch (\Throwable $e) {
            Log::warning('Midtrans sync gagal menghubungi API', [
                'order_id' => $order->order_id,
                'error' => $e->getMessage(),
            ]);

            return self::RESULT_ERROR;
        }

        return $this->apply($order, $transaction);
    }

    /**
     * Terapkan status transaksi Midtrans ke pesanan secara atomik & idempoten.
     */
    public function apply(PesanProgram $order, ?object $transaction): string
    {
        return DB::transaction(function () use ($order, $transaction) {
            /** @var PesanProgram $locked */
            $locked = PesanProgram::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            // Dicek ulang pada baris terkunci: payload Midtrans tidak boleh menimpa pesanan gratis maupun manual
            // (apply() bisa dipanggil webhook langsung tanpa melewati sync()).
            if (self::tanpaMidtrans($locked)) {
                return self::hasilTanpaMidtrans($locked);
            }

            $locked->payment_synced_at = now();

            if ($transaction === null) {
                $locked->save();

                return self::RESULT_NOT_FOUND;
            }

            $trxStatus = (string) ($transaction->transaction_status ?? '');
            $fraudStatus = (string) ($transaction->fraud_status ?? 'accept');
            $locked->midtrans_status = $trxStatus;

            // Jenis pembayaran aktual (qris, gopay, bank_transfer, ...) untuk rekonsiliasi
            if (! empty($transaction->payment_type)) {
                $locked->payment_type = (string) $transaction->payment_type;
            }

            $isPaid = $trxStatus === 'settlement'
                || ($trxStatus === 'capture' && $fraudStatus === 'accept');

            if ($isPaid) {
                $result = $this->markPaid($locked, $transaction);
            } elseif (in_array($trxStatus, self::MIDTRANS_FAILED, true)) {
                $result = $this->markFailed($locked);
            } else {
                // pending, capture+challenge, authorize, refund, chargeback, dst.
                $result = self::RESULT_PENDING;
            }

            $locked->save();
            $order->setRawAttributes($locked->getAttributes(), true);

            return $result;
        });
    }

    private function markPaid(PesanProgram $order, object $transaction): string
    {
        $buku = app(PembayaranService::class);

        if (in_array($order->status, self::PAID_STATUSES, true)) {
            // Pengulangan biasa (webhook ganda, halaman sukses dibuka lagi) aman diabaikan. Tetapi bila pesanan sudah
            // dilunasi lewat jalur lain (mis. admin mencatat tunai) dan uang Midtrans ini belum punya tempat di buku
            // pembayaran, uang itu tidak boleh hilang diam-diam: dilaporkan supaya admin memutuskan (kelebihan bayar).
            if ($buku->midtransSudahDibukukan($order, $transaction)) {
                return self::RESULT_ALREADY_PAID;
            }

            $buku->laporkanMidtransPerluDitinjau($order, $transaction, PembayaranService::SEBAB_SUDAH_LUNAS_TANPA_CATATAN);

            return self::RESULT_NEEDS_REVIEW;
        }

        if (! in_array($order->status, self::PENDING_STATUSES, true)) {
            // Contoh: pesanan sudah di-cancel admin tetapi uang ternyata masuk.
            $buku->laporkanMidtransPerluDitinjau($order, $transaction, PembayaranService::SEBAB_PESANAN_TIDAK_MENUNGGU);

            return self::RESULT_NEEDS_REVIEW;
        }

        $expected = $this->tagihanMidtrans($order);
        $received = (int) round((float) ($transaction->gross_amount ?? 0));

        if ($expected !== $received) {
            Log::error('Midtrans: nominal pembayaran tidak sesuai tagihan', [
                'order_id' => $order->order_id,
                'expected' => $expected,
                'received' => $received,
            ]);

            return self::RESULT_AMOUNT_MISMATCH;
        }

        // Nominal sudah cocok (pengecekan di atas tidak diubah). Pembayaran dicatat sebagai baris riwayat di transaksi
        // apply() yang sama (baris pesanan sudah terkunci di sana; PembayaranService memakai kunci yang sama tanpa
        // menunggu dirinya sendiri), dan status/paid_at DITURUNKAN dari pembayaran oleh PembayaranService::hitungUlang,
        // bukan ditulis di sini. Idempoten lewat midtrans_order_id yang unik.
        $pembayaran = $buku->catatDariMidtrans($order, $transaction);

        if ($pembayaran?->isVoid()) {
            // Midtrans mengabarkan uang masuk untuk transaksi yang pembayarannya sudah di-void super-admin: jangan
            // menghidupkannya lagi diam-diam; status tidak berubah dan perlu ditinjau.
            $buku->laporkanMidtransPerluDitinjau($order, $transaction, PembayaranService::SEBAB_DI_VOID);

            return self::RESULT_NEEDS_REVIEW;
        }

        if ($pembayaran !== null && ! $pembayaran->wasRecentlyCreated && ! in_array($order->status, self::PAID_STATUSES, true)) {
            // Transaksi ini sudah dibukukan sebelumnya dan masih berlaku, tetapi pesanan tidak lunas: seluruh uangnya sudah
            // dikembalikan (refund penuh). Melapor "paid" di sini menyesatkan (status tidak berubah, dan #50 menyebutnya
            // jadi lunas); biarkan apa adanya dan minta ditinjau (mis. pesanan dibatalkan lewat tombol Canceled).
            $buku->laporkanMidtransPerluDitinjau($order, $transaction, PembayaranService::SEBAB_DIKEMBALIKAN);

            return self::RESULT_NEEDS_REVIEW;
        }

        return self::RESULT_PAID;
    }

    /**
     * Nominal transaksi Midtrans yang seharusnya tercatat untuk pesanan ini: harga + biaya admin, dibulatkan ke rupiah.
     * Untuk pesanan DP, `harga` menyimpan nominal DP (transaksi Midtrans pertama), jadi hasilnya nominal DP + biaya admin.
     * Satu sumber rumus: dipakai pengecekan nominal markPaid dan command audit payments:audit-paid.
     */
    public function tagihanMidtrans(PesanProgram $order): int
    {
        return (int) round((float) $order->harga + (float) ($order->admin_fee ?? 0));
    }

    private function markFailed(PesanProgram $order): string
    {
        if (in_array($order->status, self::PENDING_STATUSES, true)) {
            $order->status = self::STATUS_CANCELED;
        }

        return self::RESULT_CANCELED;
    }

    /**
     * Hitung pemakaian kode promo/referral SATU KALI saat pesanan lunas.
     * Dipanggil oleh PesanProgramObserver, sehingga juga berlaku ketika
     * admin mengubah status menjadi lunas secara manual.
     */
    public function countCodeUsage(PesanProgram $order): void
    {
        if ($order->code_usage_counted_at !== null
            || ! in_array($order->status, self::PAID_STATUSES, true)
            || (! $order->promo_code_id && ! $order->referral_code_id)) {
            return;
        }

        DB::transaction(function () use ($order) {
            // Klaim penanda secara atomik agar tidak terhitung dua kali
            $claimed = PesanProgram::query()
                ->whereKey($order->getKey())
                ->whereNull('code_usage_counted_at')
                ->update(['code_usage_counted_at' => now()]);

            if ($claimed === 0) {
                return;
            }

            if ($order->promo_code_id) {
                PromoCode::query()->whereKey($order->promo_code_id)->increment('used_count');
            }

            if ($order->referral_code_id) {
                ReferralCode::query()->whereKey($order->referral_code_id)->increment('used_count');
            }
        });

        $order->code_usage_counted_at = now();
        $order->syncOriginalAttribute('code_usage_counted_at');
    }

    /** Waktu transaksi Midtrans (zona Asia/Jakarta) dalam zona aplikasi; sekarang bila kosong atau tak terbaca. */
    public static function parseTime(?string $value): Carbon
    {
        if (! $value) {
            return now();
        }

        try {
            // Waktu dari Midtrans dalam zona Asia/Jakarta
            return Carbon::parse($value, 'Asia/Jakarta')->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return now();
        }
    }
}
