<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * Kode promo dan kode referral diketik peserta di satu kolom yang sama dan dicocokkan tanpa
 * membedakan huruf besar/kecil (strtoupper, lalu dicari di promo_codes dulu, baru referral_codes).
 * Kode yang sama di kedua tabel membuat promo selalu menang dan pemilik referral tidak dapat cashback.
 *
 * Rule ini dipasang di tabel yang sedang diisi untuk menolak kode yang sudah dipakai di tabel LAIN.
 * Keunikan di tabel sendiri tetap dijaga rule `unique`.
 */
class KodeBelumDipakai implements ValidationRule
{
    public const PROMO = 'promo_codes';

    public const REFERRAL = 'referral_codes';

    private const NAMA = [
        self::PROMO => 'kode promo',
        self::REFERRAL => 'kode referral',
    ];

    /**
     * @param  string  $tabel  tabel yang diperiksa: promo_codes atau referral_codes
     * @param  string|null  $kodeSekarang  kode milik baris yang sedang diedit; bila tidak berubah, rule dilewati
     *                                     supaya data lama yang sudah kembar tidak mengunci edit field lain
     */
    public function __construct(private string $tabel, private ?string $kodeSekarang = null) {}

    /** Apakah kode (tanpa membedakan huruf besar/kecil) sudah ada di tabel itu. */
    public static function ada(string $tabel, string $kode): bool
    {
        return DB::table($tabel)->whereRaw('UPPER(code) = ?', [strtoupper($kode)])->exists();
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if ($this->kodeSekarang !== null && strtoupper($value) === strtoupper($this->kodeSekarang)) {
            return;
        }

        if (self::ada($this->tabel, $value)) {
            $fail('Kode ini sudah dipakai sebagai '.self::NAMA[$this->tabel].'. Gunakan kode lain.');
        }
    }
}
