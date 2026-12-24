<?php

namespace App\Services\Fms;

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\ProgramSchedule;
use App\Services\Payment\MidtransPaymentService;
use App\Services\Payment\TagihanResolver;
use Illuminate\Support\Str;
use JsonException;

/**
 * Membangun payload kontrak FMS v1.2 (POST /participant-payments; v1.2 menambah payment.midtrans.fraudStatus, keputusan CEO
 * #113) dari pesanan dan satu baris buku pembayaran Midtrans, lalu membekukannya sebagai STRING JSON. String itulah yang di-hash, ditandatangani, dikirim, dan dikirim ulang (byte
 * yang sama), jadi ledger yang berubah belakangan (void, refund, pelunasan manual, "anggap lunas") tidak mengubah apa
 * yang sudah dilaporkan.
 *
 * Validasi LOKAL setara aturan FMS: data yang pasti ditolak FMS dengan 422 tanpa `reason` (yang dianggap bug klien dan
 * tidak masuk kotak Pengecualian Finance) dicegat di sini dan menjadi hasil "perlu tindakan admin" (NEEDS_ADMIN) dengan
 * payload NULL, tanpa pernah dikirim. Pesanan berbayar tidak boleh macet karena data pendaftar yang aneh, jadi yang
 * bisa diperbaiki secara otomatis diperbaiki diam-diam (nama dilipat dan dipotong, telepon tak sah dibuang, teks
 * opsional dipotong), dan hanya yang tidak mungkin diperbaiki (nama < 2 karakter, email tak sah, harga tak sah, id
 * tak sah, transaksi Midtrans tak diketahui) yang menunggu admin.
 *
 * Pemetaan field (sumber di web):
 *  - registration.orderId        : pesan_programs.uuid (= order_id Midtrans); registeredAt: created_at (+07:00)
 *  - participant.name            : nama; spasi dilipat, dipotong 150, < 2 karakter = NEEDS_ADMIN (keputusan D5)
 *  - participant.email           : email huruf kecil, <= 200, aturan email FMS (zod 4); gagal = NEEDS_ADMIN
 *  - participant.phone           : no_hp bila lolos pola telepon FMS, selain itu null (dibuang diam-diam)
 *  - participant.institution     : instansi, null bila kosong, dipotong 300
 *  - program.id/title/scheduleId : id_program, judul (relasi withTrashed), program_schedule_id
 *  - program.scheduleStart/End   : tanggal kalender WIB (YYYY-MM-DD) dari start_time/end_time jadwal; KEDUANYA ATAU
 *                                  TIDAK SAMA SEKALI. Dihilangkan (kedua kunci tidak dikirim) bila jadwal self-paced,
 *                                  satu sisi kosong, atau lebih dari 366 hari inklusif (keputusan D14; FMS menganggap
 *                                  rentang itu "tidak ada jadwal" dan tidak memotongnya). Rentang terbalik dikirim
 *                                  apa adanya supaya FMS menjawab PROGRAM_PERIOD_INVALID (data jadwal keliru di web).
 *  - pricing                     : programPrice DITURUNKAN = total_tagihan + discount_amount (pesanan tidak menyimpan
 *                                  harga sebelum diskon dan harga program bisa berubah sesudah pesanan; jumlah ini
 *                                  tidak berubah oleh "anggap lunas" yang menurunkan tagihan dan menaikkan diskon
 *                                  sama besar); totalBill = total_tagihan; promoCode hanya kode promo (bukan referral)
 *  - payment.externalId          : "midtrans:" + midtrans_order_id (kunci alami; juga event_id outbox)
 *  - payment.kind                : jenis dp | penuh; amount = nominal tanpa biaya layanan; serviceFee = admin_fee;
 *                                  grossAmount = amount + serviceFee; method = metode Midtrans (fallback payment_type
 *                                  pesanan, payment_method, lalu "other"); paidAt = dibayar_at ISO +07:00; source = midtrans
 *  - payment.midtrans            : orderId, transactionId, transactionStatus (settlement|capture), fraudStatus. Id dan status
 *                                  dibaca dari buku pembayaran (kolom midtrans_transaction_*); baris lama tanpa kolom itu
 *                                  memakai objek transaksi bila diberikan pemanggil (mis. hasil fetchStatus untuk
 *                                  pencocokan celah), dan status jatuh ke credit_card = capture, selain itu settlement.
 *                                  Id transaksi yang tidak diketahui sama sekali = NEEDS_ADMIN (tidak mengarang id).
 *  - payment.midtrans.fraudStatus: [kontrak v1.2, keputusan #113] fraud_status Midtrans apa adanya (accept|challenge|deny, huruf
 *                                  kecil) dari OBJEK TRANSAKSI (hook webhook, hasil fetchStatus pada pencocokan celah dan
 *                                  "Bangun ulang"); buku pembayaran tidak menyimpannya. Dikirim untuk SEMUA pembayaran bila
 *                                  diketahui; bila tidak diketahui untuk settlement, kuncinya dihilangkan (opsional di FMS,
 *                                  hanya informasi), dan settlement dengan challenge atau deny tetap dikirim apa adanya.
 *                                  FMS hanya menerima transactionStatus capture bila fraudStatus = accept dan tidak
 *                                  menganggap "tanpa kabar" sebagai accept, jadi untuk capture yang fraud status-nya BUKAN
 *                                  accept web TIDAK mengirim dan TIDAK menebak: baris menjadi NEEDS_ADMIN tanpa payload
 *                                  (keputusan CEO 24 Des 2026, K6 Opsi 2; kontrak §7):
 *                                    - tidak diketahui (kosong, bukan teks, atau di luar accept|challenge|deny): alasan lokal
 *                                      FRAUD_STATUS_TIDAK_DIKETAHUI ("Bangun ulang & kirim" mengambil statusnya dari Midtrans);
 *                                    - challenge atau deny: alasan lokal FRAUD_BELUM_ACCEPT, pesannya menyebut fraud_status-nya
 *                                      (untuk deny juga bahwa status lunas di web perlu dikoreksi admin, tidak otomatis).
 *                                  Capture + accept dikirim. Capture dengan challenge atau deny seharusnya tidak pernah
 *                                  tercatat sebagai lunas (MidtransPaymentService::apply hanya membukukan capture berstatus
 *                                  accept), tetapi pembayaran lama yang membukukan capture tanpa fraud_status sebagai accept
 *                                  dapat tertangkap di sini bila Midtrans kemudian menjawab challenge atau deny. Penolakan
 *                                  FMS 422 FRAUD_NOT_ACCEPTED kini hanya jaring pengaman (FmsKlasifikasi tetap memetakannya).
 *
 * Kelas ini membaca relasi lewat loadMissing (eksplisit; lazy loading dilarang di non-produksi) dan tidak menulis apa pun.
 */
final class FmsPayloadBuilder
{
    /** Awalan externalId: "midtrans:<midtrans_order_id>". */
    public const AWALAN_EXTERNAL_ID = 'midtrans:';

    /**
     * Panjang maksimum externalId supaya kunci idempotensi `wp:<externalId>:r<n>` tetap <= 128 karakter:
     * 128 - len("wp:") - len(":r99999").
     */
    public const MAKS_EXTERNAL_ID = 118;

    public const MIN_NAMA = 2;

    public const MAKS_NAMA = 150;

    public const MAKS_EMAIL = 200;

    public const MAKS_JUDUL = 1000;

    public const MAKS_INSTANSI = 300;

    public const MAKS_PROMO = 100;

    public const MAKS_ID_MIDTRANS = 100;

    /** Panjang jadwal terpanjang (hari kalender inklusif) yang dianggap jadwal oleh FMS (kontrak §5.1). */
    public const MAKS_HARI_JADWAL = 366;

    /** Nilai fraud_status Midtrans yang diterima skema FMS v1.2 (payment.midtrans.fraudStatus); selain ini = tidak diketahui. */
    public const FRAUD_STATUS_SAH = ['accept', 'challenge', 'deny'];

    /** Aturan email FMS: regex email bawaan zod 4 (z.email()) yang dipakai FMS, ditambah batas 200 karakter. */
    private const POLA_EMAIL = '/^(?:[A-Za-z0-9_\'+\-]+\.)*[A-Za-z0-9_\'+\-]*[A-Za-z0-9_+\-]@(?:[A-Za-z0-9][A-Za-z0-9\-]*\.)+[A-Za-z]{2,}\z/';

    /** Telepon sah di FMS: 5-30 karakter dari angka, + ( ) - . / dan spasi. */
    private const POLA_TELEPON = '/^[0-9+()\-.\/ ]{5,30}\z/';

    /** payment.method di FMS: 1-40 karakter A-Z a-z 0-9 _ . - */
    private const POLA_METODE = '/^[A-Za-z0-9_.\-]{1,40}\z/';

    private const POLA_EXTERNAL_ID = '/^[A-Za-z0-9_.:\-]{1,'.self::MAKS_EXTERNAL_ID.'}\z/';

    public function __construct(private TagihanResolver $resolver) {}

    /**
     * @param  PesanProgram  $pesanan  pesanan pemilik pembayaran (relasi program, schedule, promoCode dimuat di sini bila belum)
     * @param  PembayaranPesanan  $pembayaran  baris buku pembayaran sumber midtrans, jenis dp atau penuh
     * @param  object|null  $transaksi  objek transaksi Midtrans (transaction_id, transaction_status, fraud_status, payment_type):
     *                                  sumber fraud_status, dan sumber id transaksi untuk baris yang belum menyimpannya; boleh null
     */
    public function bangun(PesanProgram $pesanan, PembayaranPesanan $pembayaran, ?object $transaksi = null): FmsPayloadHasil
    {
        $pesanan->loadMissing(['program', 'schedule', 'promoCode']);

        $orderUuid = strtolower(trim((string) $pesanan->uuid));
        $midtransOrderId = trim((string) $pembayaran->midtrans_order_id);
        $eventId = self::AWALAN_EXTERNAL_ID.($midtransOrderId !== '' ? $midtransOrderId : 'baris-'.$pembayaran->getKey());

        $gagal = static fn (string $alasan, string $pesan): FmsPayloadHasil => FmsPayloadHasil::perluTindakan($eventId, $orderUuid, $alasan, $pesan);

        if (! Str::isUuid($orderUuid)) {
            return $gagal(FmsPayloadHasil::ID_TIDAK_VALID, 'ID pesanan (uuid) bukan UUID yang sah.');
        }

        $kind = match ($pembayaran->jenis) {
            PembayaranPesanan::JENIS_DP => 'dp',
            PembayaranPesanan::JENIS_PENUH => 'penuh',
            default => null,
        };

        if ($kind === null || $pembayaran->sumber !== PembayaranPesanan::SUMBER_MIDTRANS) {
            return $gagal(FmsPayloadHasil::JENIS_TIDAK_DIDUKUNG, 'Hanya pembayaran Midtrans berjenis DP atau Penuh yang dilaporkan ke FMS.');
        }

        if ($midtransOrderId === '' || mb_strlen($midtransOrderId) > self::MAKS_ID_MIDTRANS || preg_match(self::POLA_EXTERNAL_ID, $eventId) !== 1) {
            return $gagal(FmsPayloadHasil::ID_TIDAK_VALID, 'ID transaksi Midtrans pada buku pembayaran kosong, terlalu panjang, atau memuat karakter yang tidak diizinkan FMS.');
        }

        $nama = $this->nama((string) $pesanan->nama);

        if (mb_strlen($nama) < self::MIN_NAMA) {
            return $gagal(FmsPayloadHasil::NAMA_TIDAK_VALID, 'Nama peserta kurang dari 2 karakter. Perbaiki data peserta lalu bangun ulang.');
        }

        $email = self::normalkanEmail((string) $pesanan->email);

        if ($email === null) {
            return $gagal(FmsPayloadHasil::EMAIL_TIDAK_VALID, 'Email peserta tidak memenuhi aturan FMS (format tidak sah atau lebih dari 200 karakter). Perbaiki email peserta lalu bangun ulang.');
        }

        $judul = $this->satuBaris((string) $pesanan->program?->title, self::MAKS_JUDUL);

        if ((int) $pesanan->id_program <= 0 || $judul === '') {
            return $gagal(FmsPayloadHasil::DATA_TIDAK_LENGKAP, 'Program pesanan tidak ditemukan atau tidak berjudul.');
        }

        $totalBill = $pesanan->total_tagihan !== null ? $this->resolver->rupiah($pesanan->total_tagihan) : $pesanan->totalTagihanEfektif();
        $diskon = $this->resolver->rupiah($pesanan->discount_amount ?? 0);
        $hargaProgram = $totalBill + $diskon;
        $amount = $this->resolver->rupiah($pembayaran->nominal);
        $serviceFee = $this->resolver->rupiah($pembayaran->admin_fee ?? 0);

        if ($totalBill <= 0 || $diskon < 0 || $amount <= 0 || $serviceFee < 0 || $hargaProgram - $diskon !== $totalBill) {
            return $gagal(FmsPayloadHasil::HARGA_TIDAK_VALID, 'Angka tagihan pesanan tidak memenuhi aturan FMS (total tagihan, diskon, atau nominal pembayaran tidak sah).');
        }

        $idTransaksi = $this->idTransaksi($pembayaran, $transaksi);

        if ($idTransaksi === null) {
            return $gagal(FmsPayloadHasil::DATA_TIDAK_LENGKAP, 'ID transaksi Midtrans tidak tersimpan pada buku pembayaran. Bangun ulang akan mengambilnya dari Midtrans.');
        }

        $statusTransaksi = $this->statusTransaksi($pembayaran, $transaksi);
        $fraudStatus = $this->fraudStatus($transaksi);

        // K6 Opsi 2: capture hanya sah dilaporkan bila fraud_status = accept. Selain itu ditahan (tanpa payload, tidak pernah
        // dikirim); settlement tidak tersentuh aturan ini.
        if ($statusTransaksi === 'capture' && $fraudStatus !== 'accept') {
            if ($fraudStatus === null) {
                return $gagal(FmsPayloadHasil::FRAUD_STATUS_TIDAK_DIKETAHUI, 'Pembayaran kartu berstatus capture, tetapi fraud_status dari Midtrans tidak diketahui. FMS hanya menerima capture bila fraud_status = accept, jadi web tidak mengarangnya dan tidak mengirim pembayaran ini. Bangun ulang akan mengambil statusnya dari Midtrans.');
            }

            return $gagal(FmsPayloadHasil::FRAUD_BELUM_ACCEPT, self::pesanFraudBelumAccept($fraudStatus));
        }

        $midtrans = [
            'orderId' => $midtransOrderId,
            'transactionId' => $idTransaksi,
            'transactionStatus' => $statusTransaksi,
        ];

        if ($fraudStatus !== null) {
            $midtrans['fraudStatus'] = $fraudStatus;
        }

        $program = [
            'id' => (int) $pesanan->id_program,
            'title' => $judul,
            'scheduleId' => $pesanan->program_schedule_id !== null && (int) $pesanan->program_schedule_id > 0 ? (int) $pesanan->program_schedule_id : null,
        ];

        [$mulai, $selesai] = $this->jadwal($pesanan->schedule);

        if ($mulai !== null && $selesai !== null) {
            $program['scheduleStart'] = $mulai;
            $program['scheduleEnd'] = $selesai;
        }

        $data = [
            'registration' => [
                'orderId' => $orderUuid,
                'registeredAt' => $pesanan->created_at?->copy()->setTimezone(FmsKonfigurasi::ZONA)->format('Y-m-d\TH:i:sP'),
                'participant' => [
                    'name' => $nama,
                    'email' => $email,
                    'phone' => $this->telepon((string) $pesanan->no_hp),
                    'institution' => $this->teksOpsional((string) $pesanan->instansi, self::MAKS_INSTANSI),
                ],
                'program' => $program,
                'pricing' => [
                    'programPrice' => $hargaProgram,
                    'discountAmount' => $diskon,
                    'promoCode' => $this->teksOpsional((string) $pesanan->promoCode?->code, self::MAKS_PROMO),
                    'totalBill' => $totalBill,
                ],
            ],
            'payment' => [
                'externalId' => $eventId,
                'kind' => $kind,
                'amount' => $amount,
                'serviceFee' => $serviceFee,
                'grossAmount' => $amount + $serviceFee,
                'method' => $this->metode($pembayaran, $pesanan, $transaksi),
                'paidAt' => $pembayaran->dibayar_at->copy()->setTimezone(FmsKonfigurasi::ZONA)->format('Y-m-d\TH:i:sP'),
                'source' => 'midtrans',
                'midtrans' => $midtrans,
            ],
        ];

        try {
            // Dua flag ini SAMA dengan klien contoh FMS; bagian dari "satu string beku": jangan diubah tanpa alasan.
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $gagal(FmsPayloadHasil::DATA_TIDAK_LENGKAP, 'Data pesanan tidak dapat dikodekan sebagai JSON (karakter tidak sah).');
        }

        return FmsPayloadHasil::siap($eventId, $orderUuid, $json);
    }

    /**
     * Pesan untuk capture yang fraud_status-nya challenge atau deny (disimpan di fms_outbox.pesan_terakhir, varchar 500).
     * Hanya menyebut fraud_status-nya: tanpa id transaksi, nama, email, atau data pribadi lain. Untuk deny, pesannya juga
     * menegaskan bahwa status lunas pesanan di web perlu dikoreksi admin dan web tidak mengoreksinya otomatis.
     */
    private static function pesanFraudBelumAccept(string $fraudStatus): string
    {
        $awal = 'Pembayaran kartu ini berstatus "capture" dengan fraud_status "'.$fraudStatus.'" di Midtrans, sehingga belum sah untuk diterbitkan invoice (kontrak FMS hanya menerima "accept"). Web menahannya dan tidak mengirim ke FMS.';

        if ($fraudStatus === 'deny') {
            return $awal.' Status lunas di web perlu dikoreksi admin; web tidak mengoreksinya otomatis. Periksa transaksinya di dasbor Midtrans. Bila sudah accept atau settlement, super-admin memilih "Bangun ulang & kirim"; bila tetap deny atau dibatalkan, koreksi status pesanan lalu tandai ditangani manual.';
        }

        return $awal.' Periksa transaksinya di dasbor Midtrans. Bila Midtrans sudah mengubahnya menjadi accept atau settlement, super-admin memilih "Bangun ulang & kirim". Bila tetap deny atau dibatalkan, pembayaran ini tidak sah: koreksi status pesanan di web dan tandai ditangani manual.';
    }

    /**
     * Email dalam bentuk yang diterima FMS: dirapikan (spasi, huruf kecil, karakter kontrol dibuang) dan lolos aturan email
     * FMS (maksimal 200 karakter). Null bila tidak sah. Dipakai juga pengirim email peserta dan form "Perbaiki email
     * peserta", supaya satu aturan menentukan alamat mana yang dianggap sah di seluruh integrasi.
     */
    public static function normalkanEmail(string $email): ?string
    {
        $email = mb_strtolower(trim(str_replace("\0", '', mb_scrub($email))));

        if ($email === '' || mb_strlen($email) > self::MAKS_EMAIL || preg_match(self::POLA_EMAIL, $email) !== 1) {
            return null;
        }

        return $email;
    }

    /** Nama peserta: satu baris, dipotong 150 karakter (aturan FMS memeriksa panjang SEBELUM spasi dilipat, jadi lipat dulu lalu potong). */
    private function nama(string $nama): string
    {
        return $this->satuBaris($nama, self::MAKS_NAMA);
    }

    /** Spasi, tab, dan baris baru berurutan dilipat menjadi satu spasi (sama dengan oneLine di FMS), lalu dipotong. */
    private function satuBaris(string $teks, int $maks): string
    {
        $teks = trim((string) preg_replace('/\s+/u', ' ', $this->bersihkan($teks)));

        return trim(mb_substr($teks, 0, $maks));
    }

    /** Teks opsional bebas bentuk: kosong = null, dipotong (FMS menolak yang melebihi batas, padahal isinya opsional). */
    private function teksOpsional(string $teks, int $maks): ?string
    {
        $teks = trim(mb_substr(trim($this->bersihkan($teks)), 0, $maks));

        return $teks === '' ? null : $teks;
    }

    /** Telepon hanya dikirim bila lolos pola telepon FMS; selain itu dibuang diam-diam (pesanan berbayar tidak digagalkan). */
    private function telepon(string $noHp): ?string
    {
        $noHp = trim($this->bersihkan($noHp));

        return preg_match(self::POLA_TELEPON, $noHp) === 1 ? $noHp : null;
    }

    /** Karakter UTF-8 rusak diganti dan NUL dibuang (FMS menolak NUL dan JSON tidak boleh memuat UTF-8 tidak sah). */
    private function bersihkan(string $teks): string
    {
        return str_replace("\0", '', mb_scrub($teks));
    }

    /**
     * Metode pembayaran: metode buku (payment_type Midtrans, dipotong 30) bila sah; selain itu payment_type objek
     * transaksi, payment_type pesanan (kecuali penanda free/manual), payment_method pesanan (kunci kanal), lalu "other".
     */
    private function metode(PembayaranPesanan $pembayaran, PesanProgram $pesanan, ?object $transaksi): string
    {
        foreach ([
            $pembayaran->metode,
            $transaksi?->payment_type ?? null,
            MidtransPaymentService::tanpaMidtrans($pesanan) ? null : $pesanan->payment_type,
            $pesanan->payment_method,
        ] as $calon) {
            $calon = trim((string) $calon);

            if (preg_match(self::POLA_METODE, $calon) === 1) {
                return $calon;
            }
        }

        return 'other';
    }

    /** ID transaksi Midtrans: dari buku pembayaran, atau dari objek transaksi untuk baris lama. Null bila tidak diketahui. */
    private function idTransaksi(PembayaranPesanan $pembayaran, ?object $transaksi): ?string
    {
        foreach ([$pembayaran->midtrans_transaction_id, $transaksi?->transaction_id ?? null] as $calon) {
            $calon = trim($this->bersihkan((string) $calon));

            if ($calon !== '' && mb_strlen($calon) <= self::MAKS_ID_MIDTRANS) {
                return $calon;
            }
        }

        return null;
    }

    /** settlement atau capture: dari buku, lalu dari objek transaksi, lalu tebakan menurut metode (kartu kredit = capture). */
    private function statusTransaksi(PembayaranPesanan $pembayaran, ?object $transaksi): string
    {
        foreach ([$pembayaran->midtrans_transaction_status, $transaksi?->transaction_status ?? null] as $calon) {
            $calon = strtolower(trim((string) $calon));

            if (in_array($calon, ['settlement', 'capture'], true)) {
                return $calon;
            }
        }

        return $pembayaran->metode === 'credit_card' ? 'capture' : 'settlement';
    }

    /**
     * Status transaksi menurut BUKU saja (tanpa objek transaksi): status yang tersimpan, selain itu tebakan menurut metode
     * (kartu kredit = capture). Dipakai FmsOutboxService untuk memutuskan apakah baris perlu objek transaksi dari Midtrans.
     */
    public static function statusDariBuku(PembayaranPesanan $pembayaran): string
    {
        $tersimpan = strtolower(trim((string) $pembayaran->midtrans_transaction_status));

        if (in_array($tersimpan, ['settlement', 'capture'], true)) {
            return $tersimpan;
        }

        return $pembayaran->metode === 'credit_card' ? 'capture' : 'settlement';
    }

    /**
     * fraud_status Midtrans dari objek transaksi, dinormalkan (huruf kecil, tanpa spasi): accept, challenge, atau deny.
     * Null bila objek tidak ada, field kosong atau bukan teks, atau nilainya di luar tiga itu: tidak pernah ditebak.
     */
    private function fraudStatus(?object $transaksi): ?string
    {
        $nilai = $transaksi->fraud_status ?? null;

        if (! is_string($nilai)) {
            return null;
        }

        $nilai = strtolower(trim($nilai));

        return in_array($nilai, self::FRAUD_STATUS_SAH, true) ? $nilai : null;
    }

    /**
     * Tanggal kalender WIB (Y-m-d) mulai dan selesai jadwal, atau [null, null] bila jadwal tidak boleh dikirim: tidak ada,
     * satu sisi kosong, self-paced (ProgramSchedule::isSelfPaced), atau lebih dari 366 hari inklusif. Tanggal diturunkan
     * dengan menggeser waktu ke zona Asia/Jakarta, bukan memotong string UTC: salah zona = salah satu hari pengakuan
     * pendapatan di FMS.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function jadwal(?ProgramSchedule $jadwal): array
    {
        if ($jadwal === null || $jadwal->start_time === null || $jadwal->end_time === null || $jadwal->isSelfPaced()) {
            return [null, null];
        }

        $mulai = $jadwal->start_time->copy()->setTimezone(FmsKonfigurasi::ZONA)->startOfDay();
        $selesai = $jadwal->end_time->copy()->setTimezone(FmsKonfigurasi::ZONA)->startOfDay();

        if ($selesai->greaterThanOrEqualTo($mulai) && $mulai->diffInDays($selesai) + 1 > self::MAKS_HARI_JADWAL) {
            return [null, null];
        }

        return [$mulai->format('Y-m-d'), $selesai->format('Y-m-d')];
    }
}
