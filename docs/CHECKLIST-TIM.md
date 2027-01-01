# Checklist Tim — Deploy Fase 0 + 1 + 2

**Disusun:** 3 Desember 2026
**Untuk:** developer/ops yang melakukan deploy ke production (shared hosting cPanel)
**Konteks:** semua kode Fase 0–2 sudah selesai dan teruji otomatis (295 test). Dokumen ini hanya berisi hal yang **tidak bisa dikerjakan dari kode**: konfigurasi server, dashboard eksternal, data, dan uji manual di lingkungan nyata. Detail teknis tiap tugas ada di [`TUGAS-DEVELOPER.md`](./TUGAS-DEVELOPER.md).

Urutan di bawah = urutan kerja saat deploy. Centang sambil jalan.

> ⚠️ **Aplikasi sengaja berhenti di production jika `MIDTRANS_SERVER_KEY` kosong** (tanpa itu pembayaran tidak bisa jalan sama sekali). `APL_API_KEY`, `PESERTA_API_KEY`, dan `LMS_WEBHOOK_SECRET` yang kosong **tidak** mematikan website. `APL_API_KEY` kosong membuat `/api/peserta/*` (kiriman dari aplikasi LSP) menjawab 401; `PESERTA_API_KEY` kosong membuat endpoint LMS berkunci menjawab 401; `LMS_WEBHOOK_SECRET` kosong membuat webhook LMS ditolak. Masing-masing dicatat di `storage/logs/laravel.log` sebagai warning *belum dikonfigurasi* yang menyebut nama variabelnya. Isi `.env` **sebelum** menjalankan `composer install` atau `php artisan ...` apa pun.

---

## A. Sebelum deploy

### A1. Keputusan & informasi yang harus dipastikan dulu
- [ ] **Topologi produksi.** Apakah situs diakses langsung (cPanel biasa) atau di belakang Cloudflare / load balancer / nginx? Menentukan isi `TRUSTED_PROXIES` (lihat A3). Salah isi = semua pengunjung berbagi satu counter rate limit (pendaftaran sah kena 429), atau limit bisa dihindari dengan header palsu.
- [ ] **Sisi LMS (repo terpisah).** Siapkan perubahan pengirim webhook ke HMAC: [`LMS-WEBHOOK-HMAC.md`](./LMS-WEBHOOK-HMAC.md). **LMS dan web utama harus deploy bersamaan**; kalau web utama naik duluan, sinkron kursus dari LMS berhenti (401).
- [ ] **Role alumni.** Grup `/alumni/*` kini wajib role `alumni` (admin biasa pun 403). Jalankan query ini di database dan pastikan hasilnya kosong, atau beri role-nya:
  ```sql
  SELECT u.id, u.email
  FROM users u
  WHERE (EXISTS (SELECT 1 FROM referral_codes rc WHERE rc.user_id = u.id)
      OR EXISTS (SELECT 1 FROM pesan_programs pp WHERE pp.alumni_user_id = u.id))
    AND NOT EXISTS (SELECT 1 FROM model_has_roles mhr
                    JOIN roles ro ON ro.id = mhr.role_id
                    WHERE mhr.model_id = u.id AND mhr.model_type = 'App\\Models\\User' AND ro.name = 'alumni');
  ```
- [x] **Hak admin biasa atas akun lain (sudah diputuskan pemilik: menyunting 8 Desember 2026, menghapus 9 Desember 2026).** Admin biasa tidak boleh menyunting akun admin/super-admin lain dan tidak boleh menghapus akun admin lain (admin biasa maupun super-admin); hanya super-admin yang boleh menghapus. `UserPolicy::delete` belum membedakan jenis akun target, jadi admin biasa juga tidak bisa menghapus alumni/guest; keputusan pemilik baru menyentuh akun admin, perilaku untuk alumni/guest dibiarkan seperti sekarang (hanya super-admin). Penjaga otomatisnya: tes `admin biasa tidak bisa menghapus akun admin lain maupun super-admin` di `tests/Feature/Admin/KelolaAdminTest.php`. Di `main` sebelum PR kelola admin (#40) merge, `UserPolicy::delete` mengizinkan admin biasa menghapus user non-super-admin lewat route langsung (UI hanya menampilkan tombol untuk super-admin); PR #40 menutup jalur itu (`DELETE /admin/user/{id}` oleh admin biasa dijawab 403) dan menyembunyikan tombol Edit akun admin lain. Rinciannya ada di butir B.3 [`CHECKLIST-DEPLOY-ADMIN-LOG-RESET-PASSWORD.md`](./CHECKLIST-DEPLOY-ADMIN-LOG-RESET-PASSWORD.md). Bila kelak admin biasa harus boleh menghapus akun alumni/guest, ubah `UserPolicy::delete` dan tampilkan tombolnya di `UserController@index`.

### A2. Backup
- [ ] Backup database penuh (wajib sebelum `migrate` dan sebelum `content:sanitize --force`).
- [ ] Backup folder `storage/app/private` (berkas persyaratan peserta).

### A3. Isi `.env` production
Buat nilai baru (jangan pakai ulang yang lama; nilai default lama sempat ada di repository):
```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # jalankan 1x per secret
```

```dotenv
# --- Wajib (aplikasi tidak boot di production bila kosong) ---
MIDTRANS_SERVER_KEY=Mid-server-xxxx

# --- Wajib diisi untuk integrasi (kosong = endpoint terkait 401 + warning di log, website tetap hidup) ---
PESERTA_API_KEY=<secret baru>          # sama dengan di LMS (header X-API-Key); bukan untuk LSP
APL_API_KEY=                           # kosongkan sampai integrasi LSP dinyalakan, lalu isi kunci baru yang sama dengan .env LSP (ikuti docs/DEPLOY.md repo LSP)
LMS_WEBHOOK_SECRET=<secret baru>       # sama dengan WEB_UTAMA_WEBHOOK_SECRET di LMS

# --- Midtrans ---
MIDTRANS_CLIENT_KEY=Mid-client-xxxx
MIDTRANS_IS_PRODUCTION=true
MIDTRANS_IS_SANITIZED=true
MIDTRANS_IS_3DS=true
MIDTRANS_URI=https://app.midtrans.com/snap/snap.js
# opsional (default sudah sesuai): PROMO_RESERVATION_HOURS=24, MIDTRANS_RECONCILE_LOOKBACK_HOURS=72

# --- LMS ---
LMS_API_URL=https://<domain-lms>/api/v1
LMS_API_KEY=<secret baru, hasil rotasi>

# --- Login Google ---
GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
GOOGLE_CLIENT_REDIRECT=https://<domain>/auth/google/callback   # PERSIS sama dengan yang terdaftar di Google Cloud Console

# --- Rate limit & sesi ---
CACHE_DRIVER=file                      # BUKAN array (rate limiter tidak jalan antar-request dengan array)
TRUSTED_PROXIES=                       # kosong jika tanpa proxy; jika di belakang proxy: IP/CIDR dipisah koma. JANGAN '*'.
SESSION_SECURE_COOKIE=true             # state OAuth Google disimpan di session; harus konsisten dengan HTTPS
```
- [ ] `.env` terisi lengkap. `GITHUB_*` tidak dipakai lagi (boleh dihapus).
- [ ] Kunci lama (`PESERTA_API_KEY`, `LMS_API_KEY`) **sudah dirotasi** dan nilai barunya dipasang di LMS. `APL_API_KEY` adalah kunci tersendiri (untuk LSP); ikuti bagian *Rotasi kunci* di [`KONTRAK-APL-WEB-UTAMA.md`](./KONTRAK-APL-WEB-UTAMA.md).

---

## B. Deploy

> **Sebelum `migrate`:** cek sertifikat lama di produksi (migrasi `publish_legacy_issued_e_sertifs` memindahkan sertifikat lama yang berstatus `draft` tapi sudah bernomor ke `published`):
> ```sql
> SELECT status, COUNT(*) FROM e_sertifs GROUP BY status;
> SELECT COUNT(*) FROM e_sertifs WHERE status = 'draft'
>   AND no_sertifikat IS NOT NULL AND no_sertifikat <> ''
>   AND uuid IS NOT NULL AND uuid <> '' AND tanggal_terbit IS NOT NULL;   -- jumlah yang akan diperbaiki
> ```
> Draft sungguhan (belum di-ACC) tidak tersentuh. Setelah migrate, jumlah `draft` harus turun sebesar angka kedua.

Jalankan berurutan di server (gunakan binary PHP yang sama dengan website):

```bash
# 1. Kode terbaru (git pull / upload), lalu:
composer install --no-dev --optimize-autoloader        # memasang mews/purifier & doctrine/dbal; composer.lock harus ikut ter-deploy
php artisan migrate --force                              # Fase 0: kolom sinkron pembayaran + indeks
cp deploy/storage-htaccess storage/app/public/.htaccess  # proteksi folder upload (storage/ tidak ikut Git)
mkdir -p storage/app/purifier && chmod 775 storage/app/purifier   # cache sanitasi HTML (bila belum ada)
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

- [ ] Perintah di atas berjalan tanpa error (error `Config midtrans.server_key wajib diisi` = `MIDTRANS_SERVER_KEY` di `.env` kosong). Setelah itu cek `storage/logs/laravel.log`: warning *belum dikonfigurasi* menyebut nama variabel yang masih kosong (`APL_API_KEY`, `PESERTA_API_KEY`, atau `LMS_WEBHOOK_SECRET`). Warning `APL_API_KEY` kosong wajar selama integrasi LSP belum dinyalakan; warning hanya muncul saat ada permintaan ke endpoint terkait.
- [ ] **Cron cPanel** → *Cron Jobs* → *Every Minute*:
  ```
  * * * * * cd /home/<user>/<folder-aplikasi> && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
  ```
  (cek path PHP dengan `which php`). Cron ini menjalankan `payments:sync-pending` tiap 10 menit (jaring pengaman pembayaran).
- [ ] **`public/image/.htaccess`** ikut ter-deploy dari Git (otomatis).

---

## C. Sekali jalan setelah deploy

- [ ] **Amankan akun bawaan seeder lama (WAJIB di produksi):** `UserSeeder` versi lama menulis password literal di repo (akun `superadmin@trilogika.id`, `trilogikaedutamayk@gmail.com`, `test@gmail.com`). **Anggap password lama itu sudah bocor** bila akun-akun itu pernah dibuat dari seeder.
  1. `php artisan users:audit-default-passwords` -> melaporkan akun mana yang MASIH memakai password default lama (tidak mencetak password; exit code 1 bila ada).
  2. `php artisan users:audit-default-passwords --rotate` -> mengganti dengan password acak; password baru dicetak **sekali** ke konsol, simpan di password manager lalu ganti lewat *Lupa Password*/profil.
  3. **Hapus sesi login lama** (`--rotate` tidak menghapusnya): kosongkan `storage/framework/sessions` (driver file) atau tabel `sessions` (driver database), supaya yang masih login dengan password lama otomatis keluar.
  4. Ulangi langkah 1: harus melaporkan *Tidak ada akun ...*.
  5. Periksa juga admin/akun lain di luar 3 akun bawaan: `php artisan users:audit-default-passwords --all` (membaca seluruh user bertahap per chunk, tidak mencetak password/hash); tambahkan `--rotate` bila ada yang ditemukan, lalu ulangi langkah 3.
  6. Seeding baru: lihat bagian **Seeding akun bawaan** di `README.md` (variabel `SEED_*_PASSWORD`).
- [ ] **Sapu pesanan pending lama:** `php artisan payments:sync-pending --hours=168`. Satu eksekusi dibatasi `--limit=200` pesanan dan anggaran waktu 240 detik (`--detik`). Sapuan lengkap bila keluarannya tidak memuat baris `Anggaran waktu ... habis` dan `Dicek: N` kurang dari `--limit`; bila tidak, jalankan perintah yang sama lagi sampai lengkap (pesanan yang sudah dicek berpindah ke belakang antrean). Exit code 1 berarti Midtrans gagal (lihat log), bukan sapuan selesai.
- [ ] **Sanitasi konten HTML lama** (XSS lama masih ada di database sampai langkah ini dijalankan):
  1. Pastikan backup A2 sudah ada.
  2. `php artisan content:sanitize` → laporan *dry-run* (tidak mengubah apa pun). Perhatikan jumlah **"Akan berubah"** dan **"Berisiko"**; pakai `-v` untuk melihat ID baris berisiko dan buka halamannya.
  3. `php artisan content:sanitize --force` (opsional `--only=Program,Article,Portofolio,Surat`). Jalankan **sekali**.
  4. Jalankan lagi tanpa `--force`: semua kolom harus melaporkan **0** "Akan berubah".
  5. Cek visual (lihat bagian E).
- [ ] **Cek duplikat berkas persyaratan** (akibat kode lama yang selalu `create`):
  ```sql
  SELECT user_id, type, COUNT(*) FROM bukti_persyaratans GROUP BY user_id, type HAVING COUNT(*) > 1;
  ```
  Rapikan manual bila ada (tidak dihapus otomatis karena menyangkut file di disk).
- [ ] **Cek no. telepon aneh di lead Meta:** `SELECT id, no_tlp FROM fb_messages WHERE no_tlp REGEXP '[^0-9+]';` — baris itu kini hanya tampil sebagai angka di tombol WhatsApp; periksa & bersihkan yang mencurigakan.
- [ ] **Audit pesanan "lunas" lama (TUGAS 0.4):** command `payments:audit-paid` sudah ada (read-only: hanya membuat laporan, tidak mengubah data). Jalankan di server produksi dengan server key produksi, di luar jam ramai: `php artisan payments:audit-paid --tanpa-midtrans` (ringkasan cepat tanpa API), lalu `--limit=20` (uji), lalu `--sertakan-ok` (semua; baris OK ditulis ke berkas `-ok.csv` terpisah, dan ringkasan menyebut "OK dengan catatan": pesanan OK yang bukti Midtrans-nya hanya sebagian, mis. DP yang dilunasi lewat jalur lain, jadi jangan dilewati begitu saja); ulangi pesanan `GAGAL_CEK` dengan `--mulai-id=<id>`. Bila command berhenti dini (exit code 1: kunci Midtrans salah, jaringan putus, atau batas laju), perbaiki penyebabnya lalu lanjutkan dengan `--mulai-id` yang dicetak. CSV ada di `storage/app/audit/` (memuat nama, email, telepon: unduh lewat File Manager cPanel ke laptop Finance, lalu **hapus dari server**). Serahkan daftar ke Finance/CEO untuk ditindaklanjuti manual (cocokkan dengan mutasi bank/kas); perubahan status dilakukan admin lewat halaman edit pesanan, bukan oleh command.

---

## D. Dashboard & layanan eksternal

- [ ] **Midtrans Production** → *Settings → Payment → Notification URL*: `https://<domain>/api/payments/midtrans/notification`. Klik *Test notification URL*: respons benar `200` dengan `"Order not found, ignored"`. Di Production kolom ini dipakai **bersama LMS** (dua alamat dipisah koma): **jangan menimpa**, tambahkan alamat website tanpa menghapus alamat LMS; notifikasi berkode `TRX-`/`BDL-` dijawab `200` `"ignored: not a web order"`, serta cara memeriksa pesanan menunggu dan riwayat notifikasi: `docs/NOTIFIKASI-MIDTRANS-BERSAMA-LMS.md`.
- [ ] **Google Cloud Console** → OAuth client → *Authorized redirect URIs* berisi persis `https://<domain>/auth/google/callback`.
- [ ] **Aplikasi LMS** sudah di-deploy dengan pengirim HMAC dan secret yang sama (A1).
- [ ] *(Opsional, disarankan audit W2)* **Cloudflare Turnstile** di form pendaftaran publik sebagai lapisan anti-bot tambahan.

---

## E. Uji manual setelah deploy

Uji di **staging dengan hosting yang sama** dulu bila memungkinkan; ulangi cepat di production.

### E1. Pembayaran (Fase 0 — skenario lengkap a–m ada di TUGAS 0.2)
- [ ] Satu transaksi riil kecil (mis. webinar murah): status berubah `paid_*` otomatis tanpa sentuhan admin; `storage/logs/laravel.log` memuat `Midtrans notification diproses`.
- [ ] Daftar → tutup popup → bayar VA belakangan: tetap `paid_*` lewat webhook.
- [ ] Kuota promo bertambah tepat 1 saat lunas (bukan saat daftar).
- [ ] **Race kuota promo (uji di MySQL; SQLite tidak punya kunci baris).** Buat kode promo `max_usage = 1`, lalu kirim dua pendaftaran serentak dengan kode yang sama (mis. dua tab/`curl` paralel). Hasil yang benar: satu sukses, satu ditolak *kuota habis* (422). Uji yang paling ketat memakai dua sesi MySQL: sesi 1 `BEGIN` → `SELECT ... FROM promo_codes WHERE id=X FOR UPDATE` → hitung & `INSERT` pesanan → **tahan sebelum `COMMIT`**; sesi 2 menjalankan pendaftaran lewat aplikasi (harus menunggu); setelah sesi 1 `COMMIT`, sesi 2 harus ditolak. Catatan kode: query pertama di dalam transaksi `pesanProgramStore` harus tetap `lockForUpdate` (jangan menaruh SELECT biasa di atasnya), karena snapshot REPEATABLE READ InnoDB terbentuk pada SELECT biasa pertama.
- [ ] Matikan koneksi ke Midtrans (mis. server key salah di staging) lalu daftar: tampil pesan *Pembayaran belum bisa diproses*, pesanan berstatus `canceled`, dan kuota promo tidak ikut tertahan.

### E2. Folder upload (`.htaccess`) — **tidak bisa diuji dari kode, wajib di hosting nyata**
- [ ] Gambar katalog/landing page (`/image/...`) dan gambar upload (`/storage/...`) **tetap tampil** (bukan 500).
- [ ] Taruh file uji `tes.php` di `public/image/` dan `storage/app/public/` → membuka URL-nya menghasilkan **403**. Hapus file uji setelahnya.
- [ ] Jika gambar jadi 500: hapus blok `<IfModule mod_mime.c>` di `.htaccess` itu (hosting tidak mengizinkan `RemoveHandler`); `FilesMatch` saja sudah memblokir script.

### E3. Rate limit & proxy
- [ ] Dari **dua jaringan berbeda**, kirim beberapa pendaftaran: limit (60/menit, 500/jam) dihitung **per pengunjung**, bukan satu counter untuk semua.
- [ ] Beberapa pendaftar sekaligus lewat satu WiFi/IP (simulasi rombongan, ≥ 10 orang dalam semenit) → semuanya lolos, tidak ada yang kena 429.
- [ ] Request ke-61 dalam semenit dari satu IP ke `/pesan-program/store` → 429 dengan pesan berbahasa Indonesia (*Terlalu banyak permintaan dari jaringan Anda...*), bukan *Too Many Attempts.*
- [ ] Kode promo/referral yang **tidak ada** → pesan generik **"Kode tidak valid"**. Kode yang **ada** tapi ditolak → alasan spesifik: *Kuota kode ini sedang penuh. Coba lagi nanti atau gunakan kode lain.* (termasuk slot yang direservasi pesanan belum bayar), *Kode ini sudah kedaluwarsa.*, *Kode ini tidak berlaku untuk program ini.*, *Kode ini sedang tidak aktif.* Kode benar tetap diterima. Lebih dari 10 cek per menit → pesan 429 berbahasa Indonesia tampil rapi di bawah kolom kode.

### E4. Login & otorisasi
- [ ] **Login Google** dari `/login` sampai masuk dashboard. Jika gagal tanpa pesan jelas: periksa `GOOGLE_CLIENT_REDIRECT` dan `SESSION_*`.
- [ ] `/auth/github` dan `/auth/xyz` → 404.
- [ ] Login Google dengan email yang sama dengan akun **admin** → kembali ke `/login` dengan pesan *tidak dapat digunakan untuk akun ini*, tidak login.
- [ ] Alumni bisa membuka `/alumni` dan `/alumni/settings`; admin biasa → 403.
- [ ] Admin biasa tidak bisa menghapus admin lain, super-admin, alumni/guest, atau dirinya sendiri (`DELETE /admin/user/{id}` dijawab 403, akun tetap ada, tombol hapus tidak tampil). Super-admin tetap bisa menghapus akun yang tidak punya data terkait.
- [ ] `/programs/{id}/edit` dan `/cek-imagick` → 404. **Beri tahu admin**: gunakan `/admin/program/{id}/edit`. Ganti bila ada monitoring uptime yang memakai `/cek-imagick`.
- [ ] Pemilik akun lokal yang **belum terverifikasi** dan kemudian login Google akan **kehilangan password lokal** (sengaja, menutup pre-hijacking); mereka perlu *Lupa Password* bila ingin login dengan password lagi. Beri tahu CS. Setelah login Google, mereka kini melihat pemberitahuan *Akun Anda sekarang terhubung dengan Google...* di dashboard, dan percobaan login password pada akun tanpa password **yang terhubung Google** menampilkan arahan ke *Login Google* / *Lupa Password* (akun tanpa password dan tanpa Google tetap mendapat pesan generik). Uji: buat akun lokal belum terverifikasi → login Google → pemberitahuan muncul → *Lupa Password* → atur password → login email & password berhasil.

### E5. Halaman admin (DataTables server-side)
**Wajib di MySQL staging/produksi** — test otomatis hanya memakai SQLite (urutan teks/collation bisa beda).
- [ ] `/admin/pesan-program` & `/admin/pesan-webinar`: tampil, paging 10/25/50, nomor urut berlanjut, pencarian (nama, judul program, status), klik header mengurutkan, filter LMS/Non-LMS, tombol *Export to Peserta*, *Jadikan Alumni*, hapus (super-admin) → kembali ke daftar.
- [ ] `/admin/fbMessage`, `/admin/user`, `/admin/program`, `/admin/article`, `/admin/portofolio`, `/admin/schema`, `/admin/testimonial`: paging, cari, urut jalan; **tidak ada respons 500** di tab Network dan tidak ada `Unknown column` di `storage/logs/laravel.log`.
- [ ] Export (modal PBK & Webinar): rentang tanggal valid → `.xlsx` terunduh (`pesan_program<awal>_<akhir>.xlsx`); tanggal kosong tidak bisa dikirim.
- [ ] Ubah status di halaman edit pendaftaran (Paid DP / Paid Full / Canceled): tersimpan; untuk pesanan ber-promo, `used_count` naik tepat 1.
- [ ] Halaman admin terasa cepat (< 1 detik) pada data besar.

### E6. Konten & sanitasi HTML (setelah `content:sanitize --force`)
- [ ] 2–3 halaman program publik: tabel, gambar, video YouTube, link masih benar.
- [ ] 1 artikel dan 1 portofolio publik.
- [ ] Form edit artikel & program: konten masih tampil di editor (Quill/Summernote).
- [ ] Preview dan unduh PDF 1–2 surat lama (layout `pdf_v2`) tidak rusak.
- [ ] Embed selain YouTube/Vimeo, anchor ber-`id`, `<video>/<audio>`, `<figure>/<section>` kini dibuang. Bila ada konten lama yang memakainya, minta whitelist di `config/purifier.php` disesuaikan.

### E7. Fitur lain yang tersentuh
- [ ] Pendaftaran program lewat form publik (FULL dan DP): harga, biaya admin, status benar; popup Snap muncul. Daftar dengan kode promo & referral: diskon/cashback tersimpan.
- [ ] Admin: *Jadikan Alumni*, tandai cashback ditransfer.
- [ ] Form lead Meta (`/meta/sukses`) tersimpan; toggle status di `/admin/fbMessage` jalan. Form fb_ads di produksi harus tetap mengirim `phone` format E.164 (intlTelInput) agar lolos validasi regex baru.
- [ ] Pendaftaran sertifikasi (`/daftar-sertifikasi`) mencatat user & status `daftar`.
- [ ] `/sertifikat/search?search=1` tanpa parameter → pesan *Masukkan nomor sertifikat atau NIK*. Cari sertifikat `published` dengan nomor exact → muncul; yang `draft` → tidak muncul. **Cari juga 2–3 sertifikat batch lama (sebelum Des 2025) dengan nomornya → harus muncul** (hasil migrasi `publish_legacy_issued_e_sertifs`).
- [ ] `/bukti-persyaratan`: unggah berkas, ganti berkasnya → file lama hilang dari `storage/app/private/bukti_persyaratan/<type>/` dan nama file baru acak.
- [ ] Edit artikel/portofolio **tanpa gambar lama** dan hapus artikel/portofolio tanpa gambar → tidak error.

---

## F. Konsekuensi perubahan yang perlu diketahui tim

| Perubahan | Dampak |
|---|---|
| Mass assignment (2.10) | Kolom sensitif `PesanProgram` dkk. kini **diabaikan diam-diam** di production bila ditulis lewat `create()/update()`. Seeder/skrip/tinker/job **di luar repo** yang melakukannya harus pindah ke `forceFill()`. Untuk menangkapnya di staging, sementara tambahkan `Model::preventSilentlyDiscardingAttributes()` di `AppServiceProvider::boot()`, lalu hapus lagi. |
| Sanitasi HTML (2.3) | Penulisan lewat `DB::table()` / `Model::query()->update()` / `insert()` **melewati** sanitasi. Kode baru harus lewat model. |
| Kuota promo (Fase 0) | Dihitung saat lunas; pendaftar belum bayar menahan 1 slot 24 jam. Kuota lama dibiarkan apa adanya (keputusan bisnis). |
| Browser DataTables (2.6) | 4 view kini memakai `serverSide: true`; pencarian multi-kata memakai smart search bawaan yajra (tiap kata harus cocok di salah satu kolom). |

---

## G. Bug lama yang ditemukan tapi belum diperbaiki (butuh keputusan)

- [ ] `PesanProgramController@updateStatus` **tidak ada**, padahal JS `pesan_program/index` & `webinar_index` memanggilnya (ubah status inline) → fitur itu error 500.
- [ ] `/admin/getDataSertifikasi` menunjuk ke method yang tidak ada (`getDataSertifikasi`; yang ada `getDataSertifikasis`).
- [ ] `FbAdsController::update`: `$fileName` tidak terdefinisi saat tidak ada gambar baru + pola `file_exists` yang sama dengan bug artikel.
- [ ] `GET /sertifikat/validasi/{uuid}` & `/api/sertifikat/validate/{uuid}` tidak memfilter status `published` (risiko kecil: UUID acak).
- [ ] Registrasi lokal tidak memverifikasi email (`MustVerifyEmail`) — akar masalah pre-hijacking.
- [ ] `Partner.content` dirender dengan `strip_tags()` yang bisa dilewati; ganti ke `{{ }}` di `show_partner.blade.php`.
- [ ] `getUsers` memakai `Role::findById('2')` (ID hard-coded).

## H. Saran dari review PR #1 — sudah dikerjakan

Semua sudah masuk kode dan teruji otomatis; yang tersisa hanya uji manual di MySQL (bagian E1).

- [x] **Fail-fast hanya `midtrans.server_key`.** Secret LMS/APL kosong: endpoint menjawab 401 + warning di log, website (termasuk checkout) tetap hidup.
- [x] `PesanProgramController::show()` memanggil `sync()` hanya bila status masih `process_*`.
- [x] Race kuota promo: `pesanProgramStore` memakai `DB::transaction` + `lockForUpdate()` pada kode ber-`max_usage`; pesanan langsung berstatus `process_*` saat disimpan, dan pesanan dibatalkan bila Snap gagal.
- [x] Anti-replay webhook LMS: signature yang sama hanya diterima sekali dalam jendela toleransi. **Retry dari LMS harus membuat timestamp + signature baru** (lihat [`LMS-WEBHOOK-HMAC.md`](./LMS-WEBHOOK-HMAC.md)).
