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

- Seeder membuat beberapa akun contoh (super-admin, admin, guest); kredensialnya ada di `database/seeders/UserSeeder.php`. **Seeder hanya untuk lokal. Jangan jalankan `--seed` di produksi.**
- Sebagian seeder membaca berkas backup di `database/seeders/backup/` (tidak ikut Git). Bila berkasnya tidak ada, langkah itu dilewati.
- Di lokal tanpa HTTPS, jika login tidak bertahan, set `SESSION_SECURE_COOKIE=false` di `.env`.
- Aset front-end sudah ikut repo (`public/mazer`), tidak perlu `npm install` untuk menjalankan situs.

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
| `PESERTA_API_KEY` | Ya | Endpoint `/api/peserta/*` dan `/api/lms/*` menjawab 401; website lain tetap jalan |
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
# 1. Backup database, lalu unggah kode / git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
cp deploy/storage-htaccess storage/app/public/.htaccess   # proteksi folder upload
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Setelah itu:

- Pastikan gambar di `/storage/...` dan `/image/...` tetap tampil, dan file uji `.php` di folder itu menjawab 403.
- Smoke test: daftar program murah, bayar, status berubah lunas otomatis.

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

### URL webhook dan API

| Fungsi | URL |
|---|---|
| Notifikasi Midtrans (isi di dashboard Midtrans, *Payment Notification URL*) | `POST https://<domain>/api/payments/midtrans/notification` |
| Webhook LMS ke web utama (HMAC-SHA256) | `POST https://<domain>/api/webhooks/lms/course-update` |
| Validasi sertifikat (tercetak di QR) | `GET https://<domain>/sertifikat/validasi/{uuid}` |

URL di atas sudah terdaftar di sistem lain; **jangan diubah**.

## Menjalankan test

```bash
php artisan test
```

CI (GitHub Actions, `.github/workflows/tests.yml`) menjalankan seluruh test dan memeriksa gaya kode (Pint) untuk file PHP baru.

## Dokumentasi

| Dokumen | Isi |
|---|---|
| [`docs/AUDIT-KEAMANAN-2026-12-02.md`](docs/AUDIT-KEAMANAN-2026-12-02.md) | Laporan audit keamanan & kualitas kode |
| [`docs/TUGAS-DEVELOPER.md`](docs/TUGAS-DEVELOPER.md) | Rencana tugas per fase beserta status, aturan kerja, dan checklist deploy |
| [`docs/CHECKLIST-TIM.md`](docs/CHECKLIST-TIM.md) | Langkah deploy dan uji manual untuk tim |
| [`docs/LMS-WEBHOOK-HMAC.md`](docs/LMS-WEBHOOK-HMAC.md) | Kontrak webhook LMS dan contoh kode pengirim |
| [`docs/meta-pixel-guide.md`](docs/meta-pixel-guide.md), [`docs/meta-pixel-quickref.md`](docs/meta-pixel-quickref.md) | Panduan Meta Pixel |

## Aturan kerja singkat

1. Satu tugas = satu branch = satu Pull Request.
2. PR yang menyentuh pembayaran, promo, atau otorisasi wajib menyertakan feature test.
3. `env()` hanya boleh dipakai di folder `config/`.
4. Status pembayaran hanya diubah lewat `MidtransPaymentService` (atau admin secara manual).
5. Secret tidak boleh punya nilai default di kode dan tidak boleh ditulis ke log.
