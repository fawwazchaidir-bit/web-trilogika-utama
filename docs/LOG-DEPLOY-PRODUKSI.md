# Log Deploy Produksi: trilogikaedutama.id

Catatan setiap deploy ke server produksi (cPanel, folder `~/public_html`). Entri terbaru di atas.

**Perintah deploy standar** (sejak 15 Des 2026, server terhubung ke repo `fawwazchaidir-bit/web-trilogika-utama`):

```bash
cd ~/public_html && php artisan down && git pull --ff-only && composer install --no-dev --optimize-autoloader --no-scripts && php artisan package:discover --ansi && php artisan migrate --force && php artisan route:cache && php artisan config:cache && php artisan view:clear && php artisan cache:clear && php artisan up && git log --oneline -1 && echo DEPLOY_SELESAI
```

- `--no-scripts` + `php artisan package:discover` wajib: `proc_open` dimatikan untuk PHP CLI di hosting ini, sehingga skrip Composer gagal.
- Selalu backup database sebelum deploy yang memuat migrasi.
- Bila `git pull --ff-only` gagal: ada file yang diedit langsung di server. Jangan dipaksa; cek dulu dengan `git status`.
- `php artisan cache:clear` juga menghapus catatan "Terakhir berhasil" milik `app:cek-jadwal` (kunci cache `jadwal:terakhir:*`). Sesudah deploy, semua command tampil "belum pernah" sampai berjalan lagi; ini bukan tanda cron mati. Untuk memeriksa command harian (02:10–02:40 WIB), jalankan `app:cek-jadwal` pada hari yang sama sebelum deploy berikutnya.

---

## 1 Jan 2027 · `6ee791e` · PR #82, #83, #84

**Isi:**
- #82: dokumen (log deploy `d8c3b9e` dan instruksi keputusan CEO PR #80/#81), tanpa perubahan perilaku.
- #83: tahun hak cipta di footer situs, footer lama, dan panel admin memakai `now()->year` (berganti sendiri tiap 1 Januari WIB).
- #84: workflow CI (`push` hanya `main`, branch PR diuji lewat `pull_request`, run lama dibatalkan); tidak menyentuh server.

**Langkah:** perintah deploy standar, tanpa migrasi, tanpa backup database (tidak ada migrasi). Versi sebelumnya `d8c3b9e`. Keluaran: `6ee791e4 (HEAD -> main, origin/main, origin/HEAD)`, `DEPLOY_SELESAI`.

**Verifikasi live (dari server):** `/`, `/programs`, `/login` semuanya 200; footer beranda memuat `© 2027`.

**Cek jadwal (terverifikasi 1 Jan 2027, 20:20 WIB):** `php artisan app:cek-jadwal`: `proc_open` tidak tersedia, mode jadwal in-process. `payments:sync-pending` terakhir berhasil 2027-01-01 20:20:05 WIB (0 menit sebelum pengecekan). Perintah harian (02:10 sampai 02:40 WIB) tampil "belum pernah" karena catatannya terhapus `cache:clear`, bukan tanda cron mati; periksa lagi setelah 02:40 WIB sebelum deploy berikutnya. Empat perintah FMS (`fms:kirim-outbox`, `fms:kirim-email`, `fms:periksa-status`, `fms:cocokkan-outbox`) "Lolos filter: tidak" karena FMS masih dimatikan; `fms:prune` "ya" (sesuai desain).

---

## 1 Jan 2027 · `d8c3b9e` · PR #78, #79, #80, #81

**Isi:**
- #78: dokumen (APL_API_KEY vs PESERTA_API_KEY), tanpa perubahan perilaku.
- #79: Kebijakan Privasi bagian 4, paragraf penyimpanan data di luar Indonesia (Malaysia dan Google), tanggal diperbarui 27 Des 2026.
- #80: email FMS "Pendaftaran Anda terkonfirmasi" (tampilan berlogo, status kepesertaan, tanpa kalimat Uji Kompetensi, batas pelunasan H-1). **Saklar tetap mati** (`FMS_EMAIL_ENABLED=false`), jadi belum ada email yang terkirim.
- #81: alamat resmi "Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291" di footer, Kontak, Profil Lembaga, kop surat PDF, dan JSON-LD (keputusan CEO 1 Jan 2027).

**Langkah:** perintah deploy standar, tanpa migrasi. Versi sebelumnya `2d76015`. Keluaran: `Application is now live`, `d8c3b9e5 (HEAD -> main, origin/main)`, `DEPLOY_SELESAI`.

**Verifikasi live (dari luar):** `/`, `/contact`, `/profil-lembaga`, `/privacy-policy` semuanya 200, memuat "Ontoseno", dan tidak memuat "Jl. Kabupaten" atau "Jalan Kabupaten". JSON-LD beranda: `streetAddress` = "Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping".

**Catatan:**
- PDF surat dirender ulang saat diunduh, jadi surat lama kini tampil dengan kop beralamat baru (isi dan nomor surat tetap).
- Sebelum `FMS_EMAIL_ENABLED=true`: `.env` produksi harus berisi `FMS_EMAIL_PELUNASAN_HARI=1` (atau baris itu dihapus) dan `APP_URL=https://trilogikaedutama.id`.
- Di luar kode (pemilik): perbarui alamat di Google Business Profile (penanda peta halaman Kontak mengikuti profil ini), Instagram, dan direktori lain.

---

## 26 Des 2026 (siang, sekitar 12:20 WIB) · Verifikasi sesudah deploy PR #75: cek jadwal dan sapuan ulang · tanpa perubahan kode

**Cek jadwal:** `php artisan app:cek-jadwal --periksa` kode keluar 0. `payments:sync-pending` terakhir berhasil 12:10:03 WIB (9 menit sebelum pengecekan). Perintah harian (02:10 sampai 02:40 WIB) tampil "belum pernah" karena `cache:clear` saat deploy (lihat catatan di atas), bukan tanda cron mati; FMS "tidak" lolos filter karena mati (`fms:prune` tetap "ya"). Periksa perintah harian lagi sesudah 02:45 WIB pada 27 Des.

**Sapuan ulang sesudah deploy** (hanya mengisi `payment_synced_at`; tidak mengubah status pesanan):

| Perintah | Hasil | Kode keluar |
|---|---|---|
| `payments:sync-pending --hours=2160 --limit=200` | Dicek 14: `not_found` 14 | 0 |
| `payments:sync-pending --hours=8760 --limit=200` | Dicek 75: `not_found` 75 | 0 |

Keduanya lengkap: jauh di bawah `--limit`, tanpa pesan anggaran habis atau dihentikan. Tidak ada `paid`, `pending`, `needs_review`, `amount_mismatch`, atau `error`, jadi **tidak ada pesanan menunggu dalam 1 tahun terakhir yang sudah lunas di Midtrans**. Ini sejalan dengan sapuan pagi (dua pesanan lunas sudah ditangani); jawaban `paid` dan `canceled` dari Midtrans pada sapuan pagi juga menunjukkan server key produksi yang terpasang. Seleksinya sama dengan A-0.3: pesanan gratis, manual, terhapus-lunak, atau yang sudah punya baris pembayaran Midtrans tidak dicek. Sapuan ini tidak mencakup pesanan yang lebih tua dari 1 tahun (sapuan pagi memakai 26280 jam).

**Belum diverifikasi** (hanya bisa dilakukan pemilik atau operator):
- [ ] `SELECT COUNT(*) FROM pesan_programs WHERE order_id LIKE 'TRX-%' OR order_id LIKE 'BDL-%';` harus 0.
- [ ] *View notification history* di dashboard Midtrans: pesanan LMS yang dibayar sesudah deploy punya entri alamat website utama 200 `ignored: not a web order`; pesanan website punya entri 200 `OK` (`result` `paid` atau `already_paid`). Ini sekaligus menjawab apakah isian dashboard berisi dua alamat dipisah koma memang mengirim ke kedua alamat (lihat catatan "belum terverifikasi" di entri pagi).
- [ ] `grep -h "signature tidak valid" ~/public_html/storage/logs/laravel-*.log | tail -5` sebaiknya kosong atau sangat sedikit.

Tindak lanjut lain (uji transaksi nyata, tim LMS, Tandai batal pesanan `not_found`) tetap di entri pagi.

---

## 26 Des 2026 (siang) · `2d76015` · PR #75

**Isi:** webhook Midtrans menjawab 200 `ignored: not a web order` untuk kode pesanan LMS (`TRX-`/`BDL-`) setelah tanda tangan sah, tanpa kueri dan tanpa API; tanda tangan salah tetap 403. Runbook `docs/NOTIFIKASI-MIDTRANS-BERSAMA-LMS.md`. Tanpa migrasi.

**Langkah:** deploy standar dari `275290f` ke `2d76015` (fast-forward). `migrate`: "Nothing to migrate". `DEPLOY_SELESAI`.

**Verifikasi dari luar:** beranda dan `/programs` 200; `POST /api/payments/midtrans/notification` tanpa isi dijawab 403 (tanda tangan tidak sah), sesuai rencana.

**Tindak lanjut:** sama dengan entri insiden di bawah (uji transaksi nyata di web utama dan LMS, Tandai batal 155 pesanan, cek command harian `app:cek-jadwal`).

---

## 26 Des 2026 (pagi) · Insiden: notifikasi Midtrans tidak sampai · tanpa perubahan kode

**Gejala:** transaksi tertunda di web utama dan LMS; ada pembayaran yang lunas di Midtrans tetapi tetap "menunggu" di sistem.

**Penyebab:** web utama menerima notifikasi di `POST /api/payments/midtrans/notification` dan **tidak** mengirim override/append notification URL per transaksi (`RequestSnapToken` tidak memakai `Config::$overrideNotifUrl`/`$appendNotifUrl`), jadi sepenuhnya bergantung pada isian Notification URL di dashboard Midtrans, yang belum menunjuk ke alamat itu. Cron `payments:sync-pending` (aktif sejak 24 Des) hanya menjangkau pesanan 72 jam terakhir.

**Kondisi sebelum perbaikan** (pesanan `process_full`/`process_dp` ber-`order_id`, bukan gratis/manual): ≤72 jam 0; 3–30 hari 1; 30–90 hari 19; >90 hari 179 (nilai tagihan, bukan uang diterima).

**Perbaikan:**
1. Backup: `~/backup-db-pra-sapu-2026-12-26-0814.sql` (4,1 MB).
2. Sapu manual `php artisan payments:sync-pending --hours=26280 --limit=200` (satu putaran): **199 dicek → `paid` 2, `canceled` 42, `not_found` 155.**
3. Dua pesanan yang ternyata lunas (id 1011, webinar Mei 2026, Rp 99.000; id 1236, Demi Chef Juli 2026, Rp 2.000.000) kini tercatat lunas dengan tanggal bayar sebenarnya (omzet Mei dan Juli bertambah). Kedua peserta sudah ditangani manual oleh tim.
4. Dashboard Midtrans: Notification URL diisi `https://trilogikaedutama.id/api/payments/midtrans/notification,https://lms.trilogikaedutama.id/api/midtrans/callback` (diubah pemilik).

**Catatan:** web utama menjawab 200 "Order not found, ignored" untuk notifikasi pesanan milik aplikasi lain, jadi notifikasi LMS yang masuk ke web utama tidak mengubah data dan tidak memicu retry. Dukungan dua alamat dipisah koma pada isian **dashboard** belum terverifikasi (yang resmi mendukung banyak alamat adalah header per transaksi `X-Append-Notification`/`X-Override-Notification`).

**Tindak lanjut:**
- [ ] Uji satu transaksi nyata di web utama dan satu di LMS: status harus lunas dalam hitungan detik. Bila tidak, dashboard diisi satu alamat (web utama) dan LMS mengirim `X-Override-Notification` per transaksi.
- [ ] Tim LMS memastikan `/api/midtrans/callback` menjawab 200 untuk pesanan yang bukan miliknya, dan menjalankan sapu yang setara di LMS.
- [ ] Super-admin menekan "Tandai batal" di dashboard untuk 155 pesanan `not_found` (dicek ke Midtrans dulu, data tidak dihapus).

---

## 26 Des 2026 (sekitar 07:50 WIB) · `275290f` · PR #67, #70, #71, #72, #73

**Isi (semua tanpa migrasi; fitur FMS tetap mati):**
- #70: batas waktu curl `fetchStatus` Midtrans 5 detik koneksi / 10 detik total.
- #67: kontrak FMS v1.2 (`fraudStatus`, katalog 18 alasan), K6 (`capture` dengan fraud `challenge`/`deny` ditahan, `FRAUD_BELUM_ACCEPT`), pencatatan keputusan CEO 24 Des (K2–K6).
- #71: `payments:sync-pending` dibatasi per putaran (anggaran 240 detik, berhenti setelah 5 gagal beruntun atau semua gagal dengan exit code 1, pesanan gagal digeser ke belakang antrean).
- #72: galat Midtrans sementara di jalur FMS (pencocok dan "Bangun ulang") ditunda, tidak lagi disimpulkan "tidak ada id transaksi".
- #73: dokumentasi kontrak APL dengan LSP (`docs/KONTRAK-APL-WEB-UTAMA.md`) dan komentar di `routes/api.php` (tanpa perubahan route). Di-merge langsung oleh pemilik; isinya diperiksa setelah deploy: hanya dokumen dan komentar.

**Langkah:** deploy standar dari `6bf53d9` ke `275290f` (fast-forward). `migrate`: "Nothing to migrate".

**Verifikasi:**
- `DEPLOY_SELESAI`, aplikasi live kembali.
- `php artisan app:cek-jadwal` tepat sesudah deploy: semua "belum pernah" (catatan terhapus `cache:clear`, lihat catatan di atas). Dicek ulang beberapa menit kemudian: `payments:sync-pending` berhasil **08:00:03 WIB**, mode `in-process`, tanpa peringatan.

**Tindak lanjut:**
- [ ] Jalankan `php artisan app:cek-jadwal` besok siang (sebelum deploy apa pun): `audit:prune-auth`, `activitylog:clean`, `auth:clear-resets`, dan `fms:prune` harus tercatat berhasil sekitar 02:10–02:40 WIB. Belum pernah terverifikasi karena kedua deploy terakhir menghapus catatannya.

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

**Isi:** PR #56 sampai #64 (#55 sudah live sebelumnya; LMS T-2..T-5, Pendaftar Manual, tombol ON/OFF Surat, audit pesanan lunas lama, urutan draft sertifikat/surat, dashboard jadwal minggu ini, dan lainnya), lalu #65 (Debugbar tidak didaftarkan eksplisit).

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
