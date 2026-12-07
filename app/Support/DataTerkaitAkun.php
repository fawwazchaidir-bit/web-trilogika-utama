<?php

namespace App\Support;

use App\Models\ESertif;
use App\Models\PesanProgram;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\SertifikatKompetensi;
use App\Models\Surat;
use App\Models\User;

/**
 * T1: akun yang masih punya data terkait tidak boleh dihapus (hanya boleh di-suspend).
 *
 * Tabel pesan_programs, e_sertifs, dan sertifikat_kompetensis tidak punya FK user_id. Kaitannya:
 * - order     : pesan_programs.alumni_user_id (alumni) atau pesan_programs.email sama dengan email akun,
 *               termasuk pesanan yang di-soft-delete (barisnya masih ada, FK alumni_user_id SET NULL
 *               akan memutus kaitannya bila akun dihapus);
 * - sertifikat: pesertas.email sama dengan email akun, lalu e_sertifs / sertifikat_kompetensis.peserta_id;
 * - surat     : surats.created_by;
 * - kode      : promo_codes.created_by, referral_codes.created_by, atau referral_codes.user_id (pemilik alumni).
 */
final class DataTerkaitAkun
{
    public const PESAN = 'Akun ini punya data terkait. Gunakan fitur Suspend.';

    public static function ada(User $user): bool
    {
        return self::punyaOrder($user)
            || self::punyaSertifikat($user)
            || Surat::where('created_by', $user->id)->exists()
            || PromoCode::where('created_by', $user->id)->exists()
            || ReferralCode::where('created_by', $user->id)->orWhere('user_id', $user->id)->exists();
    }

    private static function punyaOrder(User $user): bool
    {
        // PesanProgram memakai SoftDeletes; pesanan terhapus tetap menjadi data terkait.
        return PesanProgram::withTrashed()
            ->where('alumni_user_id', $user->id)
            ->orWhere('email', $user->email)
            ->exists();
    }

    private static function punyaSertifikat(User $user): bool
    {
        $milikAkun = fn ($q) => $q->where('email', $user->email);

        return ESertif::whereHas('peserta', $milikAkun)->exists()
            || SertifikatKompetensi::whereHas('peserta', $milikAkun)->exists();
    }
}
