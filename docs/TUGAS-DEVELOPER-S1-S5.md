# Tugas Developer — Fase 3: Kerapian Kode (S1–S5)

Tanggal: 3 Desember 2026
Dasar: `docs/AUDIT-KEAMANAN-2026-12-02.md` bagian SUGGESTION, dicek ulang terhadap kode PR #2 (commit `8665dac`).
Prasyarat: **PR #2 sudah di-merge ke `main`**. Semua tugas di bawah dimulai dari `main` terbaru.

Status celah keamanan: C1–C5 dan W1–W10 sudah tertutup. Tugas di dokumen ini **bukan perbaikan keamanan**. Ini pekerjaan kerapian supaya:

- developer baru (atau vendor lain) bisa cepat paham dan aman mengubah kode,
- logika harga/promo bisa diuji otomatis sebelum diubah,
- website tetap cepat saat data dan trafik bertambah.

---

## Aturan Main Fase 3 (WAJIB)

1. **Refactor = perilaku tidak berubah.** Tidak ada perubahan tampilan, harga, alur pembayaran, URL publik, atau isi email. Kalau ditemukan bug saat refactor, catat dan buat PR terpisah.
2. **Satu tugas = satu branch = satu PR.** Judul PR diawali ID, misalnya `[S5] Kebersihan repository`.
3. **Semua test wajib tetap hijau** (saat ini 328 test). Tugas yang memindahkan logika wajib menambah test untuk logika yang dipindah.
4. **URL publik dan URL webhook TIDAK BOLEH berubah**, terutama:
   - `POST /api/payments/midtrans/notification` (terdaftar di dashboard Midtrans)
   - `/daftar/{link}`, `/pay-program/{uuid}`, `/pay-success/{uuid}`
   - `/sertifikat/validasi/{uuid}` (tercetak di QR sertifikat)
   - endpoint API LMS/APL
5. Urutan pengerjaan mengikuti tabel di bawah. Tugas berisiko rendah dulu, supaya fondasi (test, README, route) siap sebelum refactor besar.

---

## Ringkasan & Urutan

| Urutan | ID | Tugas | Estimasi | Risiko |
|---|---|---|---|---|
| 1 | S5 | Kebersihan repository, README, `.env.example` | 3–4 jam | Rendah |
| 2 | S3 | Perbaiki N+1 `Program` + aktifkan deteksi lazy loading | 3–4 jam | Rendah |
| 3 | S4 | Rapikan `routes/web.php` | 1 hari | Sedang |
| 4 | S2 | Pindahkan PHP mentah dari Blade ke model/komponen | 1–1,5 hari | Sedang |
| 5 | S1 | Pecah fat controller (checkout, katalog, referral) | 3–4 hari | Tinggi |

Total ±7–8 hari kerja. Bisa dicicil di sela pekerjaan rutin, satu PR per minggu.

---

## S5 — Kebersihan Repository

**Kondisi sekarang:**
- File sisa debugging masih ada di repo: `check_roles.php`, `htaccess` (duplikat `.htaccess` dengan sintaks rusak), `database/seeders/list_tables.php`, `public/mazer/assets/compiled/css/layout-rtl-backup.css`, `public/mazer/assets/compiled/css/layout-rtl-backup.rtl.css`.
- `README.md` masih bawaan Laravel.
- **`.env.example` tidak ada**, jadi developer/vendor baru tidak tahu env apa saja yang wajib diisi.

**Yang dikerjakan:**
1. Hapus kelima file di atas. Sebelum menghapus, `grep` nama file tersebut untuk memastikan tidak direferensikan di mana pun.
2. Buat `.env.example` berisi **semua** key yang dipakai `config/*.php`, **tanpa nilai rahasia**. Minimal:
   - App: `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG=false`, `APP_URL`, `TRUSTED_PROXIES`
   - DB, cache, session: `DB_*`, `CACHE_DRIVER`, `SESSION_DRIVER`, `SESSION_SECURE_COOKIE=true`
   - Midtrans: `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, `MIDTRANS_IS_PRODUCTION`, dan key lain di `config/midtrans.php`
   - Integrasi: `PESERTA_API_KEY`, `LMS_*` (termasuk `LMS_WEBHOOK_SECRET`)
   - Google login: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`
   - Mail, Meta Pixel, dan key lain yang ditemukan lewat `grep -rhoE "env\('[A-Z_]+'" config | sort -u`
3. Tulis ulang `README.md` (bahasa Indonesia, singkat):
   - Kebutuhan server (versi PHP, ekstensi: imagick, gd, dll.)
   - Cara setup lokal (clone → `composer install` → `.env` → `migrate --seed` → `php artisan test`)
   - Daftar env wajib produksi dan akibatnya bila kosong (contoh: `MIDTRANS_SERVER_KEY` kosong membuat aplikasi menolak jalan di produksi)
   - Langkah deploy cPanel (salin dari "Checklist Deploy" di `docs/TUGAS-DEVELOPER.md`)
   - Cron `schedule:run` dan URL webhook Midtrans
   - Tautan ke `docs/` (audit, tugas, checklist, LMS webhook)
4. Pastikan `SESSION_SECURE_COOKIE=true` sudah terpasang di `.env` produksi (cek langsung di server, bukan hanya di `.env.example`).

**Kriteria selesai:**
- [ ] Kelima file terhapus, test hijau, website lokal jalan normal.
- [ ] Developer yang belum pernah menyentuh proyek bisa setup lokal hanya dari README + `.env.example`. Uji dengan clone bersih.
- [ ] Setiap key di `.env.example` dipakai di `config/`, dan setiap `env()` di `config/` ada di `.env.example`.
- [ ] Cookie session di produksi memiliki flag `Secure` (cek lewat DevTools → Application → Cookies).

---

## S3 — N+1 Query pada `Program` + Deteksi Lazy Loading

**Kondisi sekarang:** `app/Models/Program.php:92-100`

```php
public function getStartDateAttribute($value)
{
    return $value ?? optional($this->schedules->first())->start_time;
}
public function getEndDateAttribute($value)
{
    return $value ?? optional($this->schedules->first())->end_time;
}
```

Masalahnya ada dua:
1. Setiap akses `$program->start_date` / `end_date` memuat seluruh jadwal program itu. Di halaman katalog yang menampilkan 20 program, ini jadi 20 query tambahan (N+1).
2. `schedules->first()` tidak diurutkan, jadi tanggal yang tampil bisa jadwal sembarang, bukan jadwal paling awal.

**Yang dikerjakan:**
1. Ubah accessor supaya tidak memicu query sendiri dan memakai jadwal paling awal:
   ```php
   public function getStartDateAttribute($value)
   {
       if ($value) {
           return $value;
       }

       return $this->relationLoaded('schedules')
           ? $this->schedules->sortBy('start_time')->first()?->start_time
           : null;
   }
   // end_date: pasangan dari jadwal yang sama (jadwal paling awal), bukan max end_time
   ```
2. Cari semua pemakai `start_date` / `end_date` (`grep -rn "start_date\|end_date" app resources`). Di setiap query sumbernya, tambahkan eager load `->with('schedules')` (atau `activeSchedules` sesuai kebutuhan).
3. Di `AppServiceProvider::boot()` tambahkan:
   ```php
   Model::preventLazyLoading(! $this->app->isProduction());
   ```
   Akibatnya, di lokal dan di test, setiap N+1 langsung menjadi error, sedangkan produksi tidak terdampak. Jalankan seluruh test dan buka halaman utama (beranda, katalog, detail program, artikel, dashboard admin, dashboard alumni). Perbaiki setiap error lazy loading dengan eager load di query sumbernya.

**Kriteria selesai:**
- [ ] Halaman katalog program: jumlah query tidak bertambah seiring jumlah program. Cek dengan Laravel Debugbar/Telescope lokal: 5 program dan 50 program menghasilkan jumlah query yang sama.
- [ ] Tanggal mulai yang tampil = jadwal paling awal. Tambahkan test.
- [ ] Seluruh test hijau dengan `preventLazyLoading` aktif.
- [ ] Tidak ada perubahan tampilan di halaman publik (bandingkan screenshot sebelum/sesudah).

---

## S4 — Rapikan `routes/web.php`

**Kondisi sekarang** (323 baris):
- Resource `pesan-program` **didaftarkan dua kali** (baris 175 dan 201), ditambah route manual `GET /admin/pesan-program` (baris 200).
- Prefix `/admin` ditulis manual di setiap route, dan middleware `auth` + `role:admin|super-admin` tersebar di beberapa grup.
- Nama route tidak seragam: `admin.program.*`, `pesan.program.*`, `pesan-program.*`, `getdataSertifikasi`, `getUsers`.
- Import tidak terpakai: `use App\Models\FbMessage;` dan `use App\Models\Partner;` (baris 39–40).
- 11 baris route yang di-comment.

**Yang dikerjakan:**
1. **Inventaris dulu.** Simpan output `php artisan route:list --json > storage/route-sebelum.json` sebelum mengubah apa pun.
2. Satukan route admin dalam satu grup:
   ```php
   Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin|super-admin'])->group(function () {
       Route::resource('pesan-program', PesanProgramController::class)->except(['create', 'store']);
       Route::get('pesan-webinar', [PesanProgramController::class, 'webinarIndex'])->name('pesan-webinar.index');
       // ... resource admin lainnya

       Route::middleware('role:super-admin')->group(function () {
           // route khusus super-admin (publish sertifikat, kelola user, dst.)
       });
   });
   ```
3. Hapus resource `pesan-program` ganda dan route manual yang tumpang tindih.
4. Seragamkan nama route admin ke pola `admin.<modul>.<aksi>`. **Setiap nama yang diganti wajib diganti juga di semua pemanggilnya**: `grep -rn "route('nama-lama'" app resources`, termasuk JavaScript di Blade (DataTables `ajax: '{{ route(...) }}'`).
5. Hapus import tidak terpakai dan route yang di-comment.
6. **URL publik tetap sama** (lihat Aturan Main nomor 4). Yang boleh berubah hanya nama route internal admin. Path URL admin sebaiknya juga tetap (`/admin/...`) supaya bookmark tim tidak rusak.
7. Bandingkan `route:list` sebelum dan sesudah. Setiap selisih harus disengaja dan dicatat di deskripsi PR.
8. Tambahkan `php artisan route:cache` ke checklist deploy (sudah aman sejak namespace `API` diperbaiki di PR #1).

**Kriteria selesai:**
- [ ] `php artisan route:list` tanpa error, tanpa duplikasi URI + method.
- [ ] `php artisan route:cache` berhasil.
- [ ] Test otorisasi (`RouteAuthorizationTest`) tetap hijau: guest/alumni tetap 403 di semua route admin.
- [ ] Klik-tes manual seluruh menu sidebar admin dan super-admin: tidak ada error "Route [x] not defined".
- [ ] Webhook Midtrans dan form pendaftaran tetap jalan (smoke test sandbox).

---

## S2 — Pindahkan PHP Mentah dari Blade

**Kondisi sekarang:** ada 61 blok `@php` di `resources/views`. Yang paling berat:
- `resources/views/layouts/admin/sidebar.blade.php`: 12 blok `@php` (hitung badge/menu per role).
- `resources/views/guest/show_program.blade.php` (halaman detail program, halaman terpenting untuk konversi):
  - data Meta Pixel (awal file)
  - label tipe pelaksanaan
  - `json_decode` kurikulum
  - query jadwal terdekat + `use Carbon\Carbon` di dalam view

**Yang dikerjakan:**
1. **Model `Program`:**
   - Cast `kurikulum` → `'array'`. Pastikan data lama yang berupa string JSON tetap terbaca. Tambahkan test dengan data kurikulum lama.
   - Accessor `nearest_schedule` (jadwal aktif terdekat yang belum berakhir).
   - Accessor `tipe_pelaksanaan_info` (mengembalikan `['icon' => ..., 'label' => ...]`).
2. **Komponen Blade `<x-meta-pixel>`** untuk event Meta Pixel (`ViewContent`, `InitiateCheckout`, `CompleteRegistration`). Isi event (content_ids, value, currency) **harus identik** dengan yang sekarang, karena data ini dipakai optimasi iklan Meta.
3. **Sidebar admin:** pindahkan perhitungan ke View Composer (`app/View/Composers/SidebarComposer.php`), daftarkan di `AppServiceProvider`. Badge/hitungan yang butuh query digabung atau di-cache singkat (misalnya 60 detik) supaya tidak menjalankan belasan query di setiap halaman admin.
4. Kerjakan dua file prioritas di atas lebih dulu. Blok `@php` lain cukup dirapikan bila menyentuh file tersebut, tidak wajib semuanya di PR ini.

**Kriteria selesai:**
- [ ] `show_program.blade.php` dan `sidebar.blade.php` tanpa query database dan tanpa `use` di dalam view.
- [ ] Event Meta Pixel identik sebelum/sesudah. Cek lewat Meta Pixel Helper (ekstensi Chrome) di halaman detail program dan halaman sukses daftar.
- [ ] Screenshot halaman detail program (desktop + mobile) dan sidebar admin identik sebelum/sesudah.
- [ ] Test untuk accessor `nearest_schedule`, `tipe_pelaksanaan_info`, dan cast `kurikulum`.

---

## S1 — Pecah Fat Controller

**Kondisi sekarang:**
- `PageController.php`: 705 baris, mencampur halaman statis, katalog, artikel, portofolio, form pendaftaran, perhitungan harga/fee/promo, Midtrans Snap, dan lead Meta Ads.
- `ReferralCodeController.php`: 492 baris, mencampur CRUD kode, validasi publik, laporan cashback, dan pembuatan akun alumni/reset password.
- `PesanProgramController.php`: 432 baris, mencampur DataTables HTML, export, sinkronisasi peserta, dan promote alumni.

**Prioritas tertinggi adalah alur checkout**, karena di situ uang berputar dan logikanya paling sering diubah (promo baru, biaya admin, DP).

**Yang dikerjakan (bertahap, boleh 2–3 PR):**

**PR S1-a: Checkout (wajib)**
1. `app/Http/Requests/StoreRegistrationRequest.php`: pindahkan seluruh aturan validasi dari `PageController::pesanProgramStore`.
2. `app/Services/Checkout/PricingService.php`: satu-satunya tempat menghitung harga, DP, biaya admin per metode bayar, diskon promo, dan cashback referral. Hasilnya berupa value object (`PriceQuote`: harga, admin_fee, discount_amount, cashback_amount, total).
3. `app/Actions/Checkout/CreateRegistration.php`: membuat pesanan dalam transaksi. Logika kunci kuota promo (`lockForUpdate`, cek `max_usage` di luar transaksi) **dipindah apa adanya**, termasuk komentarnya. Jangan disederhanakan, karena urutannya mencegah kuota jebol.
4. `CheckoutController`: memanggil Action, lalu memanggil Snap di luar transaksi, persis seperti sekarang (Snap gagal → pesanan `canceled`).
5. Controller cukup ±30 baris. Route `pesan.program.store` tetap di URL yang sama.

**PR S1-b: Halaman publik**
6. Pecah sisa `PageController` → `CatalogController` (program, jadwal), `ArticlePageController` (artikel, portofolio, galeri), `MetaLeadController` (lead Meta Ads). Halaman statis tanpa data → `Route::view()`.

**PR S1-c: Referral & pesanan admin**
7. Logika laporan cashback → `CashbackReportController` (sudah ada, satukan). Pembuatan akun alumni (dipakai di `ReferralCodeController` dan `PesanProgramController::promoteToAlumni`) → satu `Actions/Alumni/PromoteToAlumni`, supaya aturannya tidak tersebar di dua tempat.
8. Render HTML DataTables (badge status, tombol aksi) di `PesanProgramController` → partial Blade atau class kecil, bukan string HTML di controller.

**Kriteria selesai:**
- [ ] **Test `PricingService` untuk setiap kombinasi:** full vs DP, tiap metode bayar (biaya admin berbeda), promo nominal vs persen, promo global vs per program, referral (cashback, tanpa diskon), promo di pembayaran DP (harus ditolak/diabaikan sesuai aturan sekarang).
- [ ] Seluruh test pembayaran & kuota yang ada (`MidtransPaymentSyncTest`, `PesanProgramStoreQuotaTest`) hijau **tanpa diubah isinya**.
- [ ] Smoke test sandbox Midtrans: daftar dengan promo → bayar → otomatis lunas → kuota promo +1.
- [ ] Tidak ada controller di atas 300 baris; `PageController` hilang atau tinggal halaman ringan.

---

## Checklist Penutup Fase 3

- [ ] Semua PR S1–S5 merged, CI hijau.
- [ ] `docs/TUGAS-DEVELOPER.md` bagian Fase 3 ditandai selesai (3.1–3.5).
- [ ] README dan `.env.example` sudah dipakai minimal satu orang di luar developer utama untuk setup lokal.
- [ ] Deploy produksi memakai `config:cache`, `route:cache`, dan `view:cache` tanpa error.

Setelah Fase 3, tugas berikutnya adalah **3.6** (cakupan test bisnis kritis) dan **3.7** (skalabilitas: Redis, queue untuk PDF & LMS, object storage, evaluasi pindah ke VPS) di `docs/TUGAS-DEVELOPER.md`.
