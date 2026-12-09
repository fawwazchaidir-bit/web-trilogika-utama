# Runbook deploy cPanel (downtime ±1-2 menit)

Dipakai pertama kali untuk rilis gabungan PR #3-#37 (Desember 2026). Digladi penuh di MariaDB 10.11
dengan kondisi server lama (vendor berisi Debugbar, cache paket lama, data kurikulum ter-encode ganda):
situs tertutup 503 ±2 detik di gladi, rollback < 1 detik.

Prinsip:

- Kode baru disiapkan di `~/deploy-baru` (di luar `public_html`) selagi situs lama tetap melayani.
- Pergantian kode memakai `mv` folder (instan, satu filesystem), bukan ekstrak ZIP di atas folder live.
- Folder lama dipindah ke `~/deploy-lama-<waktu>`, tidak dihapus: rollback = `mv` balik.
- `.htaccess` root, `storage/`, `.env`, `public/storage`, dan folder subdomain (`lsp.*`, `lms.*`) tidak disentuh.

## Paket

Dibuat dari commit yang dirilis (`git archive`), lalu `composer install --no-dev --optimize-autoloader --no-scripts`,
folder `.git` di dalam `vendor/` dibuang, `bootstrap/cache/*.php`, `storage/`, `tests/` dibuang.

- `2-kode-aplikasi-v2.zip`: `app bootstrap config database resources routes artisan composer.* deploy`, ditambah **hanya** file
  `public/` yang berubah/baru sejak rilis sebelumnya (`git diff --name-only --diff-filter=AM <rilis-lama> <rilis-baru> -- public`).
  `public/` di server berisi upload admin (`public/image/...`) dan bisa saja punya file yang diedit langsung di server:
  membawa seluruh `public/` akan menimpanya diam-diam.
- `3-vendor.zip`: `vendor`

## A. Persiapan (situs tetap jalan)

1. Backup database (lihat perintah `mysqldump` di bawah) dan cek: `gunzip -t`, baris terakhir `-- Dump completed`,
   jumlah `CREATE TABLE` sama dengan `SHOW TABLES`.
2. Unggah ZIP ke `~/deploy-baru`, cocokkan `sha256sum`, ekstrak, hapus ZIP.
3. Cek: `grep -c Debugbar ~/deploy-baru/config/app.php` = 0.
4. Migrasi yang **aditif dan aman untuk kode lama** dijalankan lebih dulu dengan `--realpath --path=~/deploy-baru/...`.
   Rilis ini: dua migrasi SEO (`2026_12_06_*`).
   **Jangan** menjalankan `normalisasi_kurikulum_program_ter_encode_ganda` sebelum kode baru aktif:
   view lama (`show_program`) membaca kurikulum dengan `json_decode` kedua yang bergantung pada data ter-encode ganda.

Backup database (tanpa `<(...)`: CageFS tidak punya `/dev/fd`):

```bash
( umask 077; F=~/backup-deploy/.dbenv.tmp; grep -E '^DB_(HOST|PORT|DATABASE|USERNAME|PASSWORD)=' ~/public_html/.env > "$F"; set -a; . "$F"; set +a; rm -f "$F"; MYSQL_PWD="$DB_PASSWORD" mysqldump --single-transaction --quick --routines --triggers --no-tablespaces -h "${DB_HOST:-localhost}" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" "$DB_DATABASE" | gzip > ~/backup-deploy/db-$(date +%Y%m%d-%H%M).sql.gz; echo "mysqldump exit: ${PIPESTATUS[0]}" )
```

## B. Jendela pergantian (503 singkat)

```bash
cd ~/public_html && php artisan down --retry=60 --refresh=15
L=~/deploy-lama-$(date +%Y%m%d-%H%M); mkdir -p $L/bootstrap-cache
for d in app config routes resources database vendor; do mv ~/public_html/$d $L/ && mv ~/deploy-baru/$d ~/public_html/; done
mv ~/public_html/bootstrap/cache/*.php $L/bootstrap-cache/ 2>/dev/null; cp ~/public_html/bootstrap/app.php $L/bootstrap-app.php
[ -f ~/public_html/public/robots.txt ] && mv ~/public_html/public/robots.txt $L/
cp -a ~/deploy-baru/public/. ~/public_html/public/ && cp ~/deploy-baru/bootstrap/app.php ~/public_html/bootstrap/app.php && cp ~/deploy-baru/artisan ~/deploy-baru/composer.json ~/deploy-baru/composer.lock ~/public_html/
mkdir -p ~/public_html/storage/app/private ~/public_html/storage/app/purifier && cp ~/deploy-baru/deploy/storage-htaccess ~/public_html/storage/app/public/.htaccess
cd ~/public_html && php artisan migrate --force
php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
```

Catatan penting:

- `bootstrap/cache/packages.php` lama **wajib** dipindah sebelum perintah artisan apa pun di kode baru: isinya masih
  mendaftarkan provider Debugbar yang tidak ada di vendor `--no-dev`, sehingga artisan (termasuk `optimize:clear`) gagal boot.
- `public/` ditimpa (`cp -a`), bukan di-`mv`, supaya file yang hanya ada di server (upload lama, symlink `public/storage`) tetap ada.
- `public/robots.txt` statis lama dipindah: bila tetap ada, Apache menyajikannya dan rute `/robots.txt` dinamis (berisi `Sitemap:`) tidak pernah terpanggil.
- Sebelum pergantian, cocokkan `resources/` dan `public/` server dengan snapshot rilis lama (`md5sum -c --quiet`) supaya editan langsung di server tidak hilang.

## C. Setelah `up`

- Smoke test: beranda, katalog, detail program, `/daftar/{link}` (label QRIS "0,777% termasuk PPN"), login admin,
  `/sitemap.xml`, `/robots.txt`, satu pembayaran kecil sampai lunas.
- `php artisan payments:sync-pending` sekali, lalu pasang cron di cPanel.
  **Hosting produksi menonaktifkan `proc_open`**, sehingga `schedule:run` gagal (scheduler Laravel menjalankan
  setiap command lewat Symfony Process): log berisi *The Process class relies on proc_open*. Karena itu cron memanggil
  command-nya langsung, tiap 10 menit:
  `*/10 * * * * cd /home/<user>/public_html && /usr/local/bin/php artisan payments:sync-pending >> /dev/null 2>&1`
  Bila nanti ada jadwal baru di `app/Console/Kernel.php`, tambahkan juga sebagai cron langsung.
- `php artisan images:webp --dry-run`, lalu `php artisan images:webp`.
- Pantau `storage/logs/laravel.log` 30 menit pertama.

## D. Rollback kode (database tidak perlu di-restore)

Kode lama sudah diuji tetap jalan di atas skema baru.

```bash
cd ~/public_html && php artisan down
L=$(ls -d ~/deploy-lama-* | tail -1); mkdir -p ~/deploy-gagal
for d in app config routes resources database vendor; do mv ~/public_html/$d ~/deploy-gagal/ && mv $L/$d ~/public_html/; done
cp $L/bootstrap-app.php ~/public_html/bootstrap/app.php; [ -f $L/robots.txt ] && cp $L/robots.txt ~/public_html/public/; rm -f ~/public_html/bootstrap/cache/*.php
cd ~/public_html && php artisan up
```

## E. Setelah stabil (≥ 3 hari)

Hapus `~/deploy-lama-*`, `~/deploy-gagal`, `~/deploy-baru`. Backup database tetap disimpan di luar server.

---

## Catatan rilis 2: PR #38–#51 (9 Desember 2026)

Dijalankan 20:02, situs tertutup ±1 menit, 13 migrasi DONE (terlama 0,8 dtk), backfill pembayaran 1.419 pesanan / 861 baris.

Pelajaran yang dipakai untuk rilis berikutnya:

- **Vendor cukup dikirim selisihnya** bila `composer.lock` hanya menambah paket: zip `vendor/autoload.php`, `vendor/composer/` dan
  folder paket baru. Di server: `cp -a ~/public_html/vendor ~/deploy-baru/vendor`, lalu `unzip -o` selisihnya. Syarat: md5
  `vendor/composer/installed.php` di server sama dengan build lama (dicek sebelum mulai).
- **Folder baru di akar** (mis. `lang/`) dipindah ke `public_html` di jendela; rollback menghapusnya.
- **Isi server yang tidak ada di Git** (`database/seeders/backup`) disalin ke folder baru sebelum tukar. Cek dengan `comm -23` daftar
  file lama vs baru; hasil kosong = aman.
- **Jendela dimulai di menit berakhiran 1** (cron `payments:sync-pending` jalan tiap menit kelipatan 10 dan tidak mengenal mode
  pemeliharaan). Perintah tukar menolak jalan di menit lain.
- **Cek `crontab -l` setiap rilis.** Baris `payments:sync-pending` yang dipasang 7 Desember ternyata hilang dan baru terpasang lagi
  9 Desember. Cron yang wajib ada: `payments:sync-pending` (*/10), `audit:prune-auth` (02:10), `activitylog:clean` (02:20),
  `auth:clear-resets invites` (02:30).
- **Uji SMTP sebelum rilis** (`Mail::raw` lewat tinker). Akun `support@trilogikaedutama.id` di `.env` ternyata belum pernah dibuat,
  sehingga email Lupa Password tidak pernah terkirim sampai 9 Desember.
- **Registrasi Debugbar di `config/app.php`** masih ada di `main`; paket harus dibangun dari cabang yang sudah membuangnya
  (`grep -ci debugbar config/app.php` = 0).
- **Backfill pembayaran**: 73 pesanan "dulunya DP" (kelompok A 48 / Rp 93,1 jt nominal = DP program; kelompok C 25 / Rp 11,8 jt
  sekali bayar) masuk antrean Perlu Rekonsiliasi dan harus dicocokkan dengan rekap keuangan.
