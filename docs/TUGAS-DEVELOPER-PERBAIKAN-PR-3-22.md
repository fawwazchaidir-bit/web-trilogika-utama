# Instruksi Perbaikan — Hasil Audit PR #3 s.d. #22

Tanggal: 3 Desember 2026
Hasil audit: **14 PR siap merge, 6 PR perlu perbaikan.** Semua CI hijau.

| Status | PR |
|---|---|
| ✅ Siap merge | #3, #4, #5, #6, #7, #8, #10*, #12, #13, #14, #15, #18, #19, #21, #22* |
| 🔴 Wajib perbaikan (keamanan) | **#9**, **#11** |
| 🟠 Wajib perbaikan (fungsi) | **#16**, **#17**, **#20** |

\* #10 tetap mendapat tambahan tugas (Tugas 6). #22 hanya perlu ganti deskripsi PR (Tugas 7).

Aturan umum:
- Push perbaikan ke **branch PR masing-masing** (jangan buat PR baru), lalu kabari untuk dicek ulang.
- Setiap perbaikan wajib disertai test yang mereproduksi masalahnya (merah sebelum fix, hijau sesudah).
- Pesan error ke pengguna/admin selalu umum; jangan tampilkan `$e->getMessage()` atau pesan SQL.

---

## Urutan Merge (PR bertumpuk)

1. **Sekarang:** #3 → #4 → #5 → #6 → #7 → #8 (konflik #4 vs #6 di `Program.php` dan `AppServiceProvider.php` sepele: pertahankan kedua sisi).
2. **Setelah Tugas 1 selesai:** #9, lalu #10–#19, #21, #22 (#11, #16, #17 setelah tugasnya selesai).
3. **#14 wajib dirilis bersama atau setelah #19.** Tanpa #19, setiap edit program akan menghapus lagi kurikulum yang sudah diperbaiki migrasi #14.
4. **#20** bisa di-merge setelah #7, tidak menunggu #9 (setelah Tugas 3 selesai).

---

## Tugas 1 — PR #9: Dua celah keamanan di laporan referral & cashback (PRIORITAS 1)

Kedua celah terbawa dari kode lama, tetapi wajib ditutup sebelum #9 di-merge.

### 1a. Stored XSS
- **Lokasi:** `app/DataTables/CashbackTransactionsDataTable.php:25` (`$row->nama`, `$row->email`), `:37` (nama & email pemilik kode), dirender mentah lewat `rawColumns` (`:65`); `app/DataTables/ReferralCodeDataTable.php:45` (`owner_name`) dan `:55` (`addslashes()` di dalam `onclick`).
- **Skenario:** seseorang mendaftar dengan nama berisi script, membayar, memakai kode referral → script jalan di browser admin saat membuka laporan.
- **Fix:**
  - Bungkus semua teks yang berasal dari user dengan `e()`.
  - Untuk `onclick`: hapus penyisipan nama ke JavaScript. Pakai `data-name="{{ e($name) }}"` (atau `e(...)` di string HTML) dan baca dengan `this.dataset.name` di JS.
  - Escape juga `program.title` di `app/DataTables/PesanProgramDataTable.php:86`.
- **Test:** nama `<script>alert(1)</script>` dan `X" onmouseover="alert(1)` tampil sebagai teks (ter-escape) di kedua laporan. Sesuaikan test yang mengecek output mentah (`ReferralCodeAdminTest.php:100,488`).

### 1b. Hash password bisa dicari lewat DataTables
- **Lokasi:** `ReferralCodeDataTable.php:17` dan `CashbackTransactionsDataTable.php:22` (tanpa `whitelist()`).
- **Skenario:** admin mengirim `columns[0][data]=user.password` + `search[value]=<awal hash>` → hash password (termasuk super-admin lewat `creator.password`) bisa ditebak bertahap.
- **Fix:** tambahkan `->whitelist([...])` berisi hanya kolom yang tampil, mis. `code`, `name`, `user.name`, `user.email` / `nama`, `email`, `program.title`, `referralCode.code`, `referralCode.user.name`. Pola sama dengan `UserController`.
- **Test:** pencarian `user.password`, `creator.password`, `referralCode.user.password` dengan awal hash yang benar → **0 baris**.

---

## Tugas 2 — PR #11: `/sertif-dummy` tidak boleh publik (PRIORITAS 1)

- **Masalah:** PR ini membuat `/sertif-dummy` (tanpa login) menampilkan sertifikat lengkap: logo, akreditasi LALPK, dan gambar tanda tangan `ttd.png`. Hanya ditandai watermark "DRAFT", sehingga bisa dipakai sebagai template sertifikat palsu.
- **Fix:** hapus route `/sertif-dummy` dan `CertificateSampleController` (contoh resmi sudah ada di `/contoh-sertifikat`). Jika masih dibutuhkan tim, pindahkan ke grup admin (`auth` + `role:admin|super-admin`).
- Update test terkait, dan hapus 4 entri `imgPath` dari skip list `rhRouteDilewati()` di `RouteHealthTest` (PR #10) agar route sertifikat ikut dicek.
- **Test:** guest membuka `/sertif-dummy` → 404 (atau redirect login bila dipindah ke admin).
- **Opsional (disarankan):** di `App\Support\CertificateImage::path()`, pastikan `realpath()` hasil masih di dalam `public_path()` sebelum file dibaca.

---

## Tugas 3 — PR #20: Pesanan total Rp0 langsung lunas tanpa Midtrans (PRIORITAS 2)

**Keputusan manajemen:** pesanan dengan total bayar Rp0 (promo 100%, promo nominal ≥ harga, atau program gratis) **langsung lunas tanpa Midtrans**.

- **Masalah sekarang:** total Rp0 → `gross_amount = 0` → Midtrans menolak → pesanan dibatalkan dan peserta melihat "Pembayaran belum bisa diproses".
- **Implementasi:**
  1. Di `CreateRegistration`, bila `quote->total() === 0`, simpan pesanan langsung dengan `status = paid_full`, `paid_at = now()`, `admin_fee = 0`, `payment_type = 'free'`, `midtrans_status = 'free'`.
  2. **Jangan memanggil Snap.** Response JSON: `{"success": true, "free": true, "redirect_url": ...}`; JS form langsung redirect ke halaman sukses tanpa popup Midtrans. Untuk request non-AJAX, redirect ke halaman yang sama.
  3. Kuota promo tetap dihitung sekali lewat `PesanProgramObserver` (karena status lunas).
  4. Validasi kode dan penguncian kuota (`$needsLock`, `lockForUpdate`) **tetap berjalan seperti biasa**. Jalur gratis hanya boleh tercapai setelah kode lolos validasi di dalam transaksi.
  5. `payments:sync-pending` dan webhook Midtrans tidak boleh memproses pesanan `payment_type = 'free'`.
- **Test wajib:**
  - promo 100% + QRIS → lunas, Snap tidak dipanggil (mock memastikan tidak ada panggilan);
  - promo 100% + transfer bank → sama;
  - promo nominal > harga → total 0, lunas;
  - kuota promo +1 tepat sekali;
  - pesanan gratis tidak ikut `payments:sync-pending`.

**Tambahan di PR #20:**
- `AdminFeeCalculator`: lempar exception bila `r < 0` atau `r >= 0.1`, untuk mencegah salah isi seperti `PAYMENT_QRIS_MDR=0.7`. Tambahkan test.
- Checklist deploy di deskripsi PR: **`php artisan migrate` dijalankan SEBELUM kode baru di-upload** (kolom `payment_type`), lalu `config:cache`.
- Tambahkan `PAYMENT_QRIS_MDR` dan `PAYMENT_VAT_RATE` ke `.env.example` dan README (setelah #3 di-merge).
- Koreksi kecil: angka contoh Rp2.500.000 di `docs/TUGAS-DEVELOPER-QRIS.md` yang benar adalah **Rp19.578** (sudah sesuai kode).

---

## Tugas 4 — PR #16: Kunci pembuatan kode referral (PRIORITAS 2)

- **Masalah:** `ReferralCodeController::store` (baris 88–93) belum dikunci, meskipun judul PR menjanjikan "kunci baris".
  - Klik ganda (`selection_type=existing`) → satu user mendapat 2 kode (mis. `CITRA` dan `CITRA1`).
  - Dua permintaan bersamaan dengan nama sama → unique index `referral_codes.code` → error 500.
- **Fix:**
  1. Di dalam transaksi, query pertama: `User::whereKey($id)->lockForUpdate()->firstOrFail()`, lalu batalkan dengan pesan jelas bila `$user->referralCodes()->exists()`.
  2. Tangkap `Illuminate\Database\UniqueConstraintViolationException` (untuk kode referral dan `users.email`), redirect kembali dengan pesan umum.
  3. Di `promoteToAlumni`, ganti `'Gagal: '.$e->getMessage()` dengan pesan umum; log detailnya di server.
- **Test:** pembuatan kode kedua untuk user yang sama → ditolak tanpa 500; bentrok kode unik → pesan ramah, bukan 500.

---

## Tugas 5 — PR #17: Seeder crash untuk user tanpa password (PRIORITAS 2)

- **Masalah:** `database/seeders/UserSeeder.php:123-126` — `passwordForNewBackupUser(array $data): string` mengembalikan `$data['password']` langsung. Akun Google punya `password = null` → `TypeError`, restore backup berhenti.
- **Fix:** ubah return type menjadi `?string` dan kembalikan `$data['password'] ?? null`. Tambahkan test restore backup berisi user tanpa password.
- **Tambahan:**
  - Command audit password: tambahkan opsi `--all` (chunk seluruh user), minimal mencakup semua user ber-role `admin` dan `super-admin`, bukan hanya 3 email bawaan.
  - Dokumentasikan bahwa setelah `--rotate`, session lama harus dihapus (`storage/framework/sessions` atau tabel `sessions`).

---

## Tugas 6 — PR #10: Hapus sertifikat terbit khusus super-admin

**Keputusan manajemen:** sertifikat yang sudah **published** hanya boleh dihapus **super-admin**. Berlaku untuk e-sertifikat dan sertifikat kompetensi.

1. Pasang guard yang sama dengan edit/update (`pastikanBolehDiubah`) di method `destroy` pada `SertifikatKompetensiController` dan controller e-sertifikat. Admin biasa → 403. Draft tetap boleh dihapus admin.
2. Sembunyikan tombol hapus sertifikat published untuk admin biasa (`partials/actions.blade.php` dan view terkait).
3. **Test:** admin hapus published → 403 dan data tetap ada; super-admin hapus published → terhapus; admin hapus draft → terhapus.

**Tambahan kecil di PR #10:**
- Form edit sertifikat kompetensi: kolom "Tanggal Terbit" wajib diisi tetapi tidak pernah disimpan. Hapus kolomnya atau jadikan readonly.
- Route `data-sertifikasi.data` → `getDataSertifikasis` tidak dipakai di mana pun dan membangun HTML aksi yang salah. Hapus route-nya.
- `RouteHealthTest.php:56`: alasan skip `admin.surat.preview` ("imgPath() redeclare") tidak sesuai. Hapus dari skip list atau tulis penyebab sebenarnya.

---

## Tugas 7 — PR #22: Ganti deskripsi PR

Deskripsi PR #22 tertukar dengan PR validasi jadwal. Ganti dengan penjelasan penambahan `azishapidin/indoregion` (versi 3.0.3 + `parsecsv/php-parsecsv` 1.3.2), dan tambahkan peringatan di README: **jangan menjalankan `php artisan indoregion:publish`** karena akan menimpa model `Province/Regency/District/Village` dan menambah migrasi ganda. Jika `vendor/` di-upload manual ke cPanel, sertakan `vendor/composer/autoload_files.php` dan `bootstrap/cache/packages.php` yang baru.

---

## Catatan untuk Deskripsi PR (tidak perlu ubah kode)

- **#4:** durasi program di PDF sertifikat (untuk sertifikat tanpa jadwal spesifik) kini diambil dari **jadwal paling awal**, sebelumnya jadwal yang pertama diinput. Tulis di deskripsi PR.
- **#6:** halaman detail program dengan kurikulum format lama yang sebelumnya error 500 kini tampil normal; dan `<x-meta-pixel>` diganti variabel controller (output identik). Tulis di deskripsi PR. Reset `Model::preventLazyLoading()` di `afterEach` pada `tests/Feature/Views/ProgramViewTest.php:204`.
- **#15:** `content_category` Meta Pixel kini berisi kategori program asli (sebelumnya selalu "Program"). Beri tahu tim iklan untuk mengecek audiens/rule yang memakainya.

---

## Backlog (PR terpisah, tidak memblokir)

| # | Tugas | Lokasi |
|---|---|---|
| B1 | `meta_pixel_id` program dicetak mentah ke JavaScript. Validasi `digits_between:5,20` dan cetak dengan `json_encode`. | `meta-pixel.blade.php`, request program |
| B2 | Ganti cover program: simpan file baru → update DB → baru hapus file lama (sekarang file lama dihapus lebih dulu). | `app/Services/ProgramImageStorage.php:60-63`, `ProgramController.php:86-89` |
| B3 | `LmsWebhookController::createDefaultSchedule` pakai `Actions/Program/CreateDefaultSchedule` agar tidak ada logika ganda. | `LmsWebhookController` |
| B4 | `Program::getStartDateAttribute`: abaikan jadwal dengan `start_time` null sebelum diurutkan. | `app/Models/Program.php:116` |
| B5 | Form admin tidak punya input meta SEO dan kurikulum. Tambahkan input, atau hapus rule validasinya. | `programs/edit_program.blade.php`, `add_program.blade.php` |
| B6 | Hapus 4 rule `schedule_*` di `UpdateProgramRequest` (tidak dikirim form, tidak disimpan). | `UpdateProgramRequest.php:46-47` |
| B7 | Kolom `fb_messages.instansi` dijadikan nullable/default `''` agar jalur insert lain aman. | migrasi baru |

---

## Tindakan Non-Developer (manajemen/ops)

- [ ] **Segera:** jika produksi pernah di-seed dengan password bawaan, ganti password `superadmin@trilogika.id` dan `trilogikaedutamayk@gmail.com`.
- [ ] Konfirmasi ke Midtrans: QRIS murni (`other_qris`) aktif di produksi, tarif MDR & PPN sesuai kontrak; cek batas nominal per transaksi QRIS (program di atas batas perlu disembunyikan opsi QRIS-nya).
- [ ] Tim iklan: cek audiens/rule Meta Ads yang memakai `content_category` (PR #15).

## Kriteria Selesai

- [ ] Tugas 1–7 selesai, test baru ada untuk setiap perbaikan, CI hijau.
- [ ] Semua PR di-merge sesuai urutan di atas.
- [ ] Smoke test produksi setelah rilis: daftar program dengan promo 100%, daftar dengan QRIS, laporan referral/cashback tampil normal, `/sertif-dummy` tidak bisa diakses publik.
