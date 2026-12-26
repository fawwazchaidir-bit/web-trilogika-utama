# Checklist Deploy Produksi — Final

**Kode yang di-deploy:** `main` commit `f36ee0c` atau lebih baru. Commit ini memuat PR #3–#35, kecuali #23 yang ditutup. CI hijau, 1.106 test lolos.
**Menggantikan:** `docs/CHECKLIST-DEPLOY-PR-3-25.md` (di `main`) dan bagian *Checklist Deploy* di `docs/TUGAS-DEVELOPER-BACKLOG-PASCA-MERGE.md`. Dokumen ini satu-satunya pegangan saat deploy.

Penanda: **[WAJIB]** tidak boleh dilewati · **[CEK]** verifikasi · **[KEPUTUSAN]** butuh keputusan manajemen.

> Bila PR #1/#2 (audit keamanan) **belum pernah** di-deploy ke produksi, jalankan juga bagian B dan C di `docs/CHECKLIST-TIM.md` (migrasi sertifikat lama, sanitasi konten HTML, audit pesanan).

---

## 0. Syarat Go / No-Go

Deploy **ditunda** bila salah satu baris bertanda ❌ belum beres. Status per 4 Desember 2026: keputusan manajemen dan Midtrans sudah lengkap; tinggal pekerjaan developer (baris 5–6).

| # | Syarat | Penanggung jawab | Status |
|---|---|---|---|
| 1 | Tarif QRIS sesuai kontrak (MDR 0,7% + PPN 11%, sudah dikonfirmasi manajemen) | Finance | ✅ |
| 2 | Midtrans mengonfirmasi biaya MDR QRIS **boleh dibebankan ke pembeli** (biaya layanan QRIS tetap ditagih) | Finance | ✅ |
| 3 | QRIS murni (`other_qris`) aktif di dashboard Midtrans **produksi** | Finance / Developer | ✅ |
| 4 | Daftar resmi program gratis (Rp0) disetujui. **Serahkan daftarnya ke developer** untuk langkah 1a. | CEO / Marketing | ✅ |
| 5 | Pemeriksaan data bagian 1 sudah bersih | Developer | ❌ |
| 6 | Uji di staging (salinan database produksi, MySQL) sudah lolos bagian 3–6 | Developer | ❌ |

---

## 1. H-1: Backup & Pemeriksaan Data (di database produksi, hanya baca)

- [ ] **[WAJIB] Backup database penuh.** Minimal tabel: `programs`, `program_schedules`, `pesan_programs`, `pesertas`, `e_sertifs`, `sertifikat_kompetensis`, `schemas`, `users`, `fb_messages`. Simpan di luar server.

### 1a. [WAJIB] Program Rp0: tinjau dan bereskan SEBELUM deploy

Setelah deploy, program aktif berharga 0 = **pendaftar langsung lunas tanpa bayar**. Program lama yang Rp0 hanya karena harga LMS tidak terkirim tidak bisa dibedakan otomatis.

```sql
SELECT p.id, p.title, p.harga, p.harga_dp, p.status, p.lms_course_id,
       p.created_at, p.updated_at,
       COUNT(pp.id) AS jumlah_pesanan
FROM programs p
LEFT JOIN pesan_programs pp ON pp.id_program = p.id AND pp.deleted_at IS NULL
WHERE p.deleted_at IS NULL
  AND (p.harga IS NULL OR p.harga <= 0)
GROUP BY p.id, p.title, p.harga, p.harga_dp, p.status, p.lms_course_id, p.created_at, p.updated_at
ORDER BY p.status, (p.lms_course_id IS NULL), p.updated_at DESC;
```

- [ ] Program **ada** di daftar resmi gratis (syarat 0.4): biarkan.
- [ ] Program **tidak ada** di daftar: isi harga yang benar lewat admin, atau **nonaktifkan** sampai harganya jelas.
- [ ] Program dari LMS (`lms_course_id` terisi): cocokkan harga dengan dashboard LMS.
- Harga NULL dan negatif sudah otomatis ditolak saat pendaftaran, tidak perlu tindakan, tetapi sebaiknya tetap diisi.

### 1b. [WAJIB] DP lebih mahal dari harga penuh

Data lama bisa menyimpan `harga_dp` bawaan 500.000 pada program yang harganya lebih murah. Pendaftar yang memilih DP akan ditagih lebih mahal dari harga penuh.

```sql
SELECT id, title, harga, harga_dp FROM programs
WHERE deleted_at IS NULL AND harga > 0 AND harga_dp > harga;
```

- [ ] Untuk setiap baris: turunkan `harga_dp` lewat admin (atau isi 0 bila program tidak menerima DP). Hasil query harus 0.

### 1c. [CEK] Meta SEO terlalu panjang

Form admin kini membatasi meta title 60 dan meta description 160 karakter. Program lama yang melebihi batas akan **gagal disimpan** saat diedit.

```sql
SELECT id, title, CHAR_LENGTH(meta_title) AS pjg_title, CHAR_LENGTH(meta_description) AS pjg_desc
FROM programs
WHERE deleted_at IS NULL
  AND (CHAR_LENGTH(meta_title) > 60 OR CHAR_LENGTH(meta_description) > 160);
```

- [ ] Catat daftarnya. Pendekkan setelah deploy, saat program diedit.

### 1d. [WAJIB] Sebelum migrasi foreign key sertifikat

```sql
-- Nama constraint harus persis:
--   e_sertifs_program_id_foreign, e_sertifs_schema_id_foreign,
--   sertifikat_kompetensis_program_id_foreign, sertifikat_kompetensis_schema_id_foreign
SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('e_sertifs', 'sertifikat_kompetensis')
  AND REFERENCED_TABLE_NAME IS NOT NULL;

-- Data yatim: keempatnya harus 0
SELECT COUNT(*) FROM e_sertifs e LEFT JOIN programs p ON p.id = e.program_id WHERE e.program_id IS NOT NULL AND p.id IS NULL;
SELECT COUNT(*) FROM e_sertifs e LEFT JOIN schemas s ON s.id = e.schema_id WHERE e.schema_id IS NOT NULL AND s.id IS NULL;
SELECT COUNT(*) FROM sertifikat_kompetensis k LEFT JOIN programs p ON p.id = k.program_id WHERE k.program_id IS NOT NULL AND p.id IS NULL;
SELECT COUNT(*) FROM sertifikat_kompetensis k LEFT JOIN schemas s ON s.id = k.schema_id WHERE k.schema_id IS NOT NULL AND s.id IS NULL;
```

- [ ] Nama constraint cocok **dan** keempat hitungan 0. Bila tidak: **jangan deploy**, laporkan ke developer.

### 1e. [CEK] Kurikulum ter-encode ganda (catat angkanya)

```sql
SELECT COUNT(*) FROM programs
WHERE kurikulum IS NOT NULL
  AND JSON_TYPE(kurikulum) = 'STRING'
  AND CASE WHEN JSON_VALID(JSON_UNQUOTE(kurikulum))
           THEN JSON_TYPE(JSON_UNQUOTE(kurikulum)) IN ('ARRAY', 'OBJECT')
           ELSE 0 END;
```

- [ ] Angka sebelum migrasi: ______ (sesudah migrasi harus 0).

---

## 2. `.env` Produksi

Wajib terisi:

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`
- [ ] `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION=true` (kosong = aplikasi menolak jalan)
- [ ] `PESERTA_API_KEY` (kunci LMS), `LMS_WEBHOOK_SECRET` (kosong = endpoint terkait menjawab 401)
- [ ] `APL_API_KEY`: kosong = kiriman LSP 401; isi hanya saat menyalakan integrasi LSP (`docs/DEPLOY.md` repo LSP)
- [ ] `CACHE_DRIVER` bukan `array`
- [ ] `TRUSTED_PROXIES` kosong, kecuali situs berada di belakang Cloudflare/proxy

Baru di rilis ini:

- [ ] `PAYMENT_QRIS_MDR`, `PAYMENT_VAT_RATE`: **tidak perlu diisi** bila tarif = default (0,007 dan 0,11). Bila diisi, tulis sebagai **pecahan** (`0.007`), bukan persen (`0.7`). Tarif efektif ≥ 10% sengaja membuat semua halaman daftar error 500.
- [ ] `SEED_*_PASSWORD`: tidak perlu. **Jangan jalankan `--seed` di produksi.**

---

## 3. Deploy Kode & Migrasi

Jalankan di jam sepi.

```bash
php artisan down

# Kode terbaru dari main (git pull origin main, atau unggah), lalu:
composer install --no-dev --optimize-autoloader

php artisan migrate:status
php artisan migrate --pretend      # baca dulu, harus 4 migrasi di bawah
php artisan migrate --force

php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

php artisan up
```

- [ ] **[WAJIB] `composer install` dijalankan di server.** Ada paket baru `azishapidin/indoregion`. Bila `vendor/` diunggah manual, sertakan juga `vendor/composer/autoload_files.php` dan `bootstrap/cache/packages.php`.
- [ ] **[WAJIB] Jangan jalankan `php artisan indoregion:publish`.** Perintah itu menimpa model wilayah milik proyek.
- [ ] `migrate --pretend` menampilkan **4** migrasi berikut:

| # | Migrasi | Efek | Bisa dibalik? |
|---|---|---|---|
| 1 | `2026_12_03_110000_add_payment_type_to_pesan_programs_table` | Tambah kolom `payment_type` (jenis pembayaran aktual dari Midtrans) | Ya |
| 2 | `2026_12_03_110000_normalisasi_kurikulum_program_ter_encode_ganda` | **Menulis ulang** `programs.kurikulum` yang ter-encode ganda | **Tidak**, rollback = restore backup |
| 3 | `2026_12_03_110000_ubah_fk_sertifikat_ke_restrict` | 4 foreign key sertifikat menjadi `ON DELETE RESTRICT` (hapus program/skema tidak lagi ikut menghapus sertifikat). Mengunci tabel sertifikat sebentar. | Ya |
| 4 | `2026_12_04_100000_ubah_instansi_fb_messages_nullable` | Kolom `fb_messages.instansi` boleh kosong | Ya |

- [ ] Bila migrasi 3 gagal di tengah, tabel bisa tertinggal tanpa FK: jalankan lagi query 1d sebelum mengulang, dan **jangan `php artisan up`** sebelum beres.

---

## 4. Sekali Jalan Setelah Deploy

- [ ] **[WAJIB] Amankan akun bawaan seeder lama.** Password lama pernah tertulis di repo, jadi harus dianggap bocor.
  1. `php artisan users:audit-default-passwords --all`. Bisa memakan beberapa menit; bcrypt memang lambat, itu bukan error.
  2. Bila ada temuan: `php artisan users:audit-default-passwords --all --rotate`. Password baru hanya dicetak **sekali**, jadi simpan langsung di password manager.
  3. **Hapus sesi login lama**: kosongkan `storage/framework/sessions` (driver `file`) atau tabel `sessions` (driver `database`).
  4. Ulangi langkah 1. Hasilnya harus bersih.
- [ ] **[CEK] Cron aktif tiap menit:** `* * * * * cd <folder-aplikasi> && php artisan schedule:run >> /dev/null 2>&1`. Cron ini menjalankan `payments:sync-pending` tiap 10 menit sebagai jaring pengaman status pembayaran.
- [ ] **[CEK] URL webhook tidak berubah** (jangan diubah di dashboard):
  - Midtrans: `POST https://<domain>/api/payments/midtrans/notification`
  - LMS: `POST https://<domain>/api/webhooks/lms/course-update`

---

## 5. Verifikasi Data

- [ ] Query 1e sekarang menghasilkan **0**.
- [ ] `SHOW CREATE TABLE e_sertifs;` dan `SHOW CREATE TABLE sertifikat_kompetensis;` menampilkan `ON DELETE RESTRICT` untuk `program_id` dan `schema_id`.
- [ ] Query 1a dan 1b hasilnya sesuai yang sudah dibereskan (tidak ada program Rp0 di luar daftar resmi, tidak ada DP > harga).
- [ ] `storage/logs/laravel.log` tidak memuat error baru. Warning *belum dikonfigurasi* menyebut nama variabel yang masih kosong (`APL_API_KEY`, `PESERTA_API_KEY`, atau `LMS_WEBHOOK_SECRET`). Warning `APL_API_KEY` kosong wajar selama integrasi LSP belum dinyalakan; warning hanya muncul saat ada permintaan ke endpoint terkait.

---

## 6. Smoke Test Manual

### Pembayaran & harga (prioritas tertinggi)

- [ ] Buka satu halaman `/daftar/{link}` program berbayar: **tidak error 500**. Label QRIS menampilkan "+ 0,777% termasuk PPN".
- [ ] Biaya layanan QRIS: program Rp1.000.000 → **Rp7.831**; Rp2.500.000 → **Rp19.578** (tarif default).
- [ ] Bayar satu pesanan QRIS kecil sampai lunas. Popup Midtrans hanya menampilkan QRIS, total di popup = total di form, status otomatis lunas, dan `payment_type` terisi.
- [ ] Bayar satu pesanan transfer bank: biaya Rp4.440, status otomatis lunas.
- [ ] Daftar dengan kode promo + QRIS: biaya di form = di popup = di database.
- [ ] Program gratis (Rp0): label "Gratis" di detail, katalog, dan form; opsi DP tidak muncul; pendaftar **langsung lunas tanpa popup Midtrans**, tanpa biaya layanan.
- [ ] Promo 100% pada program berbayar: langsung lunas tanpa popup Midtrans.
- [ ] Program tanpa harga: tampil "Belum ditetapkan", pendaftaran ditolak.
- [ ] Form admin: harga negatif ditolak; DP lebih besar dari harga ditolak; simpan program harga 0 membuat DP otomatis 0.
- [ ] Program nonaktif / jadwal sudah lewat: tidak bisa didaftar.

### Admin & keamanan

- [ ] Admin biasa: hapus peserta yang punya sertifikat terbit → ditolak. Super-admin → boleh.
- [ ] Admin biasa: tombol Edit aktif untuk sertifikat **draft**, nonaktif untuk sertifikat **terbit**.
- [ ] Super-admin: edit sertifikat dari LMS (predikat "LULUS") tanpa mengubah predikat → tersimpan, predikat tetap "LULUS".
- [ ] Hapus program/skema yang punya sertifikat → ditolak (sertifikat tidak ikut terhapus).
- [ ] Laporan referral & cashback: urutkan setiap kolom, tidak error.
- [ ] Pesan error ke admin tidak memuat detail teknis (nama tabel, SQL).
- [ ] `/sertif-dummy` → 404.

### Fitur baru program (BL-3 s.d. BL-7)

- [ ] Edit program: ganti cover → cover baru tampil, file lama terhapus.
- [ ] Edit program: isi meta title & description → muncul di `<title>` dan `<meta name="description">` halaman detail program (cek lewat *View Page Source*).
- [ ] Edit program: tambah bagian/materi kurikulum → tampil di halaman detail. Program dengan kurikulum lama tidak berubah bila builder tidak disentuh.
- [ ] Meta Pixel ID program berisi selain angka → ditolak form.
- [ ] (Bila ada akses LMS staging) Dua kursus LMS berjudul sama → dua program dengan link berbeda, tidak error.

### Pelacakan iklan

- [ ] Meta Pixel: `InitiateCheckout` tidak terkirim untuk pesanan Rp0, terkirim normal untuk pesanan berbayar (cek dengan Meta Pixel Helper).

---

## 7. Pemantauan 2 Minggu Pertama

Jalankan **setiap pagi**. Setiap pendaftar gratis pada program di luar daftar resmi = data harga yang lolos; segera perbaiki harga programnya.

```sql
SELECT pp.created_at, p.id AS program_id, p.title, pp.nama, pp.email
FROM pesan_programs pp
JOIN programs p ON p.id = pp.id_program
WHERE pp.status = 'paid_full'
  AND COALESCE(pp.harga, 0) + COALESCE(pp.admin_fee, 0) = 0
  AND pp.created_at >= CURDATE() - INTERVAL 1 DAY
ORDER BY pp.created_at DESC;
```

Setelah 1–2 minggu, Finance mencocokkan export pesanan dengan laporan settlement Midtrans:
- [ ] Selisih biaya layanan per transaksi QRIS ≤ Rp2.
- [ ] Tidak ada transaksi `gopay` / `shopeepay` dari pilihan QRIS (kolom `payment_type`).

---

## 8. Rollback

| Masalah | Tindakan |
|---|---|
| Kode bermasalah | Semua PR di-merge sebagai merge commit, jadi bisa di-revert per PR di `main`, lalu deploy ulang. Bila darurat: deploy ulang commit produksi sebelumnya. |
| Migrasi 1, 3, atau 4 | `php artisan migrate:rollback --step=N` (urut terbalik). Untuk migrasi 3, cek `SHOW CREATE TABLE` dulu. |
| Migrasi 2 (kurikulum) | Tidak bisa dibalik: restore tabel `programs` dari backup. |
| Tarif QRIS salah | Perbaiki `.env`, lalu `php artisan config:cache`. Pesanan yang sudah dibuat tidak dihitung ulang. |
| Program Rp0 ternyata berbayar | Nonaktifkan program, isi harga, tinjau pendaftar gratis dari query bagian 7. |

---

## 9. Setelah Deploy Stabil

- [ ] Hapus branch PR yang sudah di-merge di GitHub. **Jangan** hapus `main` dan `claude/epic-volta-mwvc1q`.
- [ ] Tindak lanjut kecil (PR baru, tidak menghambat deploy ini):
  - `PricingService::quote`: DP hanya berlaku bila `harga_dp < harga`. Pengaman kode untuk data 1b.
  - Validasi `harga` sebagai bilangan bulat rupiah (Midtrans hanya menerima rupiah bulat).
  - BL-8 item 5: batas nominal QRIS, setelah Finance mendapat angka dari Midtrans.
  - Kuota jadwal (`program_schedules.quota`) belum ditegakkan saat pendaftaran.
- [ ] Aktifkan proteksi branch `main` (butuh GitHub Pro): wajib PR, wajib CI hijau, tanpa force-push.

---

> **Catatan penggabungan:** bagian di atas = checklist deploy final untuk PR #3–#35. Lampiran A di bawah = langkah tambahan per PR perbaikan fitur eksisting (ditulis developer di masing-masing PR). Saat deploy kode terbaru, kerjakan keduanya.

# Lampiran A — Perbaikan Fitur Eksisting (PR #42–#50, audit 2026-12-07)

Dokumen ini dikumpulkan per PR perbaikan (`docs/TUGAS-DEVELOPER-PERBAIKAN-FITUR-EKSISTING.md`). Setiap PR menambah bagiannya sendiri. Langkah dasar deploy (Midtrans, cron, `.env` lengkap) ada di `README.md` bagian *Deploy ke cPanel* dan `docs/CHECKLIST-TIM.md`.

Penanda: **[WAJIB]** tidak boleh dilewati · **[CEK]** verifikasi · **[OPSIONAL]** boleh ditunda.

---

## PR-7 · S13 — Log dirotasi harian dan hanya mencatat warning ke atas

Penyebab: `LOG_CHANNEL=stack` memakai channel `single` (satu file `storage/logs/laravel.log` tanpa batas) dan `LOG_LEVEL=debug` mencatat semuanya, termasuk notifikasi Midtrans dan sinkron pembayaran tiap 10 menit. Kuota disk cPanel bisa penuh, lalu sesi dan upload gagal sehingga situs error.

Kode sudah mengubah channel `stack` menjadi `daily` (rotasi per hari, file lama dihapus otomatis setelah 14 hari) dan `.env.example` menjadi `LOG_CHANNEL=daily`, `LOG_LEVEL=warning`. **File `.env` produksi tidak ikut berubah dari kode**, jadi langkah di bawah wajib dikerjakan manual.

Langkah produksi (bisa dikerjakan hari ini juga, tanpa menunggu deploy kode):

- [ ] **[WAJIB]** Cek ukuran log saat ini: `ls -lh storage/logs/` dan `df -h` (atau lihat kuota disk di cPanel).
- [ ] **[WAJIB]** Ubah `.env` produksi:
  ```
  LOG_CHANNEL=daily
  LOG_LEVEL=warning
  ```
- [ ] **[WAJIB]** `php artisan config:clear` (bila memakai cache konfigurasi: lanjutkan `php artisan config:cache`).
- [ ] **[WAJIB]** Arsipkan atau hapus `storage/logs/laravel.log` lama bila besar. Rotasi harian hanya membuat dan menghapus file berpola `laravel-YYYY-MM-DD.log`; file `laravel.log` lama **tidak** dihapus otomatis. Contoh arsip: `gzip -c storage/logs/laravel.log > ~/laravel-$(date +%F).log.gz && : > storage/logs/laravel.log`.
- [ ] **[CEK]** Setelah ada trafik, `storage/logs/` berisi `laravel-<tanggal hari ini>.log`, dan tidak ada lagi pertumbuhan pada `laravel.log`.

Dampak yang perlu diketahui tim:

- Nama file log berubah menjadi `storage/logs/laravel-YYYY-MM-DD.log`. Dokumen lama (`docs/CHECKLIST-TIM.md`, `docs/CHECKLIST-DEPLOY-PR-3-25.md`, `docs/LMS-WEBHOOK-HMAC.md`) yang menyebut `storage/logs/laravel.log` kini berarti file harian itu.
- Dengan `LOG_LEVEL=warning`, baris level `info` seperti *Midtrans notification diproses* dan *LMS Enrollment Success* **tidak lagi tercatat**. Untuk memverifikasi satu transaksi riil, cukup lihat status pesanan (`paid_*`) dan riwayat pembayarannya (kolom `payment_synced_at` hanya penanda percobaan sinkron terakhir, termasuk yang gagal). Bila perlu menelusuri sementara, set `LOG_LEVEL=info`, `php artisan config:clear`, lalu kembalikan ke `warning` setelah selesai.
- Peringatan konfigurasi (mis. *API key server-to-server belum dikonfigurasi (APL_API_KEY kosong)*, *(PESERTA_API_KEY kosong)*, atau *LMS_WEBHOOK_SECRET belum dikonfigurasi*; peringatan `APL_API_KEY` kosong wajar selama integrasi LSP belum dinyalakan) dan error tetap tercatat karena levelnya warning ke atas.
- Retensi 14 hari diatur di `config/logging.php` (`channels.daily.days`).

---

## PR-7 · R6 — Admin yang juga punya role alumni (pengecekan data, opsional)

Kode: setelah login, admin/super-admin selalu masuk ke `/dashboard` (bukan `/alumni`) walau masih memegang role `alumni`, dan promosi alumni tidak lagi menambah role `alumni` ke akun admin/super-admin. Role `alumni` yang **sudah telanjur** menempel pada akun admin tidak dihapus otomatis.

- [ ] **[OPSIONAL]** Lihat akun admin yang masih punya role alumni (tidak berbahaya, hanya untuk dirapikan lewat menu kelola user bila diinginkan). Sintaks MySQL (backslash pada nama kelas digandakan):
  ```sql
  SELECT u.id, u.email
  FROM users u
  JOIN model_has_roles mhr ON mhr.model_id = u.id AND mhr.model_type = 'App\\Models\\User'
  JOIN roles r ON r.id = mhr.role_id
  GROUP BY u.id, u.email
  HAVING SUM(r.name IN ('admin', 'super-admin')) > 0 AND SUM(r.name = 'alumni') > 0;
  ```

---

## PR-7 · R16 — Perbaikan kecil (tanpa migrasi)

Tidak ada migrasi dan tidak ada variabel `.env` baru. Yang perlu dicek setelah deploy:

- ~~[CEK] `LMS_API_URL` terisi benar (mis. `https://<domain-lms>/api/v1`). Tombol *Copy Semua* di `/admin/enrollment` kini menulis `Silakan login di: <asal LMS_API_URL>` (skema + host, tanpa path `/api/v1`), bukan `APP_URL` web utama. Bila halaman login LMS bukan di akar domainnya, beri tahu developer.~~ **Digantikan** oleh bagian *LMS · T-2..T-5* di bawah: tombol *Copy Semua* sudah dihapus (diganti kartu alamat login dan tombol *Copy Pesan untuk Peserta*), dan alamat login kini `<asal LMS_API_URL>/login` atau `LMS_LOGIN_URL`. Yang tetap berlaku dari butir ini: `LMS_API_URL` harus terisi benar, dan alamat tidak pernah memakai `APP_URL` web utama.
- [ ] **[CEK]** Form lead Meta (`/meta/sukses`) kini menolak `fbads_id` yang tidak ada (422). Halaman iklan yang sudah dihapus dari admin tidak bisa lagi menerima lead; ini disengaja.
- [ ] **[CEK]** Klik tombol status sertifikasi (Diterima / Tidak Diterima) dan tombol status pesan Facebook di admin tetap berfungsi. Id yang tidak ada kini menjawab 404, bukan 500.
- [ ] **[CEK]** Judul artikel atau portofolio lebih dari 255 karakter kini ditolak dengan pesan validasi (dulu 500 di MySQL).
- [ ] Urutan katalog `/programs` dan `/category-program/*` kini stabil antar-halaman (tiebreaker `id`); tidak ada perubahan tampilan.
- [ ] Panggilan ke LMS (enroll, reset password, daftar course) kini dibatasi 15 detik. Bila LMS sering lambat dari 15 detik, admin melihat pesan *Tidak dapat terhubung ke LMS* dan bisa mengulang.

---

## LMS · T-2..T-5 — Tanpa password plaintext, alamat login `/login`, pesan admin sesuai kode LMS, XSS tombol konfirmasi

Satu PR (`LMS: hapus password plaintext, URL login /login, pesan admin, XSS tombol konfirmasi (T-2..T-5)`). **Tidak ada migrasi.** Latar: jawaban Tim LMS 8 Des 2026, lihat `docs/KOORDINASI-TIM-LMS.md` bagian *Hasil konfirmasi Tim LMS*; kontrak API ada di `docs/TUGAS-DEVELOPER-LMS.md` (L-3, L-5); spesifikasi tugas di `docs/TUGAS-DEVELOPER-LMS-T2-T4.md`.

Yang berubah:

- **T-4 (keamanan).** Website tidak pernah lagi membaca atau menampilkan password dari LMS. `LmsService` membuang kunci pembawa rahasia (`credentials`, `password`, dan bentuk lain seperti `pwd`, `pass`, `kata_sandi`, `secret`, `token`, `api_key`) di kedalaman mana pun dari respons `enroll` dan `reset-password`, jadi LMS lama yang masih mengirimnya tidak berdampak. Blok *Kredensial User Baru*, tombol *Copy Semua*, header `Cache-Control: no-store` halaman enrollment, dan semua kode terkaitnya dihapus. Log gagal hanya mencatat kode status, tidak lagi body respons; pesan LMS (dipotong 200 karakter) hanya ikut dicatat untuk kode 422, karena pesan kode lain bisa berupa galat mentah yang menyisipkan data akun.
- **T-4 (pesan).** Pesan sukses enroll mengikuti `data.is_new_user`: *Akun LMS baru dibuat untuk … Tautan atur password dikirim ke email peserta*, *… sudah punya akun LMS dan sudah didaftarkan ke kursus*, atau (LMS belum mengirim field itu) *… berhasil didaftarkan ke LMS*. Enroll kini tercatat di log aktivitas dengan event `enroll_lms` (berhasil dan gagal, tanpa password dan tanpa isi respons).
- **T-2.** Alamat login peserta = `<asal LMS_API_URL>/login`, atau `LMS_LOGIN_URL` bila diisi (hanya URL `http`/`https` yang punya host; nilai lain diabaikan). Halaman `/admin/enrollment` menampilkan kartu *Alamat login LMS untuk peserta* dengan tombol Copy, dan setiap peserta yang sudah *Enrolled* punya tombol *Copy Pesan untuk Peserta* (teks siap kirim, **tanpa password**).
- **T-3.** Pesan admin sesuai kode LMS: 401 *API key tidak cocok*, 422 pesan dari LMS (maks. 200 karakter, tampil sebagai teks), 429 *Coba lagi N menit lagi* (dari `retry_after`), 5xx/timeout tetap pesan lama. Reset password yang berhasil kini berbunyi *Permintaan berhasil. Tautan atur password dikirim ke email … (bisa butuh beberapa menit)*, bukan lagi *berhasil direset*.
- **T-5.** Tombol konfirmasi *Enroll* dan *Reset Password* tidak lagi bisa dibajak nama/email peserta berisi tanda kutip dan kode JS.

Langkah deploy:

1. [ ] **[WAJIB]** Deploy kode. Tidak ada migrasi.
2. [ ] **[OPSIONAL]** Isi `LMS_LOGIN_URL` di `.env` produksi **hanya** bila halaman login LMS bukan `<domain LMS_API_URL>/login`. Kosongkan bila sama.
3. [ ] **[WAJIB]** `php artisan config:cache && php artisan view:clear`
4. [ ] **[WAJIB]** Pembersihan salinan lama di server (sekali saja, setelah kode baru aktif). Jalankan dari akar aplikasi:
   ```bash
   cd ~/public_html
   grep -l 'credentials' storage/framework/sessions/* 2>/dev/null | xargs -r rm
   grep -n '"password"' storage/logs/*.log    # harus kosong; bila ada, hapus baris/berkas terkait
   ```
   Perintah pertama untuk `SESSION_DRIVER=file`; admin yang sesinya terhapus cukup login ulang. Bila baris kedua menemukan sesuatu, hapus berkas log harian yang memuatnya (log lama dirotasi: `storage/logs/laravel-YYYY-MM-DD.log`, juga cek `laravel.log` lama) dan jangan menyalin isinya ke chat atau tiket.
5. [ ] **[CEK]** Uji di produksi dengan **satu** pesanan uji: klik *Enroll* → muncul *Akun LMS baru dibuat untuk …* → email *Atur password* dari LMS diterima → login lewat alamat di kartu info berhasil. Lalu klik *Reset Password* pada peserta itu → muncul *Permintaan berhasil. Tautan atur password dikirim …* → email tautan diterima. Pastikan halaman tidak menampilkan password sama sekali.
6. [ ] **[CEK]** Klik *Copy Pesan untuk Peserta* pada baris itu, tempel di catatan: teks berisi nama, alamat login `/login`, email, dan petunjuk atur password; tidak ada password.
7. [ ] **[CEK]** Menu *Log Aktivitas* (super-admin) memuat event `enroll_lms` untuk enroll uji tadi.

Catatan:

- Bila Tim LMS belum men-deploy perubahan kontrak (field `data.is_new_user` dan `retry_after`), website tetap berfungsi: pesan sukses enroll menjadi *… berhasil didaftarkan ke LMS* dan pesan 429 memakai *beberapa menit*.
- Teks *Copy Pesan untuk Peserta* memuat **nama yang diisi bebas oleh pendaftar** di form publik. Baris spasi dan baris baru sudah dipadatkan sehingga tidak bisa menyisipkan baris palsu, tetapi isi nama tetap ikut. Baca pesan sebelum mengirimnya: bila nama berisi tautan atau ajakan klik, jangan kirim apa adanya (ganti nama di pesan, atau hubungi developer).
- Tombol *Copy* memakai API clipboard peramban; pada halaman yang bukan HTTPS (atau peramban yang menolaknya) teks dipilih lewat kotak di atas tabel supaya bisa disalin manual dengan Ctrl+C.
- Akun peserta lama yang password awalnya pernah tampil (L-6) ditangani Tim LMS setelah persetujuan CEO; tidak termasuk PR ini. Aktivasi secret webhook (T-1) juga di luar PR ini.
