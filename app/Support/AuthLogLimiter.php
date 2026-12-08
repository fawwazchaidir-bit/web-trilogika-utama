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
 *    bila jatah global habis, sisanya dihitung di satu baris ringkasan global per jam. Jadi baris per jam tidak
 *    pernah melewati batas global + 1;
 *  - dua kelompok dengan jatah terpisah: "staff" (email milik akun admin/super-admin yang nyata) dan "umum" (email
 *    tak dikenal atau akun biasa), supaya banjir email acak tidak menyembunyikan serangan pada akun staff.
 *
 * Hitungan disimpan di cache dengan jendela tetap (menit/jam) dan memakai Cache::increment, jadi jalan di driver
 * file maupun array. Dua permintaan serentak bisa lolos satu-dua baris di atas batas; itu disengaja (kebenaran kasar).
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
     * Email untuk disimpan di log: hanya yang berformat email, tanpa karakter kontrol, dan paling panjang
     * email_max_panjang. Selain itu (sering kali password yang salah diketik di kolom email) TIDAK disimpan mentah:
     * hanya penanda "[bukan format email, N karakter]".
     */
    public static function emailUntukLog(mixed $mentah): string
    {
        $maks = max(10, (int) config('audit.login_gagal.email_max_panjang', 100));

        // Nilai non-string tidak mungkin email; UTF-8 rusak dibersihkan dulu karena json_encode kolom properties akan gagal.
        $teks = is_string($mentah) ? mb_scrub($mentah, 'UTF-8') : '';
        $panjangAsli = mb_strlen($teks, 'UTF-8');

        // Karakter kontrol/format (null, escape, CR/LF, zero-width) dibuang: baris log tidak boleh dipalsukan lewat email.
        // Email sah tidak mungkin sepanjang itu; jangan memproses string besar lebih jauh.
        $bersih = strlen($teks) > 2048 ? '' : trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $teks));

        if ($bersih === '' || strlen($bersih) > 254 || filter_var($bersih, FILTER_VALIDATE_EMAIL) === false) {
            return '[bukan format email, '.$panjangAsli.' karakter]';
        }

        return mb_strlen($bersih, 'UTF-8') > $maks ? mb_substr($bersih, 0, $maks - 1, 'UTF-8').'…' : $bersih;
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
