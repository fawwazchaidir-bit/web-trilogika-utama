<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Cast kolom programs.kurikulum (JSON array section kurikulum).
 *
 * Pengganti cast 'array' bawaan, yang meng-encode ulang string JSON dari form
 * admin sehingga nilai mentah di DB menjadi string JSON di dalam string JSON.
 *
 * - set: array di-encode sekali; string yang berisi JSON array/objek (juga yang
 *   sudah ter-encode ganda) dinormalkan menjadi satu lapis JSON; nilai lain
 *   disimpan seperti perilaku cast 'array' lama.
 * - get: tahan terhadap DUA bentuk data, yaitu data produksi lama yang
 *   ter-encode ganda dan data baru yang benar. Bila hasil decode pertama masih
 *   string yang merupakan JSON array/objek valid, di-decode sekali lagi.
 *   Null, string kosong, dan JSON rusak tetap menghasilkan null seperti
 *   sebelumnya.
 *
 * Bisa diganti kembali dengan cast 'array' setelah migrasi
 * *_normalisasi_kurikulum_program_ter_encode_ganda dijalankan di semua
 * lingkungan dan tidak ada lagi data ter-encode ganda.
 */
class KurikulumJson implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if (! is_string($value) || $value === '') {
            return is_array($value) ? $value : null;
        }

        $hasil = json_decode($value, true);

        if (is_string($hasil)) {
            $dalam = json_decode($hasil, true);
            if (is_array($dalam)) {
                return $dalam;
            }
        }

        return $hasil;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return self::kanonik($value) ?? json_encode($value);
        }

        return json_encode($value);
    }

    /**
     * Bentuk JSON satu lapis dari string yang berisi JSON array/objek, baik
     * sekali maupun dua kali ter-encode. Mengembalikan null bila string bukan
     * JSON array/objek (teks bebas, JSON rusak, skalar).
     */
    public static function kanonik(string $mentah): ?string
    {
        $hasil = json_decode($mentah);

        if (is_string($hasil)) {
            $hasil = json_decode($hasil);
        }

        return is_array($hasil) || is_object($hasil) ? json_encode($hasil) : null;
    }
}
