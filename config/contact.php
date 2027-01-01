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

    // Alamat resmi lembaga (keputusan CEO 1 Jan 2027; sama dengan Kebijakan Privasi bagian 11) untuk footer email FMS.
    // Kosong = baris alamat tidak tampil.
    'address' => env('CONTACT_ADDRESS', 'Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291'),

];
