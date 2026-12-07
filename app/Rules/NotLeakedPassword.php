<?php

namespace App\Rules;

use App\Support\LeakedDefaultPasswords;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Menolak password yang sudah bocor (bawaan lama UserSeeder di riwayat git) atau terlalu umum.
 * Dicek lokal, tanpa memanggil layanan luar (hosting bersama sering memblokir keluar dan menambah latensi).
 */
class NotLeakedPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && LeakedDefaultPasswords::isLeaked($value)) {
            $fail('validation.password.leaked')->translate();
        }
    }
}
