<?php

use App\Services\Fms\FmsKonfigurasi;

/*
|--------------------------------------------------------------------------
| Integrasi FMS (sistem keuangan): pembayaran peserta -> invoice otomatis
|--------------------------------------------------------------------------
| Kontrak: docs/INTEGRASI-WEB-UTAMA.md di repositori FMS (v1.2). Web melaporkan SETIAP pembayaran Midtrans yang sudah
| terverifikasi (DP atau penuh) lewat outbox (tabel fms_outbox); pengiriman ke FMS dikerjakan command terjadwal, tidak
| pernah di jalur webhook/callback Midtrans.
|
| FITUR MATI SECARA BAWAAN. Syarat menyala (FmsKonfigurasi::aktif()): enabled = true, base_url berupa origin sah,
| key_id dan secret terisi, DAN go_live_date terisi. Kekurangan salah satunya = fitur mati (situs, webhook, dan
| pembayaran berjalan seperti biasa) dan satu warning log per jam yang hanya menyebut NAMA kuncinya, tidak nilainya.
| Konfigurasi FMS sengaja TIDAK masuk AppServiceProvider::REQUIRED_PRODUCTION_CONFIG: kredensial kosong tidak boleh
| mematikan situs.
|
| env() hanya dibaca di berkas ini. Setelah mengubah .env di server, jalankan: php artisan config:cache
|
| - enabled        : sakelar utama FMS_ENABLED (bawaan false).
| - base_url       : ORIGIN FMS tanpa path (https://keuangan.contoh.id). Path/prefiks proxy merusak tanda tangan
|                    (path ikut ditandatangani), jadi base_url berpath ditolak. Produksi wajib https.
| - key_id/secret  : kredensial HMAC (X-FMS-Key / rahasia penanda tangan). TANPA default; rahasia tidak pernah masuk
|                    log, halaman admin, maupun Activity Log.
| - go_live_date   : tanggal (YYYY-MM-DD, zona Asia/Jakarta) mulai pembayaran dilaporkan; harus SAMA dengan tanggal
|                    go-live pada kredensial di FMS (selisih = pesanan ditolak BEFORE_GO_LIVE atau tidak pernah
|                    dikirim). Kosong atau tidak sah = hook mati. Pembayaran sebelum 00:00 WIB tanggal ini tidak
|                    pernah dilaporkan.
| - timeout/connect_timeout/pdf_timeout : detik. PDF memakai batas lebih longgar (respons base64 beberapa ratus KB).
| - batch          : jumlah maksimum baris outbox yang dikirim per putaran command.
| - anggaran_detik : batas waktu satu putaran command, supaya schedule:run tidak tertahan tugas lain.
| - retry_hari     : lama retry otomatis (hari) sejak baris dibuat; selaras retensi kunci idempotensi FMS (7 hari).
| - email_enabled  : sakelar pengiriman email invoice/kwitansi ke peserta (bawaan false sampai uji staging lulus;
|                    templat email sudah disetujui pemilik pada 22 dan 31 Des 2026, D3/D7).
| - email_batch    : jumlah maksimum email per putaran command.
| - email_pelunasan_hari : selisih hari antara batas pelunasan di email invoice DP dan tanggal mulai jadwal kelas
|                    (batas = tanggal mulai - N hari, WIB). Bawaan 1 = H-1 (keputusan CEO 1 Jan 2027; sebelumnya 7); 0 = hari
|                    pelaksanaan. Hanya bilangan bulat 0 sampai 60 yang dipakai; nilai kosong, bukan angka, pecahan ("3.5"),
|                    notasi ilmiah ("1e1"), negatif, atau di atas 60 dibaca sebagai 1 tanpa pembulatan
|                    (FmsKonfigurasi::pelunasanHariDari); salah ketik tidak boleh menggagalkan email.
|                    Catatan: baris FMS_EMAIL_PELUNASAN_HARI=7 yang sudah ada di .env produksi mengalahkan bawaan ini.
| - percobaan_retensi_hari : riwayat percobaan dihapus setelah sekian hari sejak dicatat (bawaan 90). Hanya bilangan bulat >= 1
|                            yang dipakai; nilai kosong, 0, negatif, atau bukan angka dibaca 90, BUKAN 1 hari
|                            (FmsKonfigurasi::retensiHariDari): penghapusan oleh fms:prune tidak dapat dipulihkan.
| - payload_retensi_hari   : payload beku (nama, email, telepon peserta) dikosongkan sekian hari SEJAK DIBUAT pada baris berstatus
|                            akhir (SENT, DISMISSED, IGNORED). Bawaan 90, sama dengan LMS (keputusan pemilik D8, 22 Des 2026).
|                            Baris yang belum selesai (PENDING, SENDING, FAILED_RETRYABLE, NEEDS_ADMIN) tidak pernah dipangkas,
|                            berumur berapa pun. Metadata (status, nomor dokumen, payload_sha256, waktu) tetap permanen; hanya
|                            isi payload yang dikosongkan. Jamnya created_at (lihat FmsPemangkas). Aturan nilai sama dengan
|                            percobaan_retensi_hari.
*/

return [

    'enabled' => filter_var(env('FMS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'base_url' => env('FMS_BASE_URL'),

    'key_id' => env('FMS_KEY_ID'),

    'secret' => env('FMS_SECRET'),

    'go_live_date' => env('FMS_GO_LIVE_DATE'),

    'timeout' => (int) env('FMS_TIMEOUT', 15),

    'connect_timeout' => (int) env('FMS_CONNECT_TIMEOUT', 5),

    'pdf_timeout' => (int) env('FMS_PDF_TIMEOUT', 30),

    'batch' => (int) env('FMS_BATCH', 25),

    'anggaran_detik' => (int) env('FMS_ANGGARAN_DETIK', 40),

    'retry_hari' => (int) env('FMS_RETRY_HARI', 7),

    'email_enabled' => filter_var(env('FMS_EMAIL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'email_batch' => (int) env('FMS_EMAIL_BATCH', 10),

    'email_pelunasan_hari' => FmsKonfigurasi::pelunasanHariDari(env('FMS_EMAIL_PELUNASAN_HARI', 1)),

    'percobaan_retensi_hari' => FmsKonfigurasi::retensiHariDari(env('FMS_PERCOBAAN_RETENSI_HARI', 90)),

    'payload_retensi_hari' => FmsKonfigurasi::retensiHariDari(env('FMS_PAYLOAD_RETENSI_HARI', 90)),

];
