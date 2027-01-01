# Checklist Deploy Produksi — Gabungan PR #3–#25

> **Digantikan `docs/CHECKLIST-DEPLOY-FINAL.md`.** Sebutan `PESERTA_API_KEY` untuk APL di dokumen ini sudah tidak berlaku; kiriman LSP memakai `APL_API_KEY`.

Dasar: `main` commit `0a2d12f` = semua PR #3–#25 (kecuali #23 yang ditutup) **ditambah #26 (BL-1a) dan #27 (BL-1b), keduanya sudah ter-merge**. Test di `main`: 1.017 lolos, 0 gagal.
Dokumen ini hanya memuat **yang baru** dari batch ini. Langkah dasar deploy (Midtrans, cron, `.env` lengkap) ada di `README.md` bagian *Deploy ke cPanel* dan `docs/CHECKLIST-TIM.md`.

> Bila PR #1/#2 belum pernah di-deploy ke produksi, jalankan juga bagian B dan C di `docs/CHECKLIST-TIM.md` (migrasi sertifikat lama, sanitasi konten HTML, audit pesanan).

Penanda: **[WAJIB]** tidak boleh dilewati · **[CEK]** verifikasi · **[KEPUTUSAN]** perlu keputusan manajemen.

---

## 0. Sebelum deploy (hari sebelumnya / jam sepi)

- [ ] **[WAJIB] Backup database penuh.** Tiga migrasi di bawah mengubah struktur dan menulis ulang data. Minimal pastikan tabel `programs`, `e_sertifs`, `sertifikat_kompetensis`, `pesan_programs` ikut ter-backup.
- [ ] **[WAJIB] Uji dulu di staging dengan MySQL** (salinan data produksi). Migrasi FK belum pernah dijalankan di MySQL, hanya diuji lewat SQL yang dihasilkan. Langkah: jalankan seluruh bagian 2 di staging, lalu bagian 5.
- [x] **[WAJIB] PR #26 (BL-1a) sudah ter-merge ke `main`** (`fac64ad`, CI hijau). Menutup celah uang: harga program negatif (salah ketik admin atau data lama) tidak lagi menjadi akses gratis, di pendaftaran maupun di form admin. Pastikan commit yang di-deploy sudah memuat merge ini.
- [x] **BL-1b (PR #27) juga sudah ter-merge:** label "Gratis", opsi DP disembunyikan untuk program gratis, `harga_dp` otomatis 0 saat harga 0, harga yang dibulatkan ke Rp0 ditolak, harga negatif dikunci di form daftar. Tidak ada lagi syarat BL-1 yang tertunda.
- [x] **Tarif QRIS: sudah dikonfirmasi manajemen** (MDR 0,7%, PPN 11% atas biaya MDR, sama dengan default aplikasi). Rumus biaya layanan: `ceil(harga × r / (1 − r))`, r = MDR × (1 + PPN) = 0,00777, dihitung dari harga setelah diskon. Bila Finance menemukan kontrak berbeda, isi `PAYMENT_QRIS_MDR` dan `PAYMENT_VAT_RATE` di `.env` (nilai salah = rugi per transaksi atau menagih berlebih).
- [ ] **[CEK] Terapkan `.env` produksi sebelum menjalankan artisan** (lihat bagian 1).
- [ ] Beri pengumuman maintenance singkat bila perlu. Migrasi FK mengunci tabel sertifikat sebentar saat `ALTER TABLE`.

---

## 1. `.env` produksi

Wajib terisi (aplikasi menolak jalan atau fitur mati bila kosong):

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`
- [ ] `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION=true` (kosong = aplikasi menolak jalan)
- [ ] `PESERTA_API_KEY`, `LMS_WEBHOOK_SECRET` (kosong = endpoint terkait 401)
- [ ] `CACHE_DRIVER` bukan `array`

Baru di batch ini:

- [ ] `PAYMENT_QRIS_MDR` dan `PAYMENT_VAT_RATE` — hanya bila kontrak berbeda dari default (0,007 dan 0,11). Format desimal, bukan persen.
- [ ] `SEED_SUPERADMIN_PASSWORD`, `SEED_ADMIN_PASSWORD`, `SEED_GUEST_PASSWORD` — hanya perlu bila seeder akan dijalankan. **Jangan jalankan `--seed` di produksi.**
- [ ] Setelah mengubah `.env`: `php artisan config:clear` lalu `config:cache` (ada di langkah deploy).

---

## 2. Deploy kode dan migrasi

```bash
# 1. Mode maintenance (opsional)
php artisan down

# 2. Kode terbaru (git pull origin main), lalu:
composer install --no-dev --optimize-autoloader

# 3. Lihat migrasi yang akan jalan SEBELUM menjalankannya
php artisan migrate:status
php artisan migrate --pretend

# 4. Jalankan
php artisan migrate --force

# 5. Cache
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

php artisan up
```

- [ ] **[WAJIB] `composer install` dijalankan di server.** PR #22 menambah paket `azishapidin/indoregion`. Bila `vendor/` diunggah manual, sertakan juga `vendor/composer/autoload_files.php` dan `bootstrap/cache/packages.php`.
- [ ] **[WAJIB] Jangan jalankan `php artisan indoregion:publish`.** Perintah itu menimpa model `Province`/`Regency`/`District`/`Village` dan menambah migrasi ganda.
- [ ] `migrate --pretend` menampilkan tiga migrasi baru berikut, berurutan menurut nama:

| Urutan | Migrasi | Efek | Risiko |
|---|---|---|---|
| 1 | `2026_12_03_110000_add_payment_type_to_pesan_programs_table` | Tambah kolom `payment_type` | Rendah |
| 2 | `2026_12_03_110000_normalisasi_kurikulum_program_ter_encode_ganda` | **Menulis ulang** `programs.kurikulum` yang ter-encode ganda | Sedang, data berubah. **Tidak bisa dibalik** (rollback = restore backup) |
| 3 | `2026_12_03_110000_ubah_fk_sertifikat_ke_restrict` | `ALTER TABLE` 4 foreign key menjadi `ON DELETE RESTRICT` | Sedang, mengunci tabel sebentar. DDL MySQL tidak transaksional |

Ketiganya ber-timestamp sama dan urutannya jatuh ke alfabet. Tidak saling bergantung, jadi aman.

**Sebelum migrasi 2** (catat angkanya, sesudah migrasi harus 0):

```sql
SELECT COUNT(*) FROM programs
WHERE kurikulum IS NOT NULL
  AND JSON_TYPE(kurikulum) = 'STRING'
  AND CASE WHEN JSON_VALID(JSON_UNQUOTE(kurikulum))
           THEN JSON_TYPE(JSON_UNQUOTE(kurikulum)) IN ('ARRAY', 'OBJECT')
           ELSE 0 END;
```

**Sebelum migrasi 3** (pastikan nama constraint sama dengan di produksi, bila beda migrasi gagal):

```sql
SHOW CREATE TABLE e_sertifs;
SHOW CREATE TABLE sertifikat_kompetensis;
-- harus memuat: e_sertifs_program_id_foreign, e_sertifs_schema_id_foreign,
--               sertifikat_kompetensis_program_id_foreign, sertifikat_kompetensis_schema_id_foreign
```

Bila migrasi 3 gagal di tengah, tabel bisa tertinggal tanpa FK. Jalankan `SHOW CREATE TABLE` lagi sebelum mengulang.

---

## 3. Sekali jalan setelah deploy

- [ ] **[WAJIB] Amankan akun bawaan seeder lama.** Password lama tertulis di repo dan harus dianggap bocor.
  1. `php artisan users:audit-default-passwords` — laporan akun yang masih memakai password default.
  2. `php artisan users:audit-default-passwords --all` — periksa seluruh user. Bisa beberapa menit di tabel besar, jalankan di luar jam sibuk.
  3. `php artisan users:audit-default-passwords --rotate` (atau `--all --rotate`) — password baru dicetak **sekali**. Simpan di password manager.
  4. **Hapus sesi login lama**: kosongkan `storage/framework/sessions` (driver `file`) atau tabel `sessions` (driver `database`). `--rotate` tidak menghapusnya.
  5. Ulangi langkah 1, harus melaporkan tidak ada akun bermasalah.
- [ ] **Program LMS berharga Rp0 (ditinjau manusia, tanpa tindakan kode).** Keputusan manajemen: harga 0 yang dikirim eksplisit = program gratis, dan program lama yang Rp0 diselesaikan secara manual. Program lama yang Rp0 karena harga tidak terkirim tidak bisa dibedakan otomatis dari yang memang gratis. Tinjau daftar ini oleh tim program/Finance:
  ```sql
  SELECT id, title, harga, status, created_at FROM programs
  WHERE harga = 0 AND status = 'active' AND deleted_at IS NULL;
  ```
  Isi harga yang benar lewat admin untuk program yang seharusnya berbayar. Selama masih Rp0, pendaftar langsung lunas tanpa bayar.
- [ ] **[CEK] Cron aktif**: `* * * * * cd <folder-aplikasi> && php artisan schedule:run >> /dev/null 2>&1` (menjalankan `payments:sync-pending` tiap 10 menit).
- [ ] **[CEK] Webhook dan URL tidak berubah** (jangan diubah di dashboard):
  - Midtrans: `POST https://<domain>/api/payments/midtrans/notification`
  - LMS: `POST https://<domain>/api/webhooks/lms/course-update`

---

## 4. Verifikasi data

- [ ] Query kurikulum di bagian 2 sekarang menghasilkan **0**.
- [ ] Halaman detail satu program yang punya kurikulum menampilkan daftar bagian dengan benar.
- [ ] `SHOW CREATE TABLE e_sertifs` dan `sertifikat_kompetensis` menampilkan `ON DELETE RESTRICT` untuk `program_id` dan `schema_id`.
  Di **MariaDB** klausa itu tidak ditulis (RESTRICT adalah default): yang benar adalah constraint `program_id`/`schema_id` **tanpa** `ON DELETE CASCADE`. Diuji di MariaDB 10.11 pada 2026-12-07: migrasi lolos dan hapus program bersertifikat ditolak.
- [ ] `storage/logs/laravel.log` bersih dari error baru. Warning *belum dikonfigurasi* berarti `PESERTA_API_KEY` atau `LMS_WEBHOOK_SECRET` masih kosong.

---

## 5. Smoke test manual

Pembayaran dan harga (prioritas tinggi, menyangkut uang):

- [ ] Buka satu halaman `/daftar/{link}` setelah `config:cache`. Bila tarif QRIS di `.env` salah, **semua** halaman daftar bisa error 500.
- [ ] Pilih QRIS pada program Rp1.000.000 (default MDR 0,7% + PPN 11%): biaya layanan **Rp7.831**. Program Rp2.500.000: **Rp19.578**. Bila `.env` memakai tarif lain, hitung ulang dengan `ceil(harga × r / (1 − r))`, r = MDR × (1 + PPN).
- [ ] Bayar satu pesanan QRIS kecil sampai lunas. Di dashboard Midtrans, biaya layanan yang ditagih harus ≥ potongan MDR + PPN.
- [ ] Pendaftaran program berbayar via transfer bank: status berubah lunas otomatis.
- [ ] Pendaftaran program gratis (Rp0, termasuk dengan kode promo 100%): langsung lunas, tanpa popup Midtrans.
- [ ] Program gratis (harga 0): label "Gratis" di detail, katalog, dan form daftar; opsi DP tidak muncul; simpan program dengan harga 0 membuat `harga_dp` jadi 0.
- [ ] Program tanpa harga (NULL): form menampilkan "Belum ditetapkan" dan pendaftaran ditolak.
- [ ] **Catatan untuk admin (BL-1a):** edit program lama yang `harga_dp`-nya (default 500.000) lebih besar dari `harga` akan gagal simpan sampai `harga_dp` diturunkan. Untuk program gratis (harga 0) ini sudah otomatis teratasi oleh BL-1b (#27); `harga_dp` jadi 0 saat disimpan.
- [ ] Program berharga negatif (uji di staging): pendaftaran ditolak dengan "Harga program ini belum ditetapkan", dan form admin menolak harga negatif.
- [ ] Program nonaktif dan jadwal yang sudah lewat atau berstatus bukan `open`: tidak muncul di form, dan POST langsung ditolak (404).

Admin dan keamanan:

- [ ] Admin biasa tidak bisa hapus peserta yang punya sertifikat terbit (403 dengan pesan umum). Super-admin bisa.
- [ ] Admin biasa tidak bisa ubah atau hapus sertifikat terbit (403). Super-admin bisa.
- [ ] Hapus program atau skema yang punya sertifikat ditolak, bukan ikut menghapus sertifikat.
- [ ] Tabel Kode Promo, Cashback, dan Surat tampil normal. Kolom nama dan email tidak membocorkan data lain.
- [ ] Webhook LMS dengan payload tanpa `status` atau `title`: dijawab 422, bukan 500.
- [ ] Meta Pixel: `InitiateCheckout` tidak terkirim pada pesanan Rp0, dan terkirim normal pada pesanan berbayar.
- [ ] Login memakai password baru hasil `--rotate`.

---

## 6. Rollback

| Masalah | Tindakan |
|---|---|
| Kode bermasalah | Revert merge commit yang bermasalah di `main` (merge commit, bukan squash, jadi bisa di-revert per PR), deploy ulang |
| Migrasi 1 (`payment_type`) | `php artisan migrate:rollback --step=1` bila sendirian, atau restore backup |
| Migrasi 2 (kurikulum) | Tidak bisa dibalik. Restore dari backup (tabel `programs`) |
| Migrasi 3 (FK) | `php artisan migrate:rollback --step=1` mengembalikan `ON DELETE CASCADE`. Cek `SHOW CREATE TABLE` dulu |
| Tarif QRIS salah | Perbaiki `PAYMENT_QRIS_MDR` / `PAYMENT_VAT_RATE`, lalu `config:cache`. Pesanan yang sudah dibuat dengan tarif salah tidak dihitung ulang |

---

## 7. Setelah deploy stabil

- [ ] Hapus 19 branch PR yang sudah ter-merge dari GitHub (daftar nama ada di percakapan sesi). Jangan hapus `main` dan `claude/epic-volta-mwvc1q`.
- [ ] Backlog non-blokir ada di `docs/TUGAS-DEVELOPER-BACKLOG-PASCA-MERGE.md` (branch `claude/epic-volta-mwvc1q`). BL-1a (#26) dan BL-1b (#27) sudah ter-merge. Berikutnya BL-2 dst.
- [ ] Temuan kecil yang belum dikerjakan: kuota jadwal (`program_schedules.quota`) belum ditegakkan, dan jadwal bawaan LMS ber-`end_time` +10 tahun.
