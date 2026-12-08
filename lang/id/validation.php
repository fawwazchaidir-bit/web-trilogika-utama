<?php

/*
| Terjemahan sebagian: hanya aturan yang dipakai di formulir akun (login, daftar, reset/ganti password,
| kelola user). Kunci yang tidak ada di sini otomatis memakai bahasa cadangan (en), jadi menambah
| terjemahan di sini aman dan bisa dilakukan bertahap.
*/
return [
    'required' => ':attribute wajib diisi.',
    'email' => ':attribute harus berupa alamat email yang valid.',
    'confirmed' => 'Konfirmasi :attribute tidak cocok.',
    'unique' => ':attribute sudah terdaftar.',
    'current_password' => 'Password saat ini salah.',
    'min' => [
        'string' => ':attribute minimal :min karakter.',
    ],
    'max' => [
        'string' => ':attribute maksimal :max karakter.',
    ],
    'password' => [
        'letters' => ':attribute harus mengandung setidaknya satu huruf.',
        'mixed' => ':attribute harus mengandung huruf besar dan huruf kecil.',
        'numbers' => ':attribute harus mengandung setidaknya satu angka.',
        'symbols' => ':attribute harus mengandung setidaknya satu simbol.',
        'uncompromised' => ':attribute pernah muncul dalam kebocoran data. Pilih :attribute lain.',
        // Aturan NotLeakedPassword. Pesan harus menyebut ALASAN (umum, mudah ditebak) dan arahan, bukan sekadar
        // "ditolak": pengguna yang hanya mengganti tahun pada "Trilogika2026" perlu tahu polanya yang bermasalah.
        'leaked' => 'Password ini terlalu umum atau sudah pernah bocor, sehingga mudah ditebak orang lain (misalnya password123, urutan tombol papan ketik, atau nama situs ditambah tahun). Pilih password lain yang lebih unik, misalnya gabungan beberapa kata acak dan angka.',
    ],
    'attributes' => [
        'name' => 'nama',
        'email' => 'email',
        'password' => 'password',
        'password_confirmation' => 'konfirmasi password',
        'current_password' => 'password saat ini',
        'token' => 'token',
        'role' => 'role',
    ],
];
