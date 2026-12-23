# Log Deploy Produksi: trilogikaedutama.id

Catatan setiap deploy ke server produksi (cPanel, folder `~/public_html`). Entri terbaru di atas.

**Perintah deploy standar** (sejak 15 Des 2026, server terhubung ke repo `fawwazchaidir-bit/web-trilogika-utama`):

```bash
cd ~/public_html && php artisan down && git pull --ff-only && composer install --no-dev --optimize-autoloader --no-scripts && php artisan package:discover --ansi && php artisan migrate --force && php artisan route:cache && php artisan config:cache && php artisan view:clear && php artisan cache:clear && php artisan up && git log --oneline -1 && echo DEPLOY_SELESAI
```

- `--no-scripts` + `php artisan package:discover` wajib: `proc_open` dimatikan untuk PHP CLI di hosting ini, sehingga skrip Composer gagal.
- Selalu backup database sebelum deploy yang memuat migrasi.
- Bila `git pull --ff-only` gagal: ada file yang diedit langsung di server. Jangan dipaksa; cek dulu dengan `git status`.

---

## 24 Des 2026 (sekitar 05:30 WIB) · `6bf53d9` · PR #66 dan #68

**Isi:** integrasi FMS fase 1 (#66, fitur **mati**) dan FMS lanjutan (#68): cron tanpa `proc_open`, eskalasi galat, isi email DP/kwitansi, email tersamar, retensi payload 90 hari.

**Prasyarat yang dicek (D15, 23 Des 2026):**

| Item | Hasil |
|---|---|
| PHP CLI | 8.2.37 |
| Database | MariaDB 10.11.20, `innodb_default_row_format` = dynamic (syarat indeks `event_id` terpenuhi) |
| IP keluar server | `103.247.8.79` (didaftarkan di allowlist kredensial FMS; **belum dikonfirmasi tetap** ke hosting) |
| Jam server | Sinkron (selisih hitungan detik) |
| `memory_limit` / `max_execution_time` CLI | 256M / 0 (tanpa batas) |
| `proc_open` CLI | Mati (`false`) |
| Cron sebelum deploy | Hanya antrean LMS; **`schedule:run` web utama belum pernah terpasang** |

**Langkah:**
1. Backup database: `~/backup-db-pra-fms-2026-12-23-*.sql`.
2. Deploy standar dari `dd449f0` ke `6bf53d9` (fast-forward).
3. Migrasi: `2026_12_20_100000_add_midtrans_transaksi_to_pembayaran_pesanan_table` (21 ms), `2026_12_20_100100_create_fms_outbox_tables` (62 ms).
4. Cron web utama dipasang (cron LMS tidak diubah):
   ```
   * * * * * cd /home/trij1168/public_html && /usr/local/bin/ea-php82 artisan schedule:run >> /dev/null 2>&1
   ```

**Verifikasi:**
- Dari luar: beranda, `/programs`, `/contact`, `/sitemap.xml` 200; `/admin/pembayaran/sinkron-fms` dan `/admin/modul` mengarah ke login; Meta Pixel tetap `758391903238163`.
- `php artisan app:cek-jadwal` (24 Des, 05:41 WIB): `proc_open tersedia: tidak`, mode `in-process`; `payments:sync-pending` terakhir berhasil 05:40:04 WIB. Command FMS tertahan `when()` (fitur mati), sesuai rencana. Command harian (02:10–02:40 WIB) belum pernah berjalan saat dicek.

**Dampak:** `payments:sync-pending` (jaring pengaman webhook Midtrans) berjalan **untuk pertama kalinya** di produksi, tiap 10 menit. Fitur FMS (`FMS_ENABLED`, `FMS_EMAIL_ENABLED`) tetap `false`.

**Tindak lanjut:**
- [ ] Cek ulang `php artisan app:cek-jadwal` setelah 02:40 WIB: keempat command harian harus tercatat berhasil.
- [ ] Konfirmasi ke hosting bahwa IP keluar `103.247.8.79` tetap.
- [ ] Go-live FMS mengikuti keputusan #104 (sesudah tutup buku Januari 2027), setelah PR #67, persiapan sisi FMS/Finance, dan uji staging.

---

## 15 Des 2026 · `1660e69` lalu `dd449f0` · PR #56 sampai #65

**Isi:** PR #56 sampai #64 (#55 sudah live sebelumnya; LMS T-2..T-5, LMS T-2..T-5, Pendaftar Manual, tombol ON/OFF Surat, audit pesanan lunas lama, urutan draft sertifikat/surat, dashboard jadwal minggu ini, dan lainnya), lalu #65 (Debugbar tidak didaftarkan eksplisit).

**Perubahan cara deploy:**
- Sebelumnya git server terhubung ke repo mantan developer (`susant096/trilogikaedutama.id`) dan kode disalin manual. Remote diganti ke `fawwazchaidir-bit/web-trilogika-utama` memakai deploy key baca-saja `~/.ssh/trilogika_deploy` (alias SSH `github-trilogika`).
- Kunci lama `trilogika_key` diarsipkan ke `~/backup-deploy/kunci-lama-susant096/`; blok `Host *` dihapus dari `~/.ssh/config` (alias LSP dan LMS tetap).
- Versi live sebelum deploy terverifikasi = `b6d7112` (#55) + satu edit manual `config/app.php` (Debugbar dihapus), yang lalu diperbaiki permanen lewat #65.

**Langkah dan kejadian:**
1. Backup: `~/backup-db-2026-12-15-0830.sql` (3,9 MB) dan `~/backup-web-2026-12-15-0830.tar.gz` (1,8 GB, terverifikasi utuh).
2. Arahkan git ke `main` tanpa menghapus file (`git symbolic-ref` + `git reset` mixed + `git checkout -- .`), bukan `reset --hard`, supaya gambar unggahan yang tidak ada di repo tidak terhapus.
3. `composer install` gagal di `package:discover` karena `proc_open` mati; web sempat 503 (maintenance) beberapa menit. Diatasi dengan `--no-scripts` + `php artisan package:discover`.
4. Migrasi: `2026_12_13_100000_add_kolom_pendaftar_manual_to_pesan_programs_table`.
5. File sisa dihapus: `check_roles.php`, `htaccess`, `.DS_Store`, CSS cadangan Mazer.
6. Sinkron ke `dd449f0` (#65) dengan `git checkout -- config/app.php && git pull --ff-only`; `git status` bersih.

**Verifikasi:** halaman publik 200, `/admin/modul` dan `/admin/pesan-program/create` mengarah ke login, `/check_roles.php` 404, Meta Pixel `758391903238163`.

**Catatan:** folder `lms.trilogikaedutama.id/` dan `lsp.trilogikaedutama.id/` di dalam `public_html` adalah aplikasi lain (subdomain), jangan dihapus. Repo LMS masih milik `susant096/lms.trilogikaedutama` (tindak lanjut terpisah).

---

## Sebelum 15 Des 2026

- Meta Pixel: `META_PIXEL_ID` produksi diganti dari ID contoh `1234567890123456` ke `758391903238163`, lalu `config:clear` + `config:cache`.
- Deploy PR #38 sampai #55 dilakukan dengan menyalin kode (sebelum server terhubung ke repo ini); versi live terverifikasi lewat penanda halaman publik dan perbandingan file pada 15 Des.
