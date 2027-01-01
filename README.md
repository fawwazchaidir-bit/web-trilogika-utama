# Web Utama Trilogika Edutama

Website utama Trilogika Edutama: katalog program pelatihan, pendaftaran dan pembayaran online (Midtrans), sertifikat elektronik, artikel/portofolio, dan dashboard admin/alumni. Dibangun dengan Laravel 10 dan berjalan di shared hosting cPanel.

## Kebutuhan server

- **PHP 8.1 atau lebih baru** (CI memakai 8.2; pengembangan 8.3)
- **MySQL/MariaDB** (produksi). Test otomatis memakai SQLite.
- Ekstensi PHP: `mbstring`, `intl`, `gd`, `zip`, `fileinfo`, `exif`, `pdo_mysql`, `curl`, `xml`. `imagick` opsional (dipakai untuk QR sertifikat bila tersedia).
- Composer 2
- Akses cron (untuk `schedule:run`)

## Setup lokal

```bash
git clone <url-repo> web-trilogika-utama
cd web-trilogika-utama
composer install
cp .env.example .env
php artisan key:generate
```

Buat database kosong, isi `DB_*` di `.env`, lalu:

```bash
php artisan migrate --seed
php artisan serve
php artisan test
```

Catatan:

- Seeder membuat akun bawaan (super-admin, admin, guest); password-nya dari `SEED_*_PASSWORD` di `.env` (lihat bagian *Seeding akun bawaan* di bawah). **Jangan jalankan `--seed` di produksi.**
- Sebagian seeder membaca berkas backup di `database/seeders/backup/` (tidak ikut Git). Bila berkasnya tidak ada, langkah itu dilewati.
- Di lokal tanpa HTTPS, jika login tidak bertahan, set `SESSION_SECURE_COOKIE=false` di `.env`.
- Aset front-end sudah ikut repo (`public/mazer`), tidak perlu `npm install` untuk menjalankan situs.

### Seeding akun bawaan (`UserSeeder`)

`UserSeeder` membuat tiga akun bawaan (super-admin `superadmin@trilogika.id`, admin `trilogikaedutamayk@gmail.com`, dan guest `test@gmail.com`). **Tidak ada password di dalam kode.** Isi lewat `.env` (lihat `.env.example`):

```
SEED_SUPERADMIN_PASSWORD=
SEED_ADMIN_PASSWORD=
SEED_GUEST_PASSWORD=
```

- **Production:** jika ada akun bawaan yang belum ada dan variabel-nya kosong, seeding **berhenti** dengan pesan jelas dan tidak membuat akun apa pun. Jalankan `php artisan config:clear` setelah mengubah `.env` bila config di-cache.
- **Non-production:** variabel kosong -> dibuat password acak 20 karakter yang dicetak **sekali** ke konsol seeder (tidak ke log). Simpan saat itu juga.
- Seeder idempoten dan **tidak pernah menimpa password** akun yang sudah ada, meskipun variabel diisi/berubah. Untuk mengganti password akun lama, pakai *Lupa Password* atau `php artisan tinker`.
- **Data backup** (`database/seeders/backup/trilogika_laravel.json`, tidak ada di repo): password/`remember_token` dari backup hanya dipakai saat akun **dibuat**; akun yang sudah ada tidak ditimpa. Bila backup memuat hash yang cocok dengan password bawaan lama (bocor): akun bawaan memakai password dari `SEED_*_PASSWORD`; akun lain di production membuat seeding **berhenti** (ganti/hapus hash itu di backup), di non-production diganti password acak yang dicetak sekali.

#### PERINGATAN untuk produksi

Versi lama seeder memakai password literal yang tertulis di repo. Password itu **harus dianggap sudah bocor**. Di server produksi, jalankan sekali:

```
php artisan users:audit-default-passwords            # laporan akun yang masih memakai password default lama
php artisan users:audit-default-passwords --rotate   # ganti dengan password acak (dicetak sekali)
php artisan users:audit-default-passwords --all      # periksa SELURUH user (per chunk, termasuk semua admin & super-admin)
php artisan users:audit-default-passwords --all --rotate
```

Tanpa `--all`, hanya 3 akun bawaan seeder yang diperiksa. Dengan `--all`, setiap user diperiksa terhadap hingga 3 hash password bawaan (bcrypt), sehingga **di tabel user yang besar bisa memakan beberapa menit**: jalankan di luar jam sibuk (bcrypt sengaja lambat, ini bukan error). Perintah ini tidak pernah mencetak hash maupun password lama; password baru hasil `--rotate` dicetak sekali saja.

**Setelah `--rotate`, sesi login lama harus dihapus** (rotasi tidak menghapusnya): kosongkan isi `storage/framework/sessions` (`SESSION_DRIVER=file`) atau tabel `sessions` (`SESSION_DRIVER=database`), supaya pemakai akun yang password lamanya bocor otomatis keluar.

## Konfigurasi (`.env`)

`.env.example` memuat semua key beserta penjelasannya. Yang penting di **produksi**:

| Key | Wajib | Bila kosong |
|---|---|---|
| `APP_KEY` | Ya | Aplikasi tidak bisa jalan (`php artisan key:generate`) |
| `APP_ENV=production`, `APP_DEBUG=false` | Ya | `APP_DEBUG=true` membocorkan detail error |
| `DB_*` | Ya | Aplikasi tidak bisa mengakses database |
| `MIDTRANS_SERVER_KEY` | Ya | **Aplikasi menolak jalan di produksi** (pembayaran tidak boleh jalan setengah) |
| `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION=true` | Ya | Popup pembayaran gagal / masih mode sandbox |
| `PAYMENT_QRIS_MDR`, `PAYMENT_VAT_RATE` | Bila kontrak berbeda | Memakai default 0,7% dan PPN 11%; biaya layanan QRIS jadi salah bila kontrak Midtrans berbeda (rugi atau menagih berlebih). Jalankan `php artisan config:cache` setelah mengubah |
| `SESSION_SECURE_COOKIE=true` | Ya | Cookie session bisa dikirim lewat HTTP biasa |
| `PESERTA_API_KEY` | Ya | Endpoint LMS yang berkunci (`POST /api/lms/certificates` dan `GET /api/lms/certificates/by-email`) menjawab 401; validasi sertifikat publik dan website lain tetap jalan |
| `APL_API_KEY` | Bila aplikasi LSP mengirim peserta | Endpoint `/api/peserta/*` (kiriman dari aplikasi LSP) menjawab 401. Nilainya harus sama dengan `APL_API_KEY` di `.env` LSP dan sebaiknya berbeda dari kunci LMS (aplikasi tidak memeriksanya; kunci yang sama membuat bocornya satu kunci membuka kedua kelompok endpoint); lihat [`docs/KONTRAK-APL-WEB-UTAMA.md`](docs/KONTRAK-APL-WEB-UTAMA.md) |
| `LMS_WEBHOOK_SECRET` | Ya | Webhook LMS ditolak 401; sinkron kursus berhenti |
| `LMS_API_URL`, `LMS_API_KEY` | Bila LMS dipakai | Pemanggilan API LMS gagal |
| `TRUSTED_PROXIES` | Bila di belakang proxy | Rate limit salah menghitung pengunjung (lihat `docs/TUGAS-DEVELOPER.md`) |
| `CACHE_DRIVER` | Ya (bukan `array`) | Rate limit dan anti-replay webhook tidak berfungsi |
| `GOOGLE_CLIENT_ID/SECRET/REDIRECT` | Bila login Google dipakai | Tombol Login Google gagal |

Buat secret acak dengan:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

## Deploy ke cPanel

Isi `.env` produksi **sebelum** menjalankan perintah artisan apa pun, lalu:

```bash
# 1. Backup database, lalu unggah kode / git pull --ff-only
# Di hosting produksi proc_open dimatikan untuk PHP CLI: skrip Composer gagal dan situs tertahan di mode pemeliharaan
# (terjadi 15 Des 2026). Karena itu --no-scripts + package:discover. Perintah lengkap (down ... up): docs/LOG-DEPLOY-PRODUKSI.md.
composer install --no-dev --optimize-autoloader --no-scripts
php artisan package:discover --ansi
php artisan migrate --force
cp deploy/storage-htaccess storage/app/public/.htaccess   # proteksi folder upload
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Setelah itu:

- Pastikan gambar di `/storage/...` dan `/image/...` tetap tampil, dan file uji `.php` di folder itu menjawab 403.
- Smoke test: daftar program murah, bayar, status berubah lunas otomatis.
- **Smoke test tarif QRIS (wajib setelah `config:cache`):** buka satu halaman `/daftar/{link}` program berbayar. Tarif `PAYMENT_QRIS_MDR` **dan** `PAYMENT_VAT_RATE` ditulis sebagai **pecahan** (`0.007` untuk 0,7%, `0.11` untuk 11%). Tarif efektif di atas 10% (mis. `PAYMENT_QRIS_MDR=0.7`) sengaja membuat **semua** halaman daftar program error 500 (`AdminFeeCalculator` menolaknya); bila terjadi, perbaiki `.env` lalu `php artisan config:cache` ulang. Tarif salah yang masih di bawah 10% (mis. `0.07`, atau PPN `11` yang tertukar jadi persen) **tidak** error: karena itu cocokkan juga label persentase di pilihan QRIS pada form (mis. "+ 0,777% termasuk PPN") dengan kontrak Midtrans, dan cek total di form sama dengan total di popup Midtrans.

### Checklist rilis

Berlaku untuk setiap rilis ke produksi:

1. **Backup database** sebelum apa pun (minimal tabel `programs`, `pesan_programs`, `pesertas`, `e_sertifs`, `sertifikat_kompetensis`, `users`).
2. Baca migrasi baru di rilis ini; migrasi yang mengubah foreign key atau menormalkan data sebaiknya dicoba dulu di salinan database (staging), dan jangan menjalankan `migrate` bila ada pemeriksaan data (mis. data yatim) yang belum bersih.
3. Unggah kode / `git pull --ff-only`, lalu `composer install --no-dev --optimize-autoloader --no-scripts` dan `php artisan package:discover --ansi`. Di hosting produksi `proc_open` dimatikan untuk PHP CLI, sehingga `composer install` tanpa `--no-scripts` gagal di `package:discover` dan situs tertahan di mode pemeliharaan (terjadi 15 Des 2026). Perintah deploy standar yang sudah terbukti (termasuk `php artisan down` dan `up`) ada di [`docs/LOG-DEPLOY-PRODUKSI.md`](docs/LOG-DEPLOY-PRODUKSI.md).
4. Cocokkan `.env` dengan `.env.example` (key baru), lalu `php artisan migrate --force`. Bila catatan rilis menyebut migrasi yang harus jalan **sebelum** kode baru aktif, ikuti urutan di catatan itu (rilis SEO: migrasi **dulu**, lihat [`docs/CHECKLIST-DEPLOY-SEO.md`](docs/CHECKLIST-DEPLOY-SEO.md) bagian 0).
5. `php artisan config:cache`, `route:cache`, `view:cache`.
6. Jalankan smoke test di atas (halaman daftar program tidak 500, pembayaran, program gratis langsung lunas) dan pastikan `APP_DEBUG=false`.
7. Bila rilis menyentuh akun/password: jalankan `users:audit-default-passwords` (lihat bagian PERINGATAN di atas).

Daftar lengkap langkah dan uji manual ada di [`docs/CHECKLIST-TIM.md`](docs/CHECKLIST-TIM.md).

### Peringatan paket wilayah (`azishapidin/indoregion`)

Berlaku setelah PR paket indoregion (#22) di-merge:

- **Jangan menjalankan `php artisan indoregion:publish`.** Perintah itu menimpa model `Province`, `Regency`, `District`, dan `Village` milik proyek dan menambah migrasi ganda. Paket cukup dipasang lewat `composer install`.
- Bila folder `vendor/` di-upload manual ke cPanel (tanpa `composer install` di server), sertakan juga `vendor/composer/autoload_files.php` dan `bootstrap/cache/packages.php` yang baru.

### Cron

Tambahkan di cPanel, *Cron Jobs*, tiap menit (cek path PHP dengan `which php`):

```
* * * * * cd /home/<user>/<folder-aplikasi> && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Cron ini menjalankan `payments:sync-pending` tiap 10 menit sebagai jaring pengaman status pembayaran.

Satu putaran `payments:sync-pending` dibatasi supaya banyak panggilan Midtrans yang lambat atau gagal tidak menumpuk: anggaran waktu 240 detik (`--detik`; pesanan baru tidak dimulai sesudahnya, sisanya dikerjakan putaran berikutnya; exit code tetap 0 dengan log warning) dan berhenti dengan exit code 1 serta log warning bila 5 panggilan gagal berturut-turut atau semua pesanan yang dicek gagal. Hanya putaran dengan exit code 1 yang tidak mencatat "terakhir berhasil" di `php artisan app:cek-jadwal`; bila peringatan itu muncul padahal cron benar, cari `payments:sync-pending dihentikan` atau `semua panggilan Midtrans gagal` di `storage/logs`. Pesanan yang gagal dicek dipindah ke belakang antrean.

### URL webhook dan API

| Fungsi | URL |
|---|---|
| Notifikasi Midtrans (isi di dashboard Midtrans, *Payment Notification URL*; di Production dipakai bersama LMS dan berisi dua alamat dipisah koma: tambahkan tanpa menimpa alamat LMS, lihat `docs/NOTIFIKASI-MIDTRANS-BERSAMA-LMS.md`) | `POST https://<domain>/api/payments/midtrans/notification` |
| Webhook LMS ke web utama (HMAC-SHA256) | `POST https://<domain>/api/webhooks/lms/course-update` |
| Validasi sertifikat (tercetak di QR) | `GET https://<domain>/sertifikat/validasi/{uuid}` |

URL di atas sudah terdaftar di sistem lain; **jangan diubah**.

### Susunan hosting

Aplikasi LSP (`lsp.trilogikaedutama.id`) berjalan di folder `public_html/lsp.trilogikaedutama.id` di dalam akun hosting web utama ini, dan `.htaccess` web utama mengecualikan folder itu dari aturan pengalihan ke `public/`. Folder LMS (`lms.trilogikaedutama.id`) juga ada di sana ([`docs/LOG-DEPLOY-PRODUKSI.md`](docs/LOG-DEPLOY-PRODUKSI.md)). Akibatnya, celah di salah satu dari ketiga aplikasi itu (web utama, LSP, LMS) berpotensi berdampak ke yang lain, dan isolasi hosting belum diputuskan pemilik (keterangan per 25 Desember 2026). `.htaccess` web utama hanya mengecualikan folder LSP, bukan LMS. Jangan menghapus atau menukar kedua folder itu saat deploy web utama.

## Menjalankan test

```bash
php artisan test
```

CI (GitHub Actions, `.github/workflows/tests.yml`) menjalankan seluruh test dan memeriksa gaya kode (Pint) untuk file PHP baru. CI hanya berjalan untuk Pull Request (sekali per push; run lama di PR yang sama dibatalkan otomatis) dan untuk push ke `main`, jadi cabang yang di-push tanpa PR belum diuji CI, dan PR yang berkonflik dengan `main` tidak diuji sampai konfliknya diselesaikan.

## Dokumentasi

| Dokumen | Isi |
|---|---|
| [`docs/AUDIT-KEAMANAN-2026-12-02.md`](docs/AUDIT-KEAMANAN-2026-12-02.md) | Laporan audit keamanan & kualitas kode |
| [`docs/TUGAS-DEVELOPER.md`](docs/TUGAS-DEVELOPER.md) | Rencana tugas per fase beserta status, aturan kerja, dan checklist deploy |
| [`docs/CHECKLIST-TIM.md`](docs/CHECKLIST-TIM.md) | Langkah deploy dan uji manual untuk tim |
| [`docs/LMS-WEBHOOK-HMAC.md`](docs/LMS-WEBHOOK-HMAC.md) | Kontrak webhook LMS dan contoh kode pengirim |
| [`docs/KONTRAK-APL-WEB-UTAMA.md`](docs/KONTRAK-APL-WEB-UTAMA.md) | Kontrak kiriman data peserta dari aplikasi LSP ke web utama (field, aturan penerimaan, kode jawaban, rotasi kunci); isinya sama dengan salinan di repo LSP |
| [`docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md`](docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md) | Integrasi FMS (pembayaran Midtrans menjadi invoice otomatis; kontrak FMS v1.2): prinsip desain, keputusan D1 sampai D15, keputusan CEO resmi #104 sampai #117 dan prasyarat go-live sisi web, database, backend, tampilan, tes wajib, di luar cakupan (fase 2 dan 3 belum dibangun) |
| [`docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md`](docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md) | Integrasi FMS (invoice otomatis; kontrak FMS v1.2): prasyarat go-live (#104 sampai #117), bukti webhook server Midtrans, teks email peserta ("Pendaftaran Anda terkonfirmasi", disetujui 31 Des 2026; keputusan CEO 1 Jan 2027: tanpa kalimat Uji Kompetensi, batas pelunasan H-1, alamat resmi), UI admin, hak akses, keputusan D1 sampai D15, pertanyaan hosting |
| [`docs/meta-pixel-guide.md`](docs/meta-pixel-guide.md), [`docs/meta-pixel-quickref.md`](docs/meta-pixel-quickref.md) | Panduan Meta Pixel |

## Aturan kerja singkat

1. Satu tugas = satu branch = satu Pull Request.
2. PR yang menyentuh pembayaran, promo, atau otorisasi wajib menyertakan feature test.
3. `env()` hanya boleh dipakai di folder `config/`.
4. Status pembayaran hanya diubah lewat `MidtransPaymentService` (atau admin secara manual).
5. Secret tidak boleh punya nilai default di kode dan tidak boleh ditulis ke log.
