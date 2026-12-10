# Instruksi Perbaikan Putaran 2 — Hasil Cek Ulang PR

Tanggal: 3 Desember 2026
Lanjutan dari `docs/TUGAS-DEVELOPER-PERBAIKAN-PR-3-22.md`. Semua CI hijau.

## Status Setelah Cek Ulang

| PR | Status | Keterangan |
|---|---|---|
| #6 | ✅ Siap | `preventLazyLoading` dikembalikan tiap test |
| #11 | ✅ Siap | `/sertif-dummy` dihapus; `CertificateImage::path` aman (realpath, NUL byte) |
| #16 | ✅ Siap | Kode referral dikunci; error ramah |
| #17 | ✅ Siap | Seeder aman untuk akun Google; audit `--all` |
| #24 (baru) | ✅ Siap | Merge setelah PR base-nya (#19) |
| #25 (baru) | ✅ Siap | Tambahkan ke deskripsi PR bahwa README juga mendapat bagian peringatan indoregion |
| #23 (baru) | ❌ **Tutup** | Duplikat #10 (commit `bbfaa5c`), konflik kode, dan melarang super-admin mengubah sertifikat terbit (bertentangan dengan keputusan manajemen) |
| **#9** | 🔴 Perbaikan | Tugas A1, A2 |
| **#20** | 🟠 Perbaikan | Tugas B1, B2 |
| **#10** | 🟠 Perbaikan | Tugas C1, C2 |

Aturan sama seperti putaran 1: push ke branch PR masing-masing, setiap fix disertai test, pesan error ke pengguna selalu umum.

---

## A. PR #9 — Kebocoran hash password belum tuntas (PRIORITAS 1)

XSS sudah tertutup seluruhnya. Whitelist kolom sudah terpasang di 4 endpoint. Sisa masalah:

### A1. Hash password & ID salah saat tabel diurutkan berdasarkan kolom relasi
- **Lokasi:** `app/DataTables/ReferralCodeDataTable.php:15`, `app/DataTables/CashbackTransactionsDataTable.php:17`, `app/Http/Controllers/CashbackReportController.php:57` (summaryData) dan `:150` (transactionsData).
- **Penyebab:** untuk mengurutkan kolom relasi yang di-whitelist (`user.name`, `creator.name`, `referralCode.user.name`, `program.title`), Yajra memakai LEFT JOIN. Query dasar tidak punya `select('<tabel>.*')`, jadi `select *` membuat kolom tabel join menimpa kolom model.
- **Akibat (sudah direproduksi):**
  - JSON baris berisi `password` (hash bcrypt pemilik kode) dan `id` milik user, bukan milik baris → tombol Edit/Hapus/Toggle transfer mengenai **data yang salah** (mis. menghapus kode referral lain).
  - Di MySQL, query yang punya `orderBy('created_at')` tanpa nama tabel kemungkinan langsung 500 (kolom ambigu). `transactionsData` diurutkan `program.title` → 500 (`status` ambigu).
- **Fix:**
  - Tambahkan `->select('referral_codes.*')` / `->select('pesan_programs.*')` (sesuai tabel dasar) di keempat query.
  - Kualifikasikan semua `orderBy`/`where` dengan nama tabel (mis. `referral_codes.created_at`, `pesan_programs.status`).
  - Atau urutkan kolom relasi dengan `orderColumn()` + subquery, seperti `DataTableOrder` di `PesanProgramDataTable`.
- **Test wajib:** untuk setiap kolom relasi di keempat endpoint, kirim request urut asc & desc → response 200, JSON **tidak punya key `password`**, dan `id` = id model baris itu sendiri.

### A2. Dua tabel lain punya celah oracle hash yang sama
- **Lokasi:** `app/Http/Controllers/PromoCodeController.php:17-19` (`PromoCode::with(['creator'])`) dan `app/Http/Controllers/SuratController.php:25-27` (`Surat::with('creator')`), keduanya `DataTables::of` tanpa `whitelist()`.
- **Akibat (sudah direproduksi):** admin mengirim `columns[0][data]=creator.password` + pencarian awal hash super-admin → `recordsFiltered` = 1 untuk awalan benar. Hash bisa ditebak bertahap.
- **Fix:** `->whitelist([...kolom yang tampil...])` + `->select('promo_codes.*')` / `->select('surats.*')`.
- **Test:** pencarian dan pengurutan `creator.password` → 0 baris / ditolak, tanpa key `password` di JSON.

**Tambahan (wajib, ikut PR ini, tetapi sudah ada sejak kode lama):**
- **Cek menyeluruh:** `git grep -n "datatables()\|DataTables::of\|DataTables::eloquent" app` → pastikan **setiap** endpoint DataTables yang memuat relasi ke `users` memakai `whitelist()` dan `select('<tabel>.*')`. Cantumkan daftar endpoint yang sudah dicek di deskripsi PR.
- `SuratController.php:42-46`: `perihal`, `tujuan_nama`, `tujuan_perusahaan` dimasukkan ke HTML `rawColumns` dan atribut `title=""` tanpa `e()`. Escape.
- `resources/views/referral_code/create.blade.php:424`: `$('#participantInfo').html(\`<strong>${name}</strong>…\`)` → DOM XSS saat admin memilih user. Ganti dengan `.text()` atau bangun node secara aman.
- `PesanProgramController.php:237` (export) masih menampilkan `'Gagal export: '.$e->getMessage()`. Ganti pesan umum + log.

---

## B. PR #20 — Jalur pesanan gratis harus tertutup dari data yang salah (PRIORITAS 2)

Jalur Rp0 → langsung lunas sudah benar dan teruji (kuota promo terhitung sekali, Snap tidak dipanggil, sync/webhook melewati pesanan gratis). Tetapi jalur gratis membuat **data harga yang salah langsung berubah menjadi akses tanpa bayar**:

### B1. Kursus LMS tanpa harga menjadi program gratis
- **Lokasi:** `app/Http/Controllers/API/LmsWebhookController.php:189` → `'harga' => $course['price'] ?? 0`.
- **Skenario:** payload LMS tanpa `price` → program tersimpan dengan harga 0, aktif, jadwal terbuka 10 tahun → **setiap pendaftar otomatis lunas tanpa membayar**. Sebelum PR ini, pesanan Rp0 gagal di Snap.
- **Fix:** ganti menjadi `?? null` (sudah ditolak guard harga NULL di `CreateRegistration`), atau tolak payload tanpa `price` dengan 422 dan log warning.
- **Test:** webhook tanpa `price` → program tidak bisa didaftar sebagai gratis.

### B2. Server tidak mengecek status program aktif
- **Lokasi:** `app/Actions/Checkout/CreateRegistration.php:31` hanya mengecek status jadwal, bukan `$program->status`. Saat kursus LMS dihapus, program dinonaktifkan tetapi jadwalnya tetap terbuka.
- **Skenario:** POST langsung ke program nonaktif (apalagi yang berharga 0) tetap membuat pesanan.
- **Fix:** tolak dengan error validasi bila `$program->status !== 'active'`.
- **Test:** pendaftaran ke program nonaktif → ditolak, tidak ada pesanan tersimpan.

**Tambahan (disarankan, kecil):**
- Validasi harga di form admin program: `harga` dan `harga_dp` → `required|numeric|min:0` (sekarang hanya `required`). Harga negatif bisa membuat pesanan lunas dengan nominal negatif.
- Program berharga 0 dengan `harga_dp` > 100 (default kolom 500000): pastikan opsi DP disembunyikan/ditolak bila `harga = 0`.
- Tarif QRIS salah di `.env` saat ini membuat **semua** halaman `/daftar/{link}` error 500 (bukan hanya checkout QRIS). Tambahkan cek tarif di checklist deploy (smoke test buka satu halaman daftar setelah `config:cache`).

---

## C. PR #10 — Celah hapus sertifikat lewat hapus peserta

Guard hapus/ubah sertifikat terbit khusus super-admin sudah benar di controller (bukan hanya tombol), lengkap dengan test.

### C1. Sertifikat terbit ikut terhapus saat admin menghapus peserta
- **Lokasi:** `PesertaController::destroy` (`:133-135`) memanggil `$pesertum->delete()`; tabel `e_sertifs` dan `sertifikat_kompetensis` memakai `peserta_id ... onDelete('cascade')` (migrasi `2025_12_02_173151` baris 16 dan `2026_01_09_101029` baris 16); `Peserta` tidak memakai SoftDeletes.
- **Skenario:** admin biasa menghapus peserta → semua sertifikat terbit milik peserta ikut terhapus di MySQL, melewati aturan khusus super-admin.
- **Fix:** di `PesertaController::destroy`, bila peserta punya `ESertif` atau `SertifikatKompetensi` berstatus `published` dan user bukan super-admin → 403 dengan pesan jelas. (Alternatif lebih kuat: ubah foreign key menjadi `restrictOnDelete` lewat migrasi baru.)
- **Test:** admin hapus peserta bersertifikat terbit → 403, peserta & sertifikat tetap ada; super-admin → boleh; admin hapus peserta tanpa sertifikat terbit → boleh.

### C2. Tombol Edit di halaman detail e-sertifikat
- **Lokasi:** `resources/views/esertif/show.blade.php:35` menampilkan tombol Edit tanpa syarat → admin mengklik sertifikat terbit lalu mendapat 403.
- **Fix:** bungkus dengan `@if($sertifikat->status != 'published' || auth()->user()->hasRole('super-admin'))`, sama seperti `sertifikat-kompetensi/show.blade.php:35`.

**Opsional (bisa diambil dari #23 sebelum ditutup):** tombol Edit di daftar sertifikat untuk draft masih dinonaktifkan ("masih draft, tidak bisa diedit"), padahal server mengizinkan. Aktifkan untuk draft.

---

## Urutan Merge Final

1. **#3 → #25** (sebelum #20, agar `EnvExampleTest` tidak gagal), lalu **#4 → #5 → #6 → #7 → #8**.
2. **#20** setelah Tugas B selesai (base #7; pastikan #25 sudah masuk).
3. **#9** setelah Tugas A selesai.
4. Setelah #9: **#12, #13, #14\*, #15, #16, #17, #22**, lalu **#11 → #10** (setelah Tugas C), lalu **#18 → #19 → #21 → #24**.
   \* #14 dirilis bersama atau setelah #19.
5. **Tutup #23** dengan komentar "duplikat #10 (bbfaa5c)".

**Sebelum `migrate` di produksi:** jalankan pengecekan nama foreign key & data yatim untuk migrasi `2026_12_03_110000_ubah_fk_sertifikat_ke_restrict.php` (query lengkap di `docs/TUGAS-DEVELOPER-BACKLOG-PASCA-MERGE.md`, bagian Checklist Deploy).

Setelah semua di-merge: jalankan seluruh test di `main`, lalu smoke test produksi (daftar dengan promo 100%, daftar QRIS, buka laporan referral/cashback dan urutkan setiap kolom, coba hapus peserta bersertifikat terbit sebagai admin biasa → harus ditolak).

## Kriteria Selesai Putaran 2

- [ ] Tugas A1, A2 (+ tambahan wajib A) selesai, test baru ada, CI hijau.
- [ ] Tugas B1, B2 selesai, test baru ada, CI hijau.
- [ ] Tugas C1, C2 selesai, test baru ada, CI hijau.
- [ ] #23 ditutup; deskripsi #25 dilengkapi.
