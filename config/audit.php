<?php

/*
|--------------------------------------------------------------------------
| Batas penulisan log otentikasi
|--------------------------------------------------------------------------
|
| Percobaan login yang gagal dicatat untuk email apa pun supaya serangan tebak-password terlihat, tetapi pihak tanpa
| login tidak boleh bisa memenuhi tabel activity_log dengan memutar email atau IP. Karena itu jumlah BARIS RINCI
| dibatasi (per IP per menit dan global per jam). Percobaan di atas batas tidak hilang: jumlahnya dihitung di satu
| baris ringkasan "login_gagal_ditekan" per IP per jam (dan satu baris ringkasan global per jam bila batas global
| terlampaui), yang di-update, bukan baris baru. Dengan demikian jumlah baris per jam tidak pernah melewati batas
| global + 1, seberapa pun besar serangannya.
|
| Hitungan disimpan di cache (CACHE_DRIVER=file di produksi sudah cukup). Kebenarannya kasar: dua permintaan yang
| bersamaan bisa melewati batas satu-dua baris, itu tidak masalah untuk tujuan ini.
|
| Percobaan terhadap akun admin/super-admin yang NYATA memakai jatah terpisah ("staff_*"), sehingga banjir email
| acak tidak bisa menyembunyikan serangan yang sebenarnya.
|
*/

return [
    'login_gagal' => [
        // Baris rinci login_gagal dari satu IP per menit (email tak dikenal atau akun non-staff).
        'per_ip_per_menit' => (int) env('AUDIT_LOGIN_GAGAL_PER_IP_PER_MENIT', 10),

        // Total baris login_gagal (rinci + ringkasan per IP) per jam untuk semua IP (email tak dikenal atau non-staff).
        'global_per_jam' => (int) env('AUDIT_LOGIN_GAGAL_GLOBAL_PER_JAM', 500),

        // Sama, untuk percobaan pada akun admin/super-admin yang nyata (jatah terpisah, lebih longgar per IP).
        'staff_per_ip_per_menit' => (int) env('AUDIT_LOGIN_GAGAL_STAFF_PER_IP_PER_MENIT', 30),
        'staff_global_per_jam' => (int) env('AUDIT_LOGIN_GAGAL_STAFF_GLOBAL_PER_JAM', 500),

        // Panjang maksimum email yang disimpan di log. Isian lain (mis. password yang salah diketik di kolom email)
        // tidak pernah disimpan mentah, hanya penanda "[bukan format email, N karakter]".
        'email_max_panjang' => 100,
    ],
];
