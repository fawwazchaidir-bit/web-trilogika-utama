<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Services\Payment\MidtransPaymentService;
use App\Support\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Menulis baris outbox FMS. Satu-satunya efek integrasi FMS pada jalur uang: satu INSERT dalam transaksi yang SAMA
 * dengan baris buku pembayaran (dipanggil PembayaranService::catatDariMidtrans setelah hitung ulang dan log, sebelum
 * salin). Sengaja bukan DB::afterCommit: INSERT di dalam transaksi tidak punya celah crash antara commit dan callback,
 * dan tidak ada efek samping luar yang perlu menunggu commit karena pengiriman ke FMS dan email dikerjakan command
 * terjadwal. Tidak ada HTTP, email, atau antrean di sini.
 *
 * PRINSIP: hook ini TIDAK PERNAH menahan atau menggagalkan pencatatan uang.
 *  - Fitur mati (FmsKonfigurasi::aktif() false: FMS_ENABLED=false, kredensial atau go-live kosong) = kembali seketika,
 *    nol query, nol perubahan perilaku.
 *  - Penulisan outbox berjalan di dalam savepoint (DB::transaction bersarang): bila gagal, hanya outbox yang dibatalkan,
 *    ledger tetap tersimpan. Kegagalan biasa (tabel belum ada karena migrasi belum jalan, kolom, kunci unik, galat
 *    program) dilaporkan lalu ditelan; baris yang terlewat dibuat kemudian oleh fms:cocokkan-outbox.
 *  - Satu-satunya yang dilempar ulang: kegagalan yang berarti server sudah membatalkan atau memutus transaksi bisnis
 *    (deadlock, koneksi putus), sama dengan AuditLog::tahanGagal, supaya Laravel membatalkannya dengan bersih. Koneksi
 *    putus saat ROLLBACK TO SAVEPOINT juga terdeteksi (tingkat transaksi turun), dan yang dilempar ulang hanya
 *    pengecualian driver tanpa SQL dan nilai bind (lihat tanpaDataPribadi).
 *  - Laporan kegagalan HANYA memuat uuid pesanan, id baris buku, kelas galat, dan SQLSTATE. Tidak memuat pesan galat:
 *    pesan QueryException menyertakan nilai bind (payload dengan nama dan email peserta).
 *
 * Idempotensi: hanya cabang "baris buku BARU dibuat" yang memanggil hook ini (cabang baris lama tidak). Selain itu
 * pembayaran_pesanan_id dan event_id UNIQUE di database, dan baris yang sudah ada diperiksa lebih dulu.
 */
final class FmsOutboxService
{
    public function __construct(private FmsKonfigurasi $konfigurasi, private FmsPayloadBuilder $builder) {}

    /**
     * Pintu masuk dari PembayaranService. Tidak melempar kecuali kegagalan yang mematikan transaksi (lihat kelas).
     * Seluruh isinya, termasuk membuat service dari container, berada di dalam try.
     *
     * @param  PesanProgram  $locked  pesanan yang sedang dikunci transaksi pencatatan
     * @param  PembayaranPesanan  $pembayaran  baris buku yang BARU dibuat
     * @param  object  $transaksi  objek transaksi Midtrans (transaction_id, transaction_status, fraud_status, payment_type)
     */
    public static function catatAman(PesanProgram $locked, PembayaranPesanan $pembayaran, object $transaksi): ?FmsOutbox
    {
        // Tingkat transaksi pembungkus (pencatatan buku pembayaran), dicatat tepat sebelum savepoint dibuka. 0 = belum dicatat.
        $tingkat = 0;

        try {
            $service = app(self::class);

            // Saklar dan syarat go-live diperiksa lebih dulu tanpa menyentuh database: fitur mati = nol query.
            if (! $service->konfigurasi->aktif() || ! $service->layak($locked, $pembayaran)) {
                return null;
            }

            $tingkat = DB::transactionLevel();

            // Savepoint: kegagalan menulis outbox membatalkan outbox saja, tidak ledger di transaksi terluar.
            return DB::transaction(fn () => $service->buatBaris($locked, $pembayaran, $transaksi));
        } catch (Throwable $e) {
            if (self::transaksiPembungkusHilang($tingkat) || AuditLog::mematikanTransaksi($e)) {
                throw self::tanpaDataPribadi($e);
            }

            self::laporkanGagal($e, $locked, $pembayaran);

            return null;
        }
    }

    /**
     * Apakah transaksi yang membungkus hook ini sudah hilang? Koneksi yang putus tepat saat ROLLBACK TO SAVEPOINT membuat
     * Laravel mereset tingkat transaksi ke 0 (Connection::handleRollBackException), padahal transaksi pembungkus ikut
     * hilang bersama koneksinya. AuditLog::mematikanTransaksi() mensyaratkan tingkat >= 1, jadi pada keadaan itu galat
     * keliru dianggap aman ditelan: webhook menjawab 200 "paid" sementara buku tidak tersimpan dan Midtrans tidak
     * mengulang. Dengan membandingkan tingkat transaksi dengan yang tercatat sebelum savepoint, kehilangan itu terdeteksi
     * apa pun pesan galatnya. Pada kegagalan biasa tingkat kembali ke nilai semula, jadi tidak ada yang berubah.
     */
    private static function transaksiPembungkusHilang(int $tingkat): bool
    {
        if ($tingkat < 1) {
            return false;
        }

        try {
            return DB::transactionLevel() < $tingkat;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Pengecualian yang dilempar ulang masuk ke penangan galat Laravel dan ditulis ke storage/logs/laravel.log. Pesan
     * QueryException dan DeadlockException membawa SQL lengkap berikut nilai bind, padahal INSERT outbox memuat payload
     * (nama, email, dan telepon peserta). Yang dilempar ulang hanya pengecualian driver (PDOException): pesannya berasal
     * dari server database ("Deadlock found when trying to get lock", "server has gone away") tanpa nilai bind, dan Laravel
     * tetap mengenalinya sebagai deadlock atau koneksi putus seperti sebelumnya.
     */
    private static function tanpaDataPribadi(Throwable $e): Throwable
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            // QueryException dan DeadlockException milik Laravel juga turunan PDOException, tetapi pesannya memuat SQL dan
            // nilai bind. Yang dicari pengecualian driver aslinya: kelas PDOException itu sendiri.
            if ($x::class === PDOException::class) {
                return $x;
            }
        }

        // Tidak seharusnya terjadi (QueryException selalu membawa PDOException); jangan sampai pesan aslinya ikut terlempar.
        return new RuntimeException('FMS: kegagalan database saat menulis outbox ('.$e::class.').');
    }

    /**
     * Apakah pembayaran ini harus dilaporkan ke FMS? Hanya uang Midtrans yang sungguhan: sumber midtrans, jenis dp atau
     * penuh, belum di-void, bukan pesanan gratis/manual (tanpa transaksi Midtrans) dan bukan inputan admin, dan dibayar
     * pada atau sesudah 00:00 WIB tanggal go-live. Pelunasan manual, refund, migrasi, dan data lama tidak pernah lolos
     * (fase 2 di kontrak). Tidak menyentuh database.
     */
    public function layak(PesanProgram $pesanan, PembayaranPesanan $pembayaran): bool
    {
        return $pembayaran->sumber === PembayaranPesanan::SUMBER_MIDTRANS
            && in_array($pembayaran->jenis, [PembayaranPesanan::JENIS_DP, PembayaranPesanan::JENIS_PENUH], true)
            && ! $pembayaran->isVoid()
            && ! MidtransPaymentService::tanpaMidtrans($pesanan)
            && ! $pesanan->diinputAdmin()
            && $pembayaran->dibayar_at !== null
            && $this->konfigurasi->sesudahGoLive($pembayaran->dibayar_at);
    }

    /**
     * Bangun payload lalu simpan baris outbox. Idempoten: baris yang sudah ada untuk pembayaran ini dikembalikan apa
     * adanya (tidak ditimpa). Payload tak lolos validasi menjadi baris NEEDS_ADMIN tanpa payload (tidak akan dikirim).
     *
     * $susulan = true khusus pencocokan celah (fms:cocokkan-outbox): baris dibuat BELAKANGAN untuk pembayaran yang
     * terlewat hook (migrasi belum jalan, galat sesaat, jendela deploy). Baris susulan (1) boleh mengambil dari API
     * Midtrans id transaksi yang belum tersimpan di buku lama, dan fraud_status bila statusnya capture (jalur hook TIDAK
     * pernah memanggil jaringan: objek transaksinya sudah dibawa), dan (2) tidak pernah menerima email otomatis
     * (status_email = DILEWATI): peserta tidak boleh tiba-tiba menerima email invoice untuk pembayaran yang terjadi
     * sebelum fitur menyala. Admin tetap dapat memakai "Kirim ulang email".
     *
     * @throws FmsTransaksiMidtransTertunda hanya bila $susulan dan Midtrans tidak menjawab saat statusnya perlu diambil:
     *                                      baris TIDAK dibuat (pembayaran itu dicoba lagi putaran berikutnya), bukan dibuat
     *                                      sebagai NEEDS_ADMIN permanen. Jalur hook tidak pernah memanggil jaringan.
     */
    public function buatBaris(PesanProgram $pesanan, PembayaranPesanan $pembayaran, ?object $transaksi = null, bool $susulan = false): FmsOutbox
    {
        $ada = FmsOutbox::query()->where('pembayaran_pesanan_id', $pembayaran->getKey())->first();

        if ($ada !== null) {
            return $ada;
        }

        $hasil = $this->bangunHasil($pesanan, $pembayaran, $transaksi, $susulan);
        $siap = $hasil->siapKirim();

        $baris = new FmsOutbox;
        $baris->forceFill([
            'pesan_program_id' => $pesanan->getKey(),
            'pembayaran_pesanan_id' => $pembayaran->getKey(),
            // Dipotong ke lebar kolom: id transaksi yang aneh (baris NEEDS_ADMIN) tidak boleh membuat INSERT gagal di MySQL strict.
            'event_id' => mb_substr($hasil->eventId, 0, 200),
            'order_uuid' => mb_substr($hasil->orderUuid, 0, 36),
            'payload' => $hasil->json,
            'payload_sha256' => $hasil->sha256(),
            'status_sinkron' => $hasil->statusAwal(),
            'alasan' => $hasil->alasan,
            'pesan_terakhir' => $hasil->pesan,
            'percobaan' => 0,
            'resend_seq' => 1,
            'idempotency_key' => mb_substr(FmsOutbox::kunciIdempotensi($hasil->eventId), 0, 128),
            'next_attempt_at' => $siap ? now() : null,
            'status_email' => $susulan ? FmsOutbox::EMAIL_DILEWATI : null,
            'email_pesan_terakhir' => $susulan ? 'Baris susulan (pencocokan celah): email tidak dikirim otomatis.' : null,
        ])->save();

        return $baris;
    }

    /**
     * Payload dari data pesanan dan buku saat ini (tanpa menulis apa pun). Dipakai buatBaris dan "bangun ulang" saat
     * admin mengirim ulang. $bolehAmbilDariMidtrans mengizinkan satu panggilan API Midtrans bila buku tidak cukup:
     *  - id transaksi tidak tersimpan di buku (baris lama), atau
     *  - status transaksi di buku capture (kartu): fraud_status tidak disimpan di buku, sedangkan FMS hanya menerima
     *    capture bila fraudStatus = accept (kontrak v1.2, keputusan #113) dan web tidak boleh menebaknya.
     * Baris settlement tidak memanggil Midtrans (fraudStatus opsional dan hanya informasi untuk settlement). Jalur
     * webhook tidak pernah mengizinkannya (objek transaksinya sudah dibawa hook). Midtrans yang menjawab 404 (transaksi
     * memang tidak ada) membuat pembangun menjawab "tidak diketahui" (NEEDS_ADMIN) tanpa mengarang nilainya. Midtrans yang
     * TIDAK menjawab (jaringan, batas waktu, 5xx, kunci ditolak, respons tak terbaca) bukan jawaban apa pun: dilempar
     * sebagai FmsTransaksiMidtransTertunda supaya pemanggil tidak menyimpulkan sesuatu yang permanen dari gangguan sesaat.
     * Bila Midtrans menjawab challenge atau deny, capture ditahan (NEEDS_ADMIN, FRAUD_BELUM_ACCEPT; keputusan CEO 24 Des
     * 2026, K6 Opsi 2): tanpa payload dan tanpa permintaan ke FMS.
     *
     * @throws FmsTransaksiMidtransTertunda hanya bila $bolehAmbilDariMidtrans dan status perlu diambil dan Midtrans tidak menjawab
     */
    public function bangunHasil(PesanProgram $pesanan, PembayaranPesanan $pembayaran, ?object $transaksi = null, bool $bolehAmbilDariMidtrans = false): FmsPayloadHasil
    {
        if ($bolehAmbilDariMidtrans && $transaksi === null && $this->akanMenghubungiMidtrans($pembayaran)) {
            $transaksi = $this->ambilTransaksiMidtrans($pembayaran);
        }

        return $this->builder->bangun($pesanan, $pembayaran, $transaksi);
    }

    /** Buku saja tidak cukup untuk payload: id transaksi kosong, atau status capture (fraud_status hanya hidup di objek transaksi). */
    private function perluObjekTransaksi(PembayaranPesanan $pembayaran): bool
    {
        return trim((string) $pembayaran->midtrans_transaction_id) === ''
            || FmsPayloadBuilder::statusDariBuku($pembayaran) === 'capture';
    }

    /**
     * Apakah membangun baris untuk pembayaran ini (dengan izin ambil dari Midtrans) benar-benar menanyakan Midtrans: statusnya
     * perlu diambil DAN ada order id untuk ditanyakan. Satu-satunya predikat: bangunHasil memakainya untuk memutuskan memanggil
     * API, dan pencocok memakainya agar hanya baris yang bertanya yang menghitung bukti "Midtrans menjawab" atau "tidak
     * menjawab"; baris yang dibangun dari buku saja tidak membuktikan apa-apa.
     */
    public function akanMenghubungiMidtrans(PembayaranPesanan $pembayaran): bool
    {
        return trim((string) $pembayaran->midtrans_order_id) !== '' && $this->perluObjekTransaksi($pembayaran);
    }

    /**
     * Status transaksi dari API Midtrans untuk buku yang tidak menyimpan id transaksinya atau fraud_status kartu capture.
     * Tiga hasil yang SENGAJA dibedakan:
     *  - objek transaksi: dipakai pembangun;
     *  - null: web TIDAK punya order id untuk ditanyakan, atau Midtrans menjawab 404 (transaksi memang tidak ada). Itu jawaban
     *    pasti, jadi pembangun menjawab "ID transaksi tidak diketahui" atau "fraud status tidak diketahui" (NEEDS_ADMIN) dan
     *    tidak mengarang id maupun status;
     *  - FmsTransaksiMidtransTertunda: Midtrans tidak menjawab (jaringan, batas waktu, 5xx, kunci ditolak, respons tak
     *    terbaca). Dulu semua itu ikut menjadi null, sehingga gangguan sesaat membuat pencocok menulis baris NEEDS_ADMIN yang
     *    tidak dikunjungi lagi, dan "Bangun ulang & kirim" menurunkan baris FAILED_RETRYABLE ke NEEDS_ADMIN. Kini pemanggil yang
     *    memutuskan (lihat kelas pengecualian).
     *
     * @throws FmsTransaksiMidtransTertunda
     */
    private function ambilTransaksiMidtrans(PembayaranPesanan $pembayaran): ?object
    {
        $orderId = trim((string) $pembayaran->midtrans_order_id);

        if ($orderId === '') {
            return null;
        }

        try {
            return app(MidtransPaymentService::class)->fetchStatus($orderId);
        } catch (Throwable $e) {
            Log::warning('FMS: transaksi Midtrans (id atau fraud status) tidak dapat diambil untuk membangun payload; ditunda, bukan disimpulkan.', [
                'pembayaran_id' => $pembayaran->getKey(),
                'exception' => $e::class,
                // Kode numerik (status HTTP atau errno curl) membedakan kunci ditolak dari batas waktu; pesan galatnya tidak dicatat.
                'kode' => (int) $e->getCode(),
            ]);

            throw FmsTransaksiMidtransTertunda::dariGalat($e);
        }
    }

    /** Catat kegagalan hook tanpa data pribadi (lihat docblock kelas). Pelaporan yang ikut gagal tidak boleh melempar. */
    private static function laporkanGagal(Throwable $e, PesanProgram $pesanan, PembayaranPesanan $pembayaran): void
    {
        try {
            Log::error('FMS: baris outbox gagal ditulis; pembayaran tetap tercatat. fms:cocokkan-outbox akan membuat baris yang terlewat.', [
                'order_uuid' => (string) $pesanan->uuid,
                'pembayaran_id' => $pembayaran->getKey(),
                'exception' => $e::class,
                'sqlstate' => $e instanceof QueryException ? ($e->errorInfo[0] ?? null) : null,
            ]);
        } catch (Throwable) {
            // Tidak ada lagi tempat melapor; pencatatan uang tetap harus lanjut.
        }
    }
}
