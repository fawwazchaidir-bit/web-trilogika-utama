<?php

namespace App\Services\Fms;

use App\Models\FmsOutbox;
use App\Models\FmsOutboxPercobaan;
use App\Models\PesanProgram;
use App\Models\User;
use App\Support\AuditLog;
use App\Support\EmailSamar;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Tindakan manusia (admin web) pada baris sinkron FMS: dipanggil controller tipis dari tombol di panel detail pesanan dan di
 * halaman "Sinkron FMS". Satu tempat untuk wewenang, aturan keadaan baris, penulisan, dan Activity Log, supaya tombol di
 * mana pun berperilaku sama dan penulisannya tidak tersebar di controller.
 *
 * WEWENANG (keputusan D2, default yang dipakai, perlu persetujuan pemilik):
 *  - Kirim ulang dan Kirim ulang email : admin dan super-admin (aman: kunci baru, hasilnya idempoten di FMS).
 *  - Bangun ulang & kirim, Tandai ditangani manual, Perbaiki email peserta : super-admin saja.
 * Peran diperiksa DI SINI (bukan hanya di route dan Form Request): layanan ini juga dapat dipanggil dari tempat lain.
 *
 * Tidak ada tindakan di sini yang mengubah uang. "Perbaiki email peserta" hanya menulis pesan_programs.email (kolom isian
 * pendaftaran, bukan kolom ringkasan pembayaran). Tidak ada yang memanggil FMS: Kirim ulang hanya menyiapkan baris (kunci
 * baru, PENDING) dan pengirim terjadwal yang mengirimnya, sama dengan FmsKirimUlang.
 *
 * Setiap tindakan yang berhasil menulis satu baris Activity Log (event terdaftar di ActivityLogController::EVENTS dan
 * EVENT_LABEL) dan satu baris riwayat percobaan bertipe ULANG, tanpa data pribadi di riwayat. Satu-satunya data yang
 * menyerupai alamat email di Activity Log adalah bentuk tersamar (EmailSamar) dari "Perbaiki email peserta" dan dari alasan
 * yang diketik admin pada "Tandai ditangani manual" (keputusan pemilik R-3).
 */
final class FmsPenanganan
{
    public const EVENT_KIRIM_ULANG = 'fms_kirim_ulang';

    public const EVENT_PAYLOAD_DIBANGUN_ULANG = 'fms_payload_dibangun_ulang';

    public const EVENT_DITANDAI_SELESAI = 'fms_ditandai_selesai';

    public const EVENT_EMAIL_DIKIRIM_ULANG = 'fms_email_dikirim_ulang';

    public const EVENT_EMAIL_PESERTA_DIPERBAIKI = 'fms_email_peserta_diperbaiki';

    public const EVENTS = [
        self::EVENT_KIRIM_ULANG,
        self::EVENT_PAYLOAD_DIBANGUN_ULANG,
        self::EVENT_DITANDAI_SELESAI,
        self::EVENT_EMAIL_DIKIRIM_ULANG,
        self::EVENT_EMAIL_PESERTA_DIPERBAIKI,
    ];

    /** Panjang alasan "Tandai ditangani manual" (karakter, setelah dirapikan). */
    public const MIN_ALASAN = 5;

    public const MAKS_ALASAN = 500;

    public function __construct(
        private FmsKonfigurasi $konfigurasi,
        private FmsKirimUlang $kirimUlang,
        private FmsOutboxPenulis $penulis,
        private FmsPraCek $praCek,
    ) {}

    // ------------------------------------------------------------------------------------------------------------------
    // Wewenang per tindakan (dipakai juga tampilan untuk menyembunyikan tombol; server tetap memeriksa sendiri)
    // ------------------------------------------------------------------------------------------------------------------

    public static function bolehKirimUlang(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(['admin', 'super-admin']);
    }

    public static function bolehKirimUlangEmail(?User $user): bool
    {
        return self::bolehKirimUlang($user);
    }

    public static function bolehBangunUlang(?User $user): bool
    {
        return $user !== null && $user->hasRole('super-admin');
    }

    public static function bolehTandaiSelesai(?User $user): bool
    {
        return self::bolehBangunUlang($user);
    }

    public static function bolehPerbaikiEmail(?User $user): bool
    {
        return self::bolehBangunUlang($user);
    }

    // ------------------------------------------------------------------------------------------------------------------
    // Tindakan
    // ------------------------------------------------------------------------------------------------------------------

    /**
     * "Kirim ulang": kunci idempotensi baru (wp:<externalId>:r<n>), badan beku yang SAMA, status PENDING. Hanya untuk baris
     * yang payload-nya sudah terbentuk; baris tanpa payload (data pesanan tidak lolos validasi) harus dibangun ulang dulu,
     * yaitu tindakan super-admin.
     *
     * @throws FmsPenangananDitolak
     */
    public function kirimUlang(FmsOutbox $baris, ?User $oleh): FmsOutbox
    {
        if (! self::bolehKirimUlang($oleh)) {
            throw FmsPenangananDitolak::tanpaWewenang('Kirim ulang');
        }

        if ($baris->payload === null) {
            if (FmsAlasan::ditentukanMidtrans($baris->alasan)) {
                throw new FmsPenangananDitolak('Data pengiriman untuk baris ini tidak dibentuk karena status kartu di Midtrans belum "accept".'.FmsKirimUlang::AKHIRAN_KEPUTUSAN_MIDTRANS.' Pemulihannya lewat "Bangun ulang & kirim" (super-admin).');
            }

            throw new FmsPenangananDitolak('Data pengiriman untuk baris ini belum terbentuk karena data pesanan belum lolos pemeriksaan. Super-admin perlu memperbaiki datanya lalu memakai "Bangun ulang & kirim".');
        }

        return $this->jalankanKirimUlang($baris, $oleh, false, self::EVENT_KIRIM_ULANG);
    }

    /**
     * "Bangun ulang & kirim": payload dibangun ulang dari data pesanan dan buku saat ini (setelah email, jadwal, atau
     * harga diperbaiki), lalu dikirim dengan kunci baru. Bila data masih tidak sah, baris tetap NEEDS_ADMIN dengan alasan
     * terbaru dan tidak ada kunci yang terbuang.
     *
     * @throws FmsPenangananDitolak
     */
    public function bangunUlangDanKirim(FmsOutbox $baris, ?User $oleh): FmsOutbox
    {
        if (! self::bolehBangunUlang($oleh)) {
            throw FmsPenangananDitolak::tanpaWewenang('Bangun ulang');
        }

        return $this->jalankanKirimUlang($baris, $oleh, true, self::EVENT_PAYLOAD_DIBANGUN_ULANG);
    }

    /**
     * "Kirim ulang email": email invoice/kwitansi diantrekan lagi (status_email PENDING, percobaan dari nol) dan dikirim
     * fms:kirim-email pada putaran berikutnya. Bila email sudah pernah terkirim, $konfirmasi (centang di form) wajib: email
     * ganda ke peserta harus keputusan sadar. email_sent_at dihapus di sini (penjaga email ganda pengirim); waktu kirim
     * sebelumnya tersimpan di Activity Log.
     *
     * @throws FmsPenangananDitolak
     */
    public function kirimUlangEmail(FmsOutbox $baris, ?User $oleh, bool $konfirmasi = false): FmsOutbox
    {
        if (! self::bolehKirimUlangEmail($oleh)) {
            throw FmsPenangananDitolak::tanpaWewenang('Kirim ulang email');
        }

        if (! $this->konfigurasi->emailDiaktifkan()) {
            throw new FmsPenangananDitolak('Pengiriman email ke peserta belum dinyalakan (FMS_EMAIL_ENABLED=false), jadi email tidak akan terkirim. Nyalakan setelah uji staging lulus.');
        }

        $hasil = DB::transaction(function () use ($baris, $oleh, $konfirmasi) {
            $kunci = FmsOutbox::query()->whereKey($baris->getKey())->lockForUpdate()->first();

            if ($kunci === null) {
                throw new FmsPenangananDitolak('Baris sinkron FMS tidak ditemukan.', 'fms', 404);
            }

            if ($kunci->status_sinkron !== FmsOutbox::SENT) {
                throw new FmsPenangananDitolak('Email hanya dapat dikirim setelah invoice tercatat di FMS (status sinkron "Terkirim").');
            }

            if ($kunci->status_email === FmsOutbox::SENDING) {
                throw new FmsPenangananDitolak('Email sedang dalam proses pengiriman. Tunggu beberapa menit lalu periksa hasilnya.');
            }

            $alasanLewati = $this->praCek->alasanTidakDikirim($kunci);

            if ($alasanLewati !== null) {
                throw new FmsPenangananDitolak('Email tidak dapat dikirim ulang: '.FmsAlasan::pesan($alasanLewati));
            }

            $pernahTerkirim = $kunci->email_sent_at;

            if ($pernahTerkirim !== null && ! $konfirmasi) {
                throw new FmsPenangananDitolak('Email sudah pernah terkirim pada '.$pernahTerkirim->copy()->setTimezone(FmsKonfigurasi::ZONA)->translatedFormat('d M Y H:i').' WIB. Centang konfirmasi bila yakin ingin mengirimnya sekali lagi.', 'konfirmasi');
            }

            $berhasil = $this->penulis->ubahBila($kunci->getKey(), ['status_sinkron' => FmsOutbox::SENT, 'status_email' => $kunci->status_email], [
                'status_email' => FmsOutbox::PENDING,
                'email_next_attempt_at' => Carbon::now(),
                'email_locked_until' => null,
                'email_percobaan' => 0,
                'email_sent_at' => null,
                'email_pesan_terakhir' => null,
            ]);

            if (! $berhasil) {
                throw new FmsPenangananDitolak('Keadaan baris berubah saat diproses. Muat ulang halaman lalu coba lagi.');
            }

            $this->penulis->catatRiwayat($kunci, FmsOutboxPercobaan::TIPE_ULANG, null, $pernahTerkirim !== null ? 'Kirim ulang email diminta admin (email sebelumnya sudah terkirim)' : 'Kirim ulang email diminta admin', $oleh?->getKey());

            AuditLog::record(self::EVENT_EMAIL_DIKIRIM_ULANG, $kunci, [
                'order_uuid' => (string) $kunci->order_uuid,
                'event_id' => (string) $kunci->event_id,
                'status_email_sebelumnya' => $kunci->status_email,
                'email_pernah_terkirim_pada' => $pernahTerkirim?->toIso8601String(),
            ], 'admin', $oleh);

            return $kunci->getKey();
        });

        return FmsOutbox::query()->findOrFail($hasil);
    }

    /**
     * "Tandai ditangani manual": admin menyatakan baris yang macet sudah diselesaikan di luar jalur otomatis (mis. Finance
     * mencatatnya manual di FMS). Alasan wajib. Sinkron NEEDS_ADMIN atau FAILED_RETRYABLE menjadi DISMISSED (final, keluar
     * dari daftar kerja). Email yang macet (NEEDS_ADMIN pada baris yang sudah SENT) menjadi DILEWATI. Tidak ada uang atau
     * invoice di FMS yang berubah.
     *
     * @throws FmsPenangananDitolak
     */
    public function tandaiSelesai(FmsOutbox $baris, ?User $oleh, string $alasan): FmsOutbox
    {
        if (! self::bolehTandaiSelesai($oleh)) {
            throw FmsPenangananDitolak::tanpaWewenang('Tandai ditangani manual');
        }

        $alasan = trim((string) preg_replace('/\s+/u', ' ', $alasan));

        if (mb_strlen($alasan) < self::MIN_ALASAN) {
            throw new FmsPenangananDitolak('Alasan wajib diisi (minimal '.self::MIN_ALASAN.' karakter).', 'alasan');
        }

        if (mb_strlen($alasan) > self::MAKS_ALASAN) {
            throw new FmsPenangananDitolak('Alasan maksimal '.self::MAKS_ALASAN.' karakter.', 'alasan');
        }

        $hasil = self::tanpaSqlDanBind(fn () => DB::transaction(function () use ($baris, $oleh, $alasan) {
            $kunci = FmsOutbox::query()->whereKey($baris->getKey())->lockForUpdate()->first();

            if ($kunci === null) {
                throw new FmsPenangananDitolak('Baris sinkron FMS tidak ditemukan.', 'fms', 404);
            }

            $sekarang = Carbon::now();
            $tahap = null;

            if (in_array($kunci->status_sinkron, [FmsOutbox::NEEDS_ADMIN, FmsOutbox::FAILED_RETRYABLE], true)) {
                $tahap = 'sinkron';
                $berhasil = $this->penulis->ubahBila($kunci->getKey(), ['status_sinkron' => $kunci->status_sinkron], [
                    'status_sinkron' => FmsOutbox::DISMISSED,
                    'next_attempt_at' => null,
                    'locked_until' => null,
                    'diselesaikan_oleh' => $oleh?->getKey(),
                    'diselesaikan_at' => $sekarang,
                    'catatan_penanganan' => $alasan,
                ]);
            } elseif ($kunci->status_sinkron === FmsOutbox::SENT && $kunci->status_email === FmsOutbox::NEEDS_ADMIN) {
                $tahap = 'email';
                $berhasil = $this->penulis->ubahBila($kunci->getKey(), ['status_sinkron' => FmsOutbox::SENT, 'status_email' => FmsOutbox::NEEDS_ADMIN], [
                    'status_email' => FmsOutbox::EMAIL_DILEWATI,
                    'email_next_attempt_at' => null,
                    'email_locked_until' => null,
                    'email_pesan_terakhir' => 'Ditandai ditangani manual oleh admin; email otomatis tidak dikirim.',
                    'diselesaikan_oleh' => $oleh?->getKey(),
                    'diselesaikan_at' => $sekarang,
                    'catatan_penanganan' => $alasan,
                ]);
            } else {
                throw new FmsPenangananDitolak('Baris ini tidak dapat ditandai ditangani manual pada statusnya sekarang ('.$kunci->status_sinkron.').');
            }

            if (! $berhasil) {
                throw new FmsPenangananDitolak('Keadaan baris berubah saat diproses. Muat ulang halaman lalu coba lagi.');
            }

            $this->penulis->catatRiwayat($kunci, FmsOutboxPercobaan::TIPE_ULANG, null, 'Ditandai ditangani manual ('.$tahap.')', $oleh?->getKey());

            AuditLog::record(self::EVENT_DITANDAI_SELESAI, $kunci, [
                'order_uuid' => (string) $kunci->order_uuid,
                'event_id' => (string) $kunci->event_id,
                'tahap' => $tahap,
                'status_sinkron_sebelumnya' => $kunci->status_sinkron,
                'status_email_sebelumnya' => $kunci->status_email,
                'alasan_sistem' => $kunci->alasan,
                // Alasan diketik admin dan bisa memuat email peserta: di Activity Log alamatnya tersamar (R-3). Teks asli
                // tetap ada di catatan_penanganan pada baris outbox.
                'alasan' => EmailSamar::samarkanDalamTeks($alasan),
            ], 'admin', $oleh);

            return $kunci->getKey();
        }));

        return FmsOutbox::query()->findOrFail($hasil);
    }

    /**
     * "Perbaiki email peserta": satu-satunya jalan mengubah email sebuah pesanan dari panel (tanpa ini, perbaikan hanya
     * lewat database). Mengubah pesan_programs.email saja; akun alumni atau LMS yang sudah dibuat dari pesanan itu TIDAK
     * ikut berubah. Email diperiksa dengan aturan yang sama dengan payload FMS (FmsPayloadBuilder::normalkanEmail) dan
     * disimpan dalam bentuk ternormalisasi (huruf kecil). Tidak menjalankan apa pun sesudahnya: admin lalu memilih
     * "Bangun ulang & kirim" (sinkron macet karena email) atau "Kirim ulang email" (email macet).
     *
     * Activity Log TIDAK menyimpan alamat utuh (keputusan pemilik R-3): email_lama dan email_baru dicatat tersamar lewat
     * EmailSamar (huruf pertama, tiga bintang, domain; alamat yang tidak sah menjadi "-"). `email_diubah` menegaskan bahwa
     * nilainya memang berganti, karena dua alamat berbeda bisa tersamar menjadi bentuk yang sama. Alamat
     * utuh hanya ada di pesan_programs.email (yang memang datanya) dan di payload beku outbox yang dipangkas `fms:prune`;
     * tidak ada di riwayat percobaan, pesan sukses, pesan penolakan, maupun laravel.log. Itu berlaku juga bila penulisannya GAGAL
     * (deadlock, lock wait timeout, koneksi putus): pesan QueryException membawa SQL dengan nilai bind terisi, jadi galatnya
     * dilempar ulang tanpa SQL dan nilai bind (lihat tanpaSqlDanBind; juga untuk payload di Kirim ulang dan Bangun ulang, dan
     * untuk alasan ketikan admin di Tandai ditangani manual).
     *
     * @throws FmsPenangananDitolak
     */
    public function perbaikiEmail(FmsOutbox $baris, ?User $oleh, string $emailBaru): PesanProgram
    {
        if (! self::bolehPerbaikiEmail($oleh)) {
            throw FmsPenangananDitolak::tanpaWewenang('Perbaiki email peserta');
        }

        $email = FmsPayloadBuilder::normalkanEmail($emailBaru);

        if ($email === null) {
            throw new FmsPenangananDitolak('Email tidak sah. Tulis alamat email lengkap (mis. nama@contoh.com), maksimal '.FmsPayloadBuilder::MAKS_EMAIL.' karakter.', 'email');
        }

        return self::tanpaSqlDanBind(fn () => DB::transaction(function () use ($baris, $oleh, $email) {
            $pesanan = PesanProgram::withTrashed()->whereKey($baris->pesan_program_id)->lockForUpdate()->first();

            if ($pesanan === null) {
                throw new FmsPenangananDitolak('Pesanan tidak ditemukan.', 'fms', 404);
            }

            if ($pesanan->trashed()) {
                throw new FmsPenangananDitolak('Pesanan ini sudah dihapus; emailnya tidak dapat diperbaiki.');
            }

            $lama = trim((string) $pesanan->email);

            if (FmsPayloadBuilder::normalkanEmail($lama) === $email && $lama === $email) {
                throw new FmsPenangananDitolak('Email baru sama dengan email pesanan saat ini.', 'email');
            }

            $pesanan->forceFill(['email' => $email])->save();

            $this->penulis->catatRiwayat($baris, FmsOutboxPercobaan::TIPE_ULANG, null, 'Email peserta pada pesanan diperbaiki', $oleh?->getKey());

            AuditLog::record(self::EVENT_EMAIL_PESERTA_DIPERBAIKI, $pesanan, [
                'order_uuid' => (string) $pesanan->uuid,
                'outbox_id' => $baris->getKey(),
                'email_lama' => EmailSamar::samarkan($lama),
                'email_baru' => EmailSamar::samarkan($email),
                // Selalu true: alamat yang sama persis sudah ditolak di atas. Bendera ini ada karena bentuk tersamar tidak
                // dapat dipakai untuk membuktikan perubahan (b***@contoh.com bisa berubah menjadi b***@contoh.com).
                'email_diubah' => true,
            ], 'admin', $oleh);

            return $pesanan;
        }));
    }

    /**
     * Langkah berikutnya yang masuk akal setelah email diperbaiki, untuk pesan sukses: bangun ulang (data sinkron belum
     * terbentuk karena email), atau kirim ulang email (email macet), atau null bila tidak ada yang perlu dilanjutkan.
     */
    public static function langkahSetelahPerbaikiEmail(FmsOutbox $baris): ?string
    {
        // Baris yang ditahan karena status Midtrans (FRAUD_*) tidak tertahan oleh email: tidak ada langkah email yang disarankan.
        if ($baris->status_sinkron === FmsOutbox::NEEDS_ADMIN && ! FmsAlasan::ditentukanMidtrans($baris->alasan) && ($baris->payload === null || $baris->alasan === FmsPayloadHasil::EMAIL_TIDAK_VALID)) {
            return 'Langkah berikutnya: pilih "Bangun ulang & kirim" agar pembayaran ini dilaporkan ke FMS dengan email yang benar.';
        }

        if ($baris->status_sinkron === FmsOutbox::SENT && in_array($baris->status_email, [FmsOutbox::NEEDS_ADMIN, FmsOutbox::FAILED_RETRYABLE, FmsOutbox::EMAIL_DILEWATI], true)) {
            return 'Langkah berikutnya: pilih "Kirim ulang email" agar invoice dikirim ke alamat yang benar.';
        }

        return null;
    }

    /**
     * @throws FmsPenangananDitolak
     */
    private function jalankanKirimUlang(FmsOutbox $baris, ?User $oleh, bool $bangunUlang, string $event): FmsOutbox
    {
        $statusSebelumnya = $baris->status_sinkron;
        $alasanSebelumnya = $baris->alasan;

        try {
            $hasil = self::tanpaSqlDanBind(fn () => $this->kirimUlang->kirimUlang($baris, $oleh, $bangunUlang));
        } catch (FmsKirimUlangDitolak $e) {
            throw new FmsPenangananDitolak($e->getMessage());
        }

        AuditLog::record($event, $hasil, [
            'order_uuid' => (string) $hasil->order_uuid,
            'event_id' => (string) $hasil->event_id,
            'resend_seq' => $hasil->resend_seq,
            'idempotency_key' => $hasil->idempotency_key,
            'status_sinkron_sebelumnya' => $statusSebelumnya,
            'alasan_sebelumnya' => $alasanSebelumnya,
            'dibangun_ulang' => $bangunUlang,
        ], 'admin', $oleh);

        return $hasil;
    }

    /**
     * Jalankan penulisan database aksi admin yang memuat data pribadi: alamat email baru ("Perbaiki email peserta"), payload beku
     * (nama, email, telepon peserta; "Kirim ulang" dan "Bangun ulang & kirim"), dan alasan ketikan admin ("Tandai ditangani
     * manual", yang bisa memuat email). Pesan QueryException (deadlock, lock wait timeout, koneksi putus) membawa SQL lengkap
     * berikut NILAI BIND terisi, dan penangan galat Laravel menulisnya ke storage/logs/laravel.log. DeadlockException (deadlock
     * di dalam transaksi bersarang) dan LostConnectionException menyalin pesan yang sama. Karena itu yang dilempar ulang adalah
     * galat baru yang hanya memuat jenis pengecualian dan SQLSTATE, tanpa pengecualian sebelumnya (jejaknya ikut mencetak pesan
     * aslinya). Transaksi sudah dibatalkan saat galat ini sampai, dan jalur galatnya tetap sama (HTTP 500 lewat penangan
     * Laravel); galat bisnis (FmsPenangananDitolak) tidak tersentuh.
     *
     * @template T
     *
     * @param  Closure(): T  $tulis
     * @return T
     */
    private static function tanpaSqlDanBind(Closure $tulis): mixed
    {
        try {
            return $tulis();
        } catch (QueryException|DeadlockException|LostConnectionException $e) {
            throw new RuntimeException('FMS: penulisan database gagal pada aksi admin ('.class_basename($e).self::sqlState($e).').');
        }
    }

    /** ", SQLSTATE xxxxx" dari pengecualian driver di rantai $e, atau kosong. Hanya kodenya; teks dari server tidak dipakai (bisa memuat nilai data). */
    private static function sqlState(Throwable $e): string
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof PDOException && is_array($x->errorInfo) && is_string($x->errorInfo[0] ?? null) && preg_match('/^[0-9A-Z]{5}$/', $x->errorInfo[0]) === 1) {
                return ', SQLSTATE '.$x->errorInfo[0];
            }
        }

        return '';
    }
}
