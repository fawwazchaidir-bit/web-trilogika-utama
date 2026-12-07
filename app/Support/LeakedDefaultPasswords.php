<?php

namespace App\Support;

use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Daftar password bawaan LAMA yang dulu tertulis di UserSeeder (kini sudah publik di
 * riwayat git, jadi dianggap bocor). Disimpan hanya untuk dicocokkan; BUKAN rahasia
 * dan tidak boleh dipakai lagi sebagai password.
 */
final class LeakedDefaultPasswords
{
    /** @var array<int, string> */
    private const PASSWORDS = [
        'Superpasswd3logi',
        'passwd3logi',
        'password',
    ];

    /**
     * Password yang sangat umum dan mudah ditebak. Ikut ditolak saat user memasang password baru,
     * bersama daftar bawaan lama di atas. Dibandingkan tanpa membedakan huruf besar/kecil.
     *
     * @var array<int, string>
     */
    private const COMMON = [
        'password123', 'password1', 'password12', 'passw0rd', 'p@ssw0rd', 'qwerty123', 'qwerty12',
        'admin123', 'admin1234', 'administrator1', 'letmein123', 'welcome123', 'abc12345', 'abcd1234',
        '12345678', '123456789', '1234567890', '11111111', '00000000', 'iloveyou1', 'trilogika',
        'trilogika123', 'trilogika1', 'trilogikaedutama', 'trilogikaedutama1', 'edutama123', 'superadmin1',
    ];

    /** Email akun yang dulu dibuat oleh UserSeeder. */
    public const SEEDED_EMAILS = [
        'superadmin@trilogika.id',
        'trilogikaedutamayk@gmail.com',
        'test@gmail.com',
    ];

    /**
     * True bila password (teks asli) ada di daftar bawaan lama atau daftar umum.
     * Dipakai saat validasi password baru, sebelum di-hash.
     */
    public static function isLeaked(?string $plain): bool
    {
        if (! is_string($plain) || $plain === '') {
            return false;
        }

        $kecil = mb_strtolower($plain);

        foreach (array_merge(self::PASSWORDS, self::COMMON) as $dilarang) {
            if (hash_equals(mb_strtolower($dilarang), $kecil)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(?string $hash): bool
    {
        if (! is_string($hash) || $hash === '') {
            return false;
        }

        foreach (self::PASSWORDS as $password) {
            try {
                if (Hash::check($password, $hash)) {
                    return true;
                }
            } catch (Throwable) {
                // Hash dengan algoritma tak dikenal: tidak bisa dicocokkan, anggap bukan default.
                return false;
            }
        }

        return false;
    }
}
