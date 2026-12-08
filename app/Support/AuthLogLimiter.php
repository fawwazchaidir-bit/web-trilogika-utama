<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;

/**
 * Pembatas sisi TULIS untuk log otentikasi yang bisa dipicu pihak tanpa login (login_gagal, login_terkunci).
 *
 * Tanpa pembatas ini, penyerang yang memutar email atau IP menulis satu baris database per percobaan.
 * Aturannya (nilai di config/audit.php):
 *  - baris RINCI dibatasi per IP per menit dan global per jam;
 *  - percobaan di atas batas tidak hilang: dihitung di satu baris ringkasan "login_gagal_ditekan" per IP per jam
 *    (di-update, bukan baris baru). Baris ringkasan per IP memakai jatah global yang sama dengan baris rinci;
 *    bila jatah global habis, sisanya dihitung di satu baris ringkasan global per jam. Jadi untuk permintaan yang
 *    berurutan, baris per jam paling banyak batas global + 1 (di bawah konkurensi: lihat catatan akurasi);
 *  - dua kelompok dengan jatah terpisah: "staff" (email milik akun admin/super-admin yang nyata) dan "umum" (email
 *    tak dikenal atau akun biasa), supaya banjir email acak tidak menyembunyikan serangan pada akun staff.
 *
 * Hanya dipanggil dari LogAuthActivity, yang membungkus setiap handler dengan AuditLog::tahanGagal(): cache yang rusak
 * atau INSERT/UPDATE baris ringkasan yang gagal dilaporkan, dan tidak menggagalkan login.
 *
 * Hitungan disimpan di cache dengan jendela tetap (menit/jam) dan memakai Cache::add + Cache::increment, jadi jalan di
 * driver file maupun array tanpa tabel tambahan.
 *
 * Catatan akurasi: batas ini KASAR, bukan batas keras. Di driver file, increment adalah baca-ubah-tulis tanpa kunci,
 * sehingga permintaan yang benar-benar serentak saling menimpa hitungan dan jumlah yang lolos bisa beberapa kali lipat
 * batas (diukur: 8 proses PHP paralel, batas 500, yang lolos sekitar 750 sampai 2.200 per jam per kelompok). Tidak ada
 * batas atas yang dijamin, tetapi jumlahnya tidak ikut naik sebanding dengan jumlah percobaan, jadi tabel tetap tidak
 * bisa dibanjiri; itu cukup untuk tujuan anti-banjir. Untuk batas yang ketat, pakai cache yang atomik (redis atau
 * database; kode ini tidak perlu diubah) atau penghitung SQL "UPDATE ... SET n = n + 1".
 */
final class AuthLogLimiter
{
    public const KELOMPOK_UMUM = 'umum';

    public const KELOMPOK_STAFF = 'staff';

    public const EVENT_RINGKASAN = 'login_gagal_ditekan';

    /**
     * Minta jatah untuk menulis SATU baris rinci. Bila ditolak, percobaan ini sudah dihitung di baris ringkasan
     * (pemanggil cukup tidak menulis apa-apa).
     */
    public static function reserve(string $kelompok, ?string $ip): bool
    {
        $batas = self::batas($kelompok);
        $sekarang = now();

        $perIp = self::hit("audit:auth:{$kelompok}:ip:".sha1((string) $ip).':'.$sekarang->format('YmdHi'), 120);
        if ($perIp > $batas['per_ip']) {
            self::ringkas($kelompok, $ip);

            return false;
        }

        if (self::hit(self::kunciGlobal($kelompok, $sekarang), 7200) > $batas['global']) {
            self::ringkasGlobal($kelompok, $sekarang);

            return false;
        }

        return true;
    }

    /**
     * Hitung satu percobaan yang tidak dirinci ke ringkasan per IP (baris baru hanya bila jatah global masih ada),
     * atau ke ringkasan global bila jatah habis.
     */
    public static function ringkas(string $kelompok, ?string $ip): void
    {
        $sekarang = now();
        $kunci = 'audit:auth:ringkasan:'.sha1((string) $ip).':'.$sekarang->format('YmdH');

        $baris = ($id = Cache::get($kunci.':id')) ? Activity::find($id) : null;

        if ($baris === null) {
            // Baris ringkasan baru memakai satu jatah global, sama seperti baris rinci.
            if (self::hit(self::kunciGlobal($kelompok, $sekarang), 7200) > self::batas($kelompok)['global']) {
                self::ringkasGlobal($kelompok, $sekarang);

                return;
            }
        }

        $jumlah = self::hit($kunci.':n', 7200);
        $properties = self::propertiesRingkasan($jumlah, $sekarang) + ['cakupan' => 'ip'];

        if ($baris !== null) {
            $baris->properties = collect($properties);
            $baris->save();

            return;
        }

        $baru = AuditLog::record(self::EVENT_RINGKASAN, null, $properties, 'auth', null);
        if ($baru !== null) {
            Cache::put($kunci.':id', $baru->getKey(), 7200);
        }
    }

    /**
     * Email untuk disimpan di log: hanya yang berformat email dan paling panjang email_max_panjang. Selain itu
     * (sering kali password yang salah diketik di kolom email, atau string raksasa) TIDAK disimpan mentah: hanya
     * penanda "[bukan format email, N karakter]".
     *
     * filter_var(FILTER_VALIDATE_EMAIL) hanya meloloskan ASCII polos, jadi karakter kontrol (null, escape, CR/LF) dan
     * UTF-8 rusak otomatis jatuh ke penanda. Itu yang menjaga baris log tidak bisa dipalsukan dan json_encode
     * kolom properties tidak gagal; penandanya sendiri ASCII.
     */
    public static function emailUntukLog(mixed $mentah): string
    {
        $maks = max(10, (int) config('audit.login_gagal.email_max_panjang', 100));

        $teks = is_string($mentah) ? $mentah : '';
        $bersih = trim($teks);

        // Email sah paling panjang 254 karakter; string yang lebih panjang tidak perlu diperiksa lebih jauh.
        if ($bersih === '' || strlen($bersih) > 254 || filter_var($bersih, FILTER_VALIDATE_EMAIL) === false) {
            return '[bukan format email, '.mb_strlen($teks, 'UTF-8').' karakter]';
        }

        return strlen($bersih) > $maks ? substr($bersih, 0, $maks - 1).'…' : $bersih;
    }

    private static function ringkasGlobal(string $kelompok, Carbon $sekarang): void
    {
        $kunci = "audit:auth:ringkasan-global:{$kelompok}:".$sekarang->format('YmdH');
        $jumlah = self::hit($kunci.':n', 7200);
        $properties = self::propertiesRingkasan($jumlah, $sekarang) + ['cakupan' => 'global', 'kelompok' => $kelompok];

        $baris = ($id = Cache::get($kunci.':id')) ? Activity::find($id) : null;

        if ($baris !== null) {
            $baris->properties = collect($properties);
            $baris->save();

            return;
        }

        // Satu-satunya baris di luar batas global (+1 per kelompok per jam). Mewakili banyak IP, jadi tanpa IP.
        $baru = AuditLog::record(self::EVENT_RINGKASAN, null, $properties, 'auth', null);
        if ($baru !== null) {
            $baru->ip_address = null;
            $baru->user_agent = null;
            $baru->save();
            Cache::put($kunci.':id', $baru->getKey(), 7200);
        }
    }

    /** @return array{jumlah: int, periode_mulai: string, periode_selesai: string, terakhir: string} */
    private static function propertiesRingkasan(int $jumlah, Carbon $sekarang): array
    {
        $mulai = $sekarang->copy()->startOfHour();

        return [
            'jumlah' => $jumlah,
            'periode_mulai' => $mulai->toIso8601String(),
            'periode_selesai' => $mulai->copy()->addHour()->toIso8601String(),
            'terakhir' => $sekarang->toIso8601String(),
        ];
    }

    private static function kunciGlobal(string $kelompok, Carbon $sekarang): string
    {
        return "audit:auth:{$kelompok}:global:".$sekarang->format('YmdH');
    }

    /** @return array{per_ip: int, global: int} */
    private static function batas(string $kelompok): array
    {
        $config = (array) config('audit.login_gagal', []);

        return $kelompok === self::KELOMPOK_STAFF
            ? [
                'per_ip' => max(0, (int) ($config['staff_per_ip_per_menit'] ?? 30)),
                'global' => max(0, (int) ($config['staff_global_per_jam'] ?? 500)),
            ]
            : [
                'per_ip' => max(0, (int) ($config['per_ip_per_menit'] ?? 10)),
                'global' => max(0, (int) ($config['global_per_jam'] ?? 500)),
            ];
    }

    private static function hit(string $kunci, int $detik): int
    {
        Cache::add($kunci, 0, $detik);

        return (int) Cache::increment($kunci);
    }
}
