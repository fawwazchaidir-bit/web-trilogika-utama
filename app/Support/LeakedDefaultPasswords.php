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

    /** Email akun yang dulu dibuat oleh UserSeeder. */
    public const SEEDED_EMAILS = [
        'superadmin@trilogika.id',
        'trilogikaedutamayk@gmail.com',
        'test@gmail.com',
    ];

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
