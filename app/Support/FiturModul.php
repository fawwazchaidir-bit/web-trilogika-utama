<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Tombol ON/OFF per modul (fitur) yang hanya boleh dipegang super-admin.
 *
 * Status disimpan di tabel settings (tanpa migrasi): fitur_{modul}_aktif ('1'/'0', bawaan AKTIF bila belum ada),
 * fitur_{modul}_diubah_oleh (id user), dan fitur_{modul}_diubah_at (waktu ISO 8601). Penulisan HANYA lewat atur(),
 * yang sekaligus mencatat jejak audit; Setting::setValue menolak kunci berawalan "fitur_" supaya tidak ada jalur lain.
 *
 * aktif() dipanggil di setiap halaman admin (menu sidebar) dan di setiap request ke route yang dijaga middleware
 * fitur:{modul}, jadi hasilnya disimpan selamanya di cache dan dilupakan oleh atur() atau oleh perubahan model Setting
 * untuk kunci fitur_* (lihat lupakanUntukKunciSetting). info() tidak di-cache dan hanya untuk halaman Modul & Fitur
 * serta banner arsip.
 */
final class FiturModul
{
    public const SURAT = 'surat';

    /** Awalan kunci Setting milik modul ini. Jangan memakainya untuk pengaturan lain. */
    public const AWALAN_KUNCI = 'fitur_';

    /** Berapa kali DB::transaction mencoba ulang transaksi atur() yang jadi korban deadlock InnoDB. */
    private const PERCOBAAN_TRANSAKSI = 3;

    /**
     * Daftar modul yang bisa di-ON/OFF: kunci => [label, deskripsi, keterangan tambahan saat nonaktif (opsional)].
     * Elemen ketiga ikut di pesan penolakan halaman ("Fitur {label} sedang nonaktif. {keterangan}"), tidak di pesan JSON.
     *
     * @var array<string, array{0: string, 1: string, 2?: string}>
     */
    public const DAFTAR = [
        self::SURAT => [
            'Surat Digital',
            'Pembuatan, penerbitan, dan arsip surat. Verifikasi QR publik tetap aktif.',
            'Pembuatan surat dilakukan di Portal.',
        ],
    ];

    /**
     * Apakah modul sedang aktif? Bawaan true bila pengaturan belum pernah diatur. Modul di luar DAFTAR melempar
     * InvalidArgumentException (salah konfigurasi developer, bukan masukan pengguna): kunci cache tidak pernah dibentuk
     * dari nama modul yang belum divalidasi.
     *
     * Nilai false (nonaktif) tersimpan di cache seperti nilai lain: hanya null (tidak ada) yang dianggap miss.
     *
     * Pengisian cache (miss) membaca database, menulis cache, lalu MEMBACA ULANG database. Tanpa bacaan ulang, pembaca
     * yang membaca sebelum atur() commit tetapi menulis cache sesudah atur() melupakannya akan meninggalkan nilai lama
     * selamanya (cache ini tanpa kedaluwarsa). Dengan bacaan ulang, ada dua kemungkinan: atur() sudah commit sebelum
     * bacaan ulang (nilai beda, cache dilupakan lagi), atau commit sesudahnya (forget atur() datang sesudah tulisan ini).
     * Biayanya satu kueri tambahan, hanya saat cache kosong.
     */
    public static function aktif(string $modul): bool
    {
        self::pastikanDikenal($modul);

        $kunci = self::kunciCache($modul);
        $tersimpan = Cache::get($kunci);

        if (is_bool($tersimpan)) {
            return $tersimpan;
        }

        $dibaca = self::bacaAktif($modul);
        Cache::forever($kunci, $dibaca);

        $terbaru = self::bacaAktif($modul);

        if ($terbaru !== $dibaca) {
            Cache::forget($kunci);
        }

        return $terbaru;
    }

    /**
     * Nyalakan atau matikan modul. Tidak berbuat apa-apa (dan tidak mencatat log) bila keadaannya sudah sama, supaya
     * "nonaktif sejak" tidak bergeser oleh permintaan ganda atau dua super-admin yang menekan tombol bersamaan.
     *
     * Serentak: pembacaan status di dalam transaksi mengunci barisnya (FOR UPDATE), jadi pemanggil kedua menunggu yang
     * pertama selesai lalu melihat keadaan barunya dan tidak mencatat log kedua. Bila barisnya belum ada, kunci jatuh
     * pada celah indeks: kedua pemanggil bisa sampai ke INSERT, InnoDB menjadikan salah satunya korban deadlock, dan
     * DB::transaction mengulangnya sehingga baris pemenang terlihat. Bila INSERT tetap kalah oleh batas unik pada kunci
     * (UniqueConstraintViolationException; di bawah REPEATABLE READ pembacaan ulang pun tidak melihat baris pemenang),
     * transaksi diulang sekali dari awal. Di luar cakupan: isolasi READ COMMITTED (tanpa kunci celah) pada pengaturan
     * pertama kali, tempat kedua pemanggil masih bisa sama-sama mencatat log.
     *
     * @return bool true bila status benar-benar berubah
     */
    public static function atur(string $modul, bool $aktif, User $oleh, ?string $alasan = null): bool
    {
        self::pastikanDikenal($modul);

        $alasan = $alasan === null || trim($alasan) === '' ? null : trim($alasan);
        $label = self::label($modul);

        $ubah = function () use ($modul, $aktif, $oleh, $label): bool {
            if (self::bacaAktif($modul, kunciBaris: true) === $aktif) {
                return false;
            }

            self::tulis(self::kunciSetting($modul), $aktif ? '1' : '0', 'boolean', "Fitur {$label} aktif (1) atau nonaktif (0)");
            self::tulis(self::kunciSetting($modul, 'diubah_oleh'), (string) $oleh->getKey(), 'integer', "Id user yang terakhir mengubah fitur {$label}");
            self::tulis(self::kunciSetting($modul, 'diubah_at'), now()->toIso8601String(), 'text', "Waktu terakhir fitur {$label} diubah");

            return true;
        };

        try {
            $berubah = DB::transaction($ubah, self::PERCOBAAN_TRANSAKSI);
        } catch (UniqueConstraintViolationException) {
            // Kalah balapan INSERT baris pertama: ulangi dari awal (transaksi baru, snapshot baru). Kalah lagi = galat sungguhan.
            $berubah = DB::transaction($ubah, self::PERCOBAAN_TRANSAKSI);
        }

        // Dilupakan setelah transaksi selesai. Event model Setting juga melupakannya, tetapi hanya bila ada baris yang
        // ditulis: saat status sudah sama (tidak ada penulisan), forget inilah yang memulihkan cache usang.
        Cache::forget(self::kunciCache($modul));

        if ($berubah) {
            AuditLog::record('fitur_modul_diubah', null, [
                'modul' => $modul,
                'aktif' => $aktif,
                'alasan' => $alasan,
            ], 'admin', $oleh);
        }

        return $berubah;
    }

    /**
     * Keadaan lengkap untuk halaman Modul & Fitur dan banner arsip. Selalu membaca database (tidak di-cache), jadi
     * JANGAN dipanggil dari sidebar atau middleware: gunakan aktif().
     *
     * diubah_at dan diubah_oleh null bila modul belum pernah diubah; diubah_oleh juga null bila akunnya sudah dihapus
     * (tampilkan sebagai "super-admin").
     *
     * @return array{aktif: bool, diubah_at: ?CarbonImmutable, diubah_at_teks: ?string, diubah_oleh: ?string}
     */
    public static function info(string $modul): array
    {
        self::pastikanDikenal($modul);

        $nilai = Setting::query()
            ->whereIn('key', [
                self::kunciSetting($modul),
                self::kunciSetting($modul, 'diubah_oleh'),
                self::kunciSetting($modul, 'diubah_at'),
            ])
            ->pluck('value', 'key');

        $diubahAt = self::tafsirWaktu($nilai[self::kunciSetting($modul, 'diubah_at')] ?? null);
        $idPelaku = $nilai[self::kunciSetting($modul, 'diubah_oleh')] ?? null;

        return [
            'aktif' => self::tafsirAktif($nilai[self::kunciSetting($modul)] ?? null),
            'diubah_at' => $diubahAt,
            'diubah_at_teks' => $diubahAt?->locale('id')->translatedFormat('j F Y'),
            'diubah_oleh' => filled($idPelaku) ? User::query()->whereKey($idPelaku)->value('name') : null,
        ];
    }

    /** Apakah $modul terdaftar di DAFTAR? Untuk menyaring masukan pengguna (mis. segmen URL) sebelum dipakai. */
    public static function dikenal(string $modul): bool
    {
        return array_key_exists($modul, self::DAFTAR);
    }

    public static function label(string $modul): string
    {
        self::pastikanDikenal($modul);

        return self::DAFTAR[$modul][0];
    }

    public static function deskripsi(string $modul): string
    {
        self::pastikanDikenal($modul);

        return self::DAFTAR[$modul][1];
    }

    /** Pesan penolakan dasar (juga isi pesan JSON): "Fitur Surat Digital sedang nonaktif." */
    public static function pesanNonaktif(string $modul): string
    {
        return 'Fitur '.self::label($modul).' sedang nonaktif.';
    }

    /** Pesan penolakan untuk halaman: pesan dasar + keterangan tambahan modul bila ada. */
    public static function pesanNonaktifHalaman(string $modul): string
    {
        $keterangan = self::DAFTAR[$modul][2] ?? null;

        return self::pesanNonaktif($modul).($keterangan ? ' '.$keterangan : '');
    }

    /** Kunci Setting: fitur_{modul}_aktif, atau fitur_{modul}_{bagian} untuk bagian lain (diubah_oleh, diubah_at). */
    public static function kunciSetting(string $modul, string $bagian = 'aktif'): string
    {
        self::pastikanDikenal($modul);

        return self::AWALAN_KUNCI.$modul.'_'.$bagian;
    }

    public static function kunciCache(string $modul): string
    {
        self::pastikanDikenal($modul);

        return "fitur_modul:{$modul}";
    }

    /**
     * Lupakan cache modul yang kunci Setting-nya ikut berubah. Dipanggil dari event saved/deleted model Setting, jadi
     * penulisan langsung ke Setting (tinker, kode lain) tidak meninggalkan cache usang. Kunci yang bukan milik modul
     * mana pun diabaikan.
     */
    public static function lupakanUntukKunciSetting(?string ...$kunci): void
    {
        $kunci = array_filter($kunci, 'is_string');

        foreach (array_keys(self::DAFTAR) as $modul) {
            foreach (['aktif', 'diubah_oleh', 'diubah_at'] as $bagian) {
                if (in_array(self::kunciSetting($modul, $bagian), $kunci, true)) {
                    Cache::forget(self::kunciCache($modul));

                    continue 2;
                }
            }
        }
    }

    private static function pastikanDikenal(string $modul): void
    {
        if (! self::dikenal($modul)) {
            throw new InvalidArgumentException("Modul fitur tidak dikenal: \"{$modul}\". Daftarkan dulu di FiturModul::DAFTAR.");
        }
    }

    /**
     * Nilai dari database (bukan cache); bawaan true bila belum diatur. $kunciBaris (hanya di dalam transaksi atur())
     * membaca dengan FOR UPDATE: pembaca lain menunggu transaksi ini selesai dan membaca keadaan terbarunya, bukan
     * snapshot lama.
     */
    private static function bacaAktif(string $modul, bool $kunciBaris = false): bool
    {
        if (! $kunciBaris) {
            return self::tafsirAktif(Setting::getValue(self::kunciSetting($modul)));
        }

        return self::tafsirAktif(Setting::query()->where('key', self::kunciSetting($modul))->lockForUpdate()->value('value'));
    }

    /** Hanya nilai yang jelas bermakna "mati" ('0', 'false', 'off', 'no') yang menonaktifkan; selain itu = bawaan aktif. */
    private static function tafsirAktif(mixed $nilai): bool
    {
        // filter_var menganggap string kosong sebagai false; baris yang kosong justru tidak jelas, jadi = bawaan.
        if ($nilai === null || trim((string) $nilai) === '') {
            return true;
        }

        return filter_var($nilai, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    private static function tafsirWaktu(mixed $nilai): ?CarbonImmutable
    {
        if (! is_string($nilai) || $nilai === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($nilai)->timezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /** Penulis tunggal kunci fitur_* (Setting::setValue sengaja menolaknya). */
    private static function tulis(string $kunci, string $nilai, string $tipe, string $deskripsi): void
    {
        Setting::updateOrCreate(['key' => $kunci], ['value' => $nilai, 'type' => $tipe, 'description' => $deskripsi]);
    }
}
