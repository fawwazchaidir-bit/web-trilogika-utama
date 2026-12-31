<?php

/*
|--------------------------------------------------------------------------
| Kontak lembaga (satu sumber)
|--------------------------------------------------------------------------
| Semua tautan wa.me, tombol WhatsApp, dan formulir kontak memakai nomor di sini
| lewat helper wa_url() / wa_number(). Jangan menulis nomor langsung di view.
|
| whatsapp : nomor WhatsApp tujuan lead (admisi), format internasional tanpa +/spasi.
| phone    : nomor telepon/hotline yang ditampilkan di footer & halaman kontak.
*/

return [

    'whatsapp' => env('CONTACT_WHATSAPP', '6285711196319'),

    'phone' => env('CONTACT_PHONE', '6285701246319'),

    'email' => env('CONTACT_EMAIL', 'info@trilogikaedutama.id'),

    // Alamat lembaga untuk footer email FMS. Bawaan = alamat di footer situs dan halaman Kontak. Kosong = baris alamat tidak tampil.
    // Catatan: Kebijakan Privasi (bagian 11) menulis alamat berbeda ("Grha Trilogika, Jl. Ontoseno no. 47"); pemilik memutuskan
    // alamat resmi, lalu cukup mengisi CONTACT_ADDRESS di .env.
    'address' => env('CONTACT_ADDRESS', 'Jl. Kabupaten, Jambon 01/21, Trihanggo, Gamping, Sleman, Yogyakarta 55291'),

];
