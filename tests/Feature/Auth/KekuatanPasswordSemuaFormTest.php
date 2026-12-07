<?php

use App\Support\LeakedDefaultPasswords;

/**
 * Aturan kekuatan password yang sama untuk SEMUA form (lengkapnya di tahap berikutnya): daftar password umum
 * tidak boleh hanya mencocokkan string persis, karena "Trilogika2026" sama lemahnya dengan "trilogika123".
 */

// ---- daftar password umum: pola, bukan hanya string persis -----------------------------------------------------

test('daftar password umum menolak pola kata umum + angka/simbol di belakang, apa pun kapitalnya', function (string $lemah) {
    expect(LeakedDefaultPasswords::isLeaked($lemah))->toBeTrue();
})->with([
    'brand + tahun' => ['Trilogika2026'],
    'brand kapital semua + tahun' => ['TRILOGIKA2026'],
    'brand lengkap + angka' => ['TrilogikaEdutama99'],
    'brand + simbol + angka' => ['Trilogika@123'],
    'brand + angka + simbol' => ['trilogika2026!'],
    'qwerty + angka' => ['Qwerty12345'],
    'password + angka' => ['Password2026'],
    'password + angka + tanda seru' => ['Password1!'],
    'admin + angka' => ['Admin2026'],
    'leetspeak password + angka' => ['P@ssw0rd2026'],
    'leetspeak dengan $' => ['Pa$$word123'],
    'brand dengan pemisah + tahun' => ['Trilogika-Edutama-2026'],
    'password dengan titik + angka' => ['Pass.word.123'],
    'superadmin + angka' => ['SuperAdmin2026'],
    'iloveyou + angka' => ['iloveyou2026'],
    'bawaan lama persis' => ['Superpasswd3logi'],
]);

test('daftar password umum tidak menolak password yang hanya kebetulan memuat kata umum', function (string $aman) {
    expect(LeakedDefaultPasswords::isLeaked($aman))->toBeFalse();
})->with([
    'frasa panjang' => ['Password-Kuat-Sekali-2026'],
    'kata umum di tengah' => ['Kopi-Admin-Susu-77x'],
    'brand di tengah' => ['Belajar-Trilogika-Seru-9'],
    'acak' => ['Sandi-Aman-2026x'],
    'kata umum + huruf di belakang' => ['Passwordx2026'],
    'angka di tengah kata umum' => ['Pass2026word'],
]);
