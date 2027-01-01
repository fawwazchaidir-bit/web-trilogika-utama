<?php

namespace App\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Satu-satunya pintu pencatatan log aktivitas dari kode aplikasi.
 *
 * Semua controller/listener memanggil AuditLog::record(), bukan activity() langsung, supaya:
 *  - kunci sensitif (password, token, API key, ...) SELALU dibuang sebelum disimpan;
 *  - IP dan user agent selalu terisi dengan cara yang sama;
 *  - log yang dibuat otomatis oleh trait di model (AuditsChanges) ikut melewati masking yang sama;
 *  - kegagalan MENULIS log tidak pernah menggagalkan aksi bisnis (lihat tahanGagal()).
 */
final class AuditLog
{
    /**
     * Nama kunci yang tidak boleh masuk log atau tampil di halaman log (tanpa membedakan huruf besar/kecil, di seluruh
     * kedalaman array): rahasia/kredensial, serta data pribadi pendaftar (alamat, no. HP, NIK/KTP).
     *
     * Singkatan pendek (nik, hp, dsn, salt, otp) hanya cocok sebagai kata utuh supaya tidak ikut menyamarkan kunci
     * yang sah seperti "unik", "teknik", atau "php". "email" sengaja TIDAK termasuk: log login memerlukannya.
     */
    public const SENSITIVE_KEY_PATTERN = '/(password|passwd|secret|token|api[_-]?key|server[_-]?key|client[_-]?key|credential'
        .'|alamat|domisili|lahir|telepon|telp|phone|whatsapp|no[_-]?hp|nomor[_-]?hp|ktp'
        .'|signature|authorization|bearer|cookie|session|private|cvv|card[_-]?number'
        .'|midtrans[_-]?(response|payload|notification)'
        .'|(?<![a-z])(?:nik|hp|dsn|salt|otp)(?![a-z]))/i';

    /**
     * Daftar putih kunci Setting yang NILAInya boleh dicatat di log. Kunci lain tetap tercatat (siapa mengubah apa,
     * kapan), tetapi nilainya diganti HIDDEN.
     *
     * Sengaja daftar putih, bukan pola kata sensitif: nilai Setting berupa teks bebas dan nama kuncinya bebas pula
     * ("kunci_rahasia_bayar", "sandi_smtp" lolos dari pola berbahasa Inggris). Kunci baru dianggap rahasia sampai
     * seseorang mendaftarkannya di sini dengan sengaja, setelah memastikan nilainya bukan rahasia atau data pribadi.
     * Pencocokan persis (huruf besar/kecil dibedakan): salah ketik gagal ke sisi aman, yaitu disembunyikan.
     */
    public const LOGGABLE_SETTING_KEYS = [
        'sertifikat_pejabat_nama',
        'sertifikat_pejabat_instansi',
        'referral_cashback_percentage',
        'fitur_surat_aktif',
    ];

    /** Pengganti nilai yang disamarkan. */
    public const HIDDEN = '[disembunyikan]';

    /**
     * Catat satu aksi. TIDAK PERNAH melempar: bila log gagal ditulis (tabel hilang, database menolak INSERT, hook gagal,
     * config rusak), exception dilaporkan lewat report() dan hasilnya null, sedangkan aksi bisnis yang memanggilnya
     * jalan terus. Alasannya: aksi sudah terjadi (password sudah berganti, sertifikat sudah terbit) ketika log ditulis,
     * jadi admin yang menerima error 500 akan mengulang aksi yang sebenarnya sudah berhasil. Satu pengecualian: kegagalan
     * yang berarti server sudah membatalkan atau memutus transaksi bisnis yang membungkusnya (deadlock, koneksi putus)
     * dilempar ulang, lihat mematikanTransaksi().
     *
     * @param  string  $event  mis. 'role_diubah', 'login', 'reset_password_lms'
     * @param  Model|null  $subject  objek yang terkena aksi (opsional)
     * @param  array<string, mixed>  $properties  data tambahan; kunci sensitif dibuang otomatis
     * @param  string  $log  jenis log: 'admin' (aksi sensitif), 'auth' (otentikasi), 'data' (perubahan data)
     * @param  Authenticatable|null  $causer  pelaku; bawaannya user yang sedang login
     */
    public static function record(string $event, ?Model $subject = null, array $properties = [], string $log = 'admin', ?Authenticatable $causer = null): ?Activity
    {
        return self::tahanGagal(function () use ($event, $subject, $properties, $log, $causer) {
            $logger = activity($log)
                ->event($event)
                ->withProperties(self::sanitize($properties))
                ->tap(fn (Activity $activity) => self::stamp($activity));

            if ($causer instanceof Model) {
                $logger->causedBy($causer);
            }

            if ($subject) {
                $logger->performedOn($subject);
            }

            return $logger->log($event);
        }, "event {$event}");
    }

    /**
     * Jalankan penulisan/pembacaan log tanpa pernah melempar ke pemanggil. Kegagalan DILAPORKAN (report() + satu baris
     * peringatan yang mudah dicari di log aplikasi), bukan ditelan diam-diam, lalu hasilnya null.
     *
     * Dipakai di setiap jalur yang menyentuh log dari alur bisnis: record(), ActivityLoggerAman (log otomatis model,
     * yang jalan di dalam save() dan sering di dalam DB::transaction milik aksi bisnis), dan listener otentikasi.
     * Exception ditangkap di titik panggilnya sehingga transaksi bisnis yang membungkusnya tidak ikut dibatalkan:
     * yang gagal hanya satu statement INSERT log, bukan transaksi. Pengecualiannya kegagalan yang MEMANG mematikan
     * transaksi (deadlock, koneksi putus): itu dilempar ulang supaya Laravel membatalkannya dengan bersih.
     *
     * @template T
     *
     * @param  callable(): T  $kerjakan
     * @return T|null
     */
    public static function tahanGagal(callable $kerjakan, string $konteks = '')
    {
        try {
            return $kerjakan();
        } catch (Throwable $e) {
            if (self::mematikanTransaksi($e)) {
                throw $e;
            }

            self::laporkan($e, $konteks);

            return null;
        }
    }

    /**
     * Apakah kegagalan ini berarti SERVER sudah membatalkan atau memutus transaksi bisnis yang sedang terbuka?
     *
     * Menelan kegagalan log aman selama yang gagal hanya satu statement. Pada deadlock InnoDB (SQLSTATE 40001, MySQL 1213)
     * server membatalkan SELURUH transaksi korban, dan pada koneksi putus transaksinya hilang bersama koneksinya. Bila
     * itu ditelan, Laravel masih mengira transaksi hidup (level > 0) sementara statement berikutnya berjalan satu per
     * satu tanpa transaksi: sebagian tersimpan, sebagian hilang, lalu commit gagal ("There is no active transaction").
     * Dilempar ulang, Laravel membatalkan transaksinya dengan bersih dan, di tingkat terluar, mengulangnya sesuai
     * argumen $attempts DB::transaction().
     *
     * Lock wait timeout (1205) sengaja tidak termasuk: dengan bawaan MySQL/MariaDB (innodb_rollback_on_timeout=OFF) server
     * hanya membatalkan statement itu dan transaksinya hidup, jadi ditelan seperti kegagalan log lainnya. Di luar
     * transaksi (level 0) tidak ada yang bisa mati, jadi semuanya ditelan. Hanya exception database yang diperiksa:
     * pesan "went away" dari pustaka lain (mis. cache) bukan tanda transaksi mati.
     */
    public static function mematikanTransaksi(Throwable $e): bool
    {
        try {
            if (DB::transactionLevel() < 1) {
                return false;
            }
        } catch (Throwable) {
            // Penentuan ini tidak boleh ikut melempar: tanpa kepastian, perlakukan sebagai kegagalan log biasa.
            return false;
        }

        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if (($x instanceof QueryException || $x instanceof PDOException) && (self::deadlock($x) || self::koneksiPutus($x))) {
                return true;
            }
        }

        return false;
    }

    private static function deadlock(QueryException|PDOException $e): bool
    {
        $info = $e->errorInfo ?? [];
        $sqlstate = (string) ($info[0] ?? $e->getCode());

        return $sqlstate === '40001' || (int) ($info[1] ?? 0) === 1213;
    }

    /** Daftar pesan koneksi putus milik Laravel sendiri (yang juga dipakainya untuk menyambung ulang), bukan salinan. */
    private static function koneksiPutus(Throwable $e): bool
    {
        static $deteksi = null;

        $deteksi ??= new class
        {
            use DetectsLostConnections;

            public function putus(Throwable $e): bool
            {
                return $this->causedByLostConnection($e);
            }
        };

        return $deteksi->putus($e);
    }

    /** Laporkan kegagalan log. Pelaporan yang ikut gagal (mis. folder log tak bisa ditulis) tidak boleh melempar juga. */
    public static function laporkan(Throwable $e, string $konteks = ''): void
    {
        try {
            report($e);
            Log::warning('Log aktivitas gagal ditulis; aksi bisnis tetap dilanjutkan.', ['konteks' => $konteks, 'exception' => $e::class]);
        } catch (Throwable) {
            // Tidak ada lagi tempat melapor; aksi bisnis tetap harus lanjut.
        }
    }

    /** Isi IP dan user agent pada baris log (dipanggil juga oleh trait model lewat tapActivity). */
    public static function stamp(Activity $activity): void
    {
        $activity->ip_address = self::ip();
        $activity->user_agent = self::userAgent();
    }

    /** Buang kunci sensitif dari $data secara rekursif (sisi tulis: nilainya tidak pernah disimpan). */
    public static function sanitize(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (self::isSensitiveKey($key)) {
                continue;
            }

            $clean[$key] = is_array($value) ? self::sanitize($value) : $value;
        }

        return $clean;
    }

    /**
     * Samarkan nilai pada kunci sensitif secara rekursif (sisi baca: untuk baris lama atau kekeliruan di masa depan).
     * Kuncinya dipertahankan supaya auditor tahu ada data yang disembunyikan; baris di database tidak diubah.
     */
    public static function mask(array $data): array
    {
        $masked = [];

        foreach ($data as $key => $value) {
            if (self::isSensitiveKey($key)) {
                $masked[$key] = self::HIDDEN;

                continue;
            }

            $masked[$key] = is_array($value) ? self::mask($value) : $value;
        }

        return $masked;
    }

    public static function isSensitiveKey(int|string $key): bool
    {
        return is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1;
    }

    /** Apakah NILAI Setting dengan kunci ini boleh dicatat? Hanya kunci di daftar putih; kunci kosong tidak termasuk. */
    public static function isLoggableSettingKey(string $key): bool
    {
        return in_array($key, self::LOGGABLE_SETTING_KEYS, true);
    }

    /**
     * Ganti 'value' di kantong attributes dan old dengan HIDDEN kecuali SEMUA kunci Setting yang bisa dinilai terdaftar
     * di daftar putih. Dipakai di dua sisi dengan aturan yang sama: sisi tulis (sebelum baris disimpan) dan sisi baca
     * (baris lama dari versi awal fitur ini, atau yang disisipkan langsung ke tabel, tidak lolos daftar putih tulis).
     *
     * Kunci dikumpulkan dari $kunciLain (kunci Setting saat ini/sebelumnya, dari model atau relasi subject) dan dari
     * properties itu sendiri. Pada log "updated" yang hanya mengubah value, properties tidak memuat kunci, jadi
     * $kunciLain-lah satu-satunya sumber. Satu saja kunci yang tidak terdaftar menyembunyikan semuanya (mengganti nama
     * kunci tidak boleh membuka nilai lama maupun baru), dan tanpa kunci yang bisa dinilai bawaannya aman: disembunyikan.
     *
     * @param  array<string, mixed>  $properties
     * @param  array<int, mixed>  $kunciLain
     * @return array<string, mixed>
     */
    public static function maskSettingValues(array $properties, array $kunciLain = []): array
    {
        $kunci = array_filter(
            [...$kunciLain, $properties['attributes']['key'] ?? null, $properties['old']['key'] ?? null],
            'is_string'
        );

        if ($kunci !== [] && collect($kunci)->every(fn (string $k) => self::isLoggableSettingKey($k))) {
            return $properties;
        }

        foreach (['attributes', 'old'] as $kantong) {
            if (isset($properties[$kantong]) && is_array($properties[$kantong]) && array_key_exists('value', $properties[$kantong])) {
                $properties[$kantong]['value'] = self::HIDDEN;
            }
        }

        return $properties;
    }

    public static function ip(): ?string
    {
        if (self::inConsole()) {
            return null;
        }

        return request()->ip();
    }

    public static function userAgent(): ?string
    {
        if (self::inConsole()) {
            return null;
        }

        $agent = request()->userAgent();

        return $agent === null ? null : mb_substr($agent, 0, 255);
    }

    /** Perintah artisan/cron bukan request pengguna: tidak punya IP. (Tes memakai request tiruan, jadi tetap diisi.) */
    private static function inConsole(): bool
    {
        return app()->runningInConsole() && ! app()->runningUnitTests();
    }
}
