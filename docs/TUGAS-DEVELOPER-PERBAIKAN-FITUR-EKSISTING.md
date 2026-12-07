# Tugas Developer: Perbaikan Bug Fitur yang Sudah Ada (Audit 2026-12-07)

Basis: `main` @ `510e714`. Cakupan: **hanya bug pada fitur yang sudah berjalan**. Tidak ada fitur baru di dokumen ini (fitur kelola admin, log aktivitas, dan reset password ada di `TUGAS-DEVELOPER-ADMIN-LOG-RESET-PASSWORD.md`).

Semua temuan sudah dicek ke kode (file:baris di bawah). Temuan yang sudah tercatat di dokumen lain (DP > harga, harga desimal, batas fee QRIS, kuota jadwal, branch protection, dan semua isu admin/password) **tidak** diulang di sini.

Audit ini diminta untuk prioritas sedang-rendah, tapi 4 temuan ternyata berat. Keempatnya ditaruh paling atas supaya tidak terlewat.

---

## Ringkasan dan urutan PR

| PR | Tema | Isi | Prioritas |
|---|---|---|---|
| **PR-1** | Keamanan data | T1, S12 | **Tinggi**, kerjakan pertama |
| **PR-2** | Halaman publik & privasi | T2, T4, R1, R9 | **Tinggi** |
| **PR-3** | Integrasi API (APL & LMS) | T3, S1, S2, S3 | **Tinggi** |
| **PR-4** | Surat & sertifikat | S4, **S5 (wajib live sebelum 1 Jan 2027)**, S6 | Sedang, ada tenggat |
| **PR-5** | Pendaftaran, pembayaran, promo | S7, S8, S9, R2, R3, R4, R5 | Sedang |
| **PR-6** | Form admin & konten | S10, S11, S14, R11–R15 | Sedang |
| **PR-7** | Login & infrastruktur | S13, R6, R7, R8, R10, R16 | Rendah |

**Quick win tanpa coding (hari ini juga):** ubah `.env` produksi menjadi `LOG_CHANNEL=daily` dan `LOG_LEVEL=warning`, lalu `php artisan config:clear` (lihat S13).

Setiap PR wajib: test untuk tiap temuan (skenario pemicu di bawah dijadikan test), full suite hijau, CI hijau. Base setiap PR = `main` terbaru (jangan stacked).

---

## A. Prioritas TINGGI

### T1. Menghapus akun admin ikut menghapus semua surat, kode promo, dan kode referral buatannya
- **Lokasi:**
  - `created_by ... onDelete('cascade')` di `database/migrations/2026_01_28_153000_create_surats_table.php:31`, `2026_02_05_083500_create_promo_codes_table.php:26` dan `2025_12_23_135647_create_referral_codes_table.php:23`.
  - Dipicu oleh `UserController::destroy` (`app/Http/Controllers/UserController.php:173`) dan `ProfileController::destroy` (`:46-61`).
- **Dampak:**
  - Staf keluar, akunnya dihapus. Semua surat yang ia buat ikut hilang, sehingga QR verifikasi surat yang sudah dikirim ke mitra jadi "tidak valid".
  - Semua kode promo/referral buatannya ikut terhapus. Order yang memakai kode itu kehilangan kaitannya, cashback alumni yang belum ditransfer hilang dari laporan, dan riwayat promo hilang.
  - Data ini **tidak bisa dikembalikan**.
- **Masalah kedua:** setiap admin/super-admin bisa menghapus akunnya sendiri lewat `/profile` (cukup isi password). Jalur ini melewati `UserPolicy` (larangan hapus diri sendiri dan proteksi super-admin terakhir).
- **Perbaikan:**
  1. Migrasi baru: `created_by` di `surats`, `promo_codes` dan `referral_codes` diubah menjadi `nullable()` + `nullOnDelete()`. Cek dulu nama FK sebenarnya di produksi dengan `SHOW CREATE TABLE`, karena migrasi `promo_codes` dibungkus `if (!Schema::hasTable(...))`.
  2. `UserController::destroy`: tolak hapus bila user masih punya order, sertifikat, surat, atau kode. Tampilkan pesan "Akun ini punya data terkait. Gunakan fitur Suspend." (suspend dibuat di PR-B dokumen admin).
  3. `ProfileController::destroy`: `abort_if($user->hasAnyRole(['admin','super-admin']), 403)`. Sembunyikan form "Delete Account" untuk role tersebut di `resources/views/profile/edit.blade.php`.
- **Test:** hapus admin pembuat kode → kode dan surat tetap ada dengan `created_by = null`. Admin mengirim `DELETE /profile` → 403.

### T2. Halaman program publik error 500 bila kolom "link" kosong
- **Lokasi:** `resources/views/guest/show_program.blade.php:538` dan `:558` (`route('mendaftar.program', $program->link)`); `app/Http/Requests/ProgramRequest.php:59` (`link` boleh kosong).
- **Dampak:** program yang disimpan tanpa link dan sudah punya jadwal terbuka membuat `/program/{slug}` mati total (500). Program dengan kursus LMS langsung dibuatkan jadwal Self-Paced, jadi halamannya mati sejak disimpan. Ini halaman jualan utama.
- **Perbaikan:**
  - Saat simpan, bila `link` kosong, isi otomatis dengan slug (pola yang sama sudah dipakai webhook LMS).
  - Data lama: migrasi data `UPDATE programs SET link = slug WHERE link IS NULL OR link = ''` (pastikan tidak bentrok dengan unique).
  - View: guard `@if($program->link)`.
- **Test:** buat program tanpa link + jadwal terbuka → `/program/{slug}` 200 dan tombol daftar mengarah ke link yang terisi.
- **Cek produksi sekarang:** `SELECT id, title, slug FROM programs WHERE (link IS NULL OR link = '') AND deleted_at IS NULL;`. Kalau ada hasil, halaman program tersebut kemungkinan sedang error.

### T3. Push data dari APL bisa menimpa data peserta lain
- **Lokasi:** `app/Http/Controllers/API/PesertaController.php:51-53` (`where('email', ...)->orWhere('nik', ...)`) dan `:27` (`unique:pesertas,nik`).
- **Dampak:** bila APL mengirim email tanpa NIK, query menjadi `... OR nik IS NULL` dan mengambil peserta **lain** yang NIK-nya kosong. Nama, alamat, dan program peserta itu ditimpa, sehingga sertifikatnya menampilkan orang yang salah. Peserta tanpa NIK banyak, termasuk semua yang dibuat lewat API sertifikat LMS.
- **Masalah kedua:** aturan `unique:pesertas,nik` membuat kiriman ulang NIK yang sudah ada selalu ditolak (422), sehingga cabang "update peserta lama" tidak pernah jalan.
- **Perbaikan:**
  - Bangun pencarian hanya dari kunci yang terisi: `when($email, ...)` dan `when($nik, ...)`. Tolak (422) bila keduanya kosong.
  - Hapus `unique` dari validasi, atau abaikan id peserta yang cocok.
- **Test:** ada peserta A dengan NIK null. Push `{email: b@x, nik: null}` → peserta baru B dibuat, data A tidak berubah. Push ulang NIK yang sama → update, bukan 422.

### T4. Halaman verifikasi sertifikat publik menampilkan NIK lengkap, dan halaman scanner QR rentan XSS
- **Lokasi:**
  - NIK: `resources/views/certificates/validasi.blade.php:60`.
  - Scanner: `resources/views/certificates/scanner.blade.php:110-133` (`innerHTML` memuat `nama_peserta` dan `uuid` dari isi QR tanpa escape).
  - Data API: `app/Http/Controllers/SertifikatPublicController.php:97-98` (`program->nama`, `schema->nama`, padahal kolomnya `title`/`judul`).
- **Dampak:**
  - **Privasi (UU PDP):** QR di setiap sertifikat dibuka siapa saja (HRD, LinkedIn), dan halamannya menampilkan 16 digit NIK pemilik.
  - **XSS:** QR palsu berisi URL validasi + potongan script akan menjalankan script di domain kita saat dipindai di halaman scanner.
  - Scanner selalu menampilkan "Program : null".
- **Perbaikan:**
  - NIK disamarkan (`3404********0001`) atau dihapus dari halaman publik.
  - Scanner: susun hasil dengan `textContent`/escape, `encodeURIComponent(uuid)`, dan hanya terima uuid berformat UUID valid.
  - API: pakai `program->title` dan `schema->judul`.
- **Test:** halaman validasi tidak memuat NIK utuh. Respons API scanner berisi judul program yang benar.

---

## B. Prioritas SEDANG

### S1. API sertifikat LMS membuat sertifikat ganda saat LMS mengulang request
- **Lokasi:** `app/Http/Controllers/API/LmsCertificateController.php:77-89`.
- **Dampak:** timeout/retry dari LMS menghasilkan 2+ sertifikat terbit untuk orang dan program yang sama, dan nomor urut resmi ikut terpakai.
- **Perbaikan:** sebelum membuat, cari sertifikat terbit untuk peserta + program yang sama dan kembalikan itu. Lebih kuat lagi: terima `external_ref` dari LMS + unique index.

### S2. API sertifikat LMS error 500 pada input umum
- **Lokasi:** `LmsCertificateController.php:43`, `:66-71`, `:132-141`.
- **Tiga penyebab:**
  1. `getDefaultLmsSchema()` membuat schema dengan `status = 'aktif'` (enum hanya `active`/`inactive`) tanpa `jenis` dan `nomor` yang wajib. Setiap panggilan tanpa `schema_id` gagal.
  2. `jenis_kelamin` divalidasi `Laki-Laki/Perempuan`, padahal kolomnya enum `L/P`.
  3. Program dicari dari judul (`firstOrCreate` by title). Bila admin mengganti judul, API mencoba membuat program baru dan bentrok di `link` yang unique.
- **Perbaikan:**
  1. Schema default diisi `jenis`, `nomor`, `status = 'active'`.
  2. Petakan `Laki-Laki→L`, `Perempuan→P` (atau validasi `in:L,P`).
  3. Cari program lewat `lms_course_id`.

### S3. Webhook LMS menghidupkan lagi program yang sudah dihapus admin
- **Lokasi:** `app/Http/Controllers/API/LmsWebhookController.php:386-390` (lookup tanpa `withTrashed()`).
- **Dampak:** admin menghapus program, lalu kursusnya diedit di LMS. Program baru dibuat otomatis dengan slug `-2` dan langsung bisa dibeli lagi.
- **Perbaikan:** cari dengan `withTrashed()`. Bila program ter-hapus, abaikan event (catat log info), jangan buat ulang.

### S4. Admin biasa bisa menghapus surat yang sudah terbit
- **Lokasi:** `app/Http/Controllers/SuratController.php:183-203`; tombol di `resources/views/surat/partials/actions.blade.php`.
- **Dampak:** surat yang sudah dikirim ke mitra dihapus. QR-nya jadi "tidak valid" dan nomornya bisa terpakai ulang.
- **Perbaikan:** samakan dengan sertifikat. Bila `isPublished()`, hanya super-admin yang boleh menghapus (selain itu 403), dan tombol disembunyikan untuk admin biasa.

### S5. Penomoran surat otomatis bentrok di pergantian tahun — **WAJIB live sebelum 1 Januari 2027**
- **Lokasi:** `app/Services/SuratService.php:58` dan `:100` (`whereYear('created_at', $year)`, padahal `$year` berasal dari `tanggal_surat`).
- **Dampak:**
  1. Draf yang dibuat Desember tetapi bertanggal Januari terbit sebagai `001/.../2027`.
  2. Surat pertama yang dibuat Januari juga dihitung `001` dan bentrok di unique `nomor_surat`.
  3. Publish gagal dengan pesan umum "Gagal mempublish surat". Semua surat otomatis berikutnya untuk tipe itu ikut gagal.
- **Perbaikan:** ambil nomor terakhir dengan `whereYear('tanggal_surat', $year)` untuk `tipe` yang sama (atau cari nomor maksimum yang berakhiran `/{$year}`). Terapkan di kedua tempat.
- **Test:** surat A dibuat 28 Des 2026 dengan tanggal 2 Jan 2027, lalu surat B dibuat 5 Jan 2027 → B mendapat nomor `002`.

### S6. Sertifikat kompetensi mencetak tanggal batch yang salah, atau error 500
- **Lokasi:**
  - `app/Services/SertifikatService.php:658` (`ProgramSchedule::where('program_id', ...)->first()`).
  - `resources/views/certificates/sertif-kompetensi-pdf.blade.php:191`.
  - `resources/views/certificates/sertif-kompetensi-preview.blade.php:288`.
- **Dampak:** program dengan lebih dari satu batch membuat semua sertifikat mencetak durasi batch pertama. Program tanpa jadwal + schema `use_jpl` membuat preview dan unduhan 500.
- **Perbaikan:**
  - Tambah `program_schedule_id` (nullable) ke `sertifikat_kompetensis`, seperti `e_sertifs`, dan pilih batch di modal submit. Fallback ke batch pertama bila kosong.
  - View: `$schedule?->`.

### S7. Detail pesanan di admin error 500 bila programnya sudah dihapus
- **Lokasi:** `app/Http/Controllers/PesanProgramController.php:89` (`Program::where(...)->first()` tidak memuat program terhapus); view `resources/views/pesan_program/show.blade.php:14` dan `:91`.
- **Perbaikan:** pakai `$pesanProgram->program` (relasinya sudah `withTrashed`) dan `?->title ?? '(Program terhapus)'` di view. Lakukan hal yang sama di `CheckoutController::pay` supaya pendaftar yang sudah bayar tidak mendapat 404.

### S8. Formulir pendaftaran error 500 untuk alamat panjang atau tanggal lahir aneh
- **Lokasi:** `app/Http/Requests/StoreRegistrationRequest.php:28-39` (semua aturan hanya `required`); textarea alamat di `form_daftar_program.blade.php:255,271` tanpa `maxlength`.
- **Dampak:** alamat lebih dari 255 karakter, atau tahun lahir salah ketik (`20255`), memicu error MySQL "Data too long" atau tanggal invalid. Calon peserta melihat "Server Error" dan **pendaftarannya hilang**. Ini kebocoran konversi langsung.
- **Perbaikan:** `string|max:255` di semua field teks, `date|before:today|after:1940-01-01` di `tgl_lahir`, dan `maxlength="255"` di input/textarea.

### S9. Kuota kode promo/referral bisa terlampaui oleh pembayaran yang telat
- **Lokasi:**
  - `app/Actions/Checkout/RequestSnapToken.php:406-438` (tidak ada `expiry` di parameter Snap).
  - `app/Models/Concerns/ReservesUsageQuota.php:36` (slot ditahan 24 jam).
  - `MidtransPaymentService::markPaid` (tidak mengecek ulang kuota).
- **Dampak:** VA bank bisa dibayar setelah slot kuota dilepas, sehingga kode `max_usage = 1` terpakai 2 kali.
- **Perbaikan:** tambahkan `'expiry' => ['unit' => 'hour', 'duration' => config('payment.promo_reservation_hours', 24)]` di parameter Snap, supaya jendela bayar sama dengan jendela reservasi.

### S10. Banyak form admin tidak menampilkan pesan error dan mengosongkan isian
- **Lokasi:** `programs/add_program`, `article/add_article`, `article/edit_article`, `portofolio/add_portofolio`, `portofolio/edit_portofolio`, `program_schedules/create` dan `edit`, `testimonial/create` (semuanya di `resources/views/`). Tidak ada `old()` / `@error`, dan `layouts/admin/main.blade.php` tidak punya tampilan error global.
- **Dampak:** admin mengunggah cover 3 MB → form kembali kosong tanpa pesan, dan artikel panjang hilang. Ini membuang waktu tim konten.
- **Perbaikan:**
  1. Satu blok `@if($errors->any())` di layout admin.
  2. `old()` di field form-form tersebut.
  3. Untuk editor Quill, pakai pola hidden `content-old` seperti di `edit_program`.

### S11. Simpan program/kategori error 500 karena link/slug kembar
- **Lokasi:**
  - `ProgramRequest.php:59`: `link` tanpa aturan `unique`, padahal kolomnya unique.
  - `app/Models/Program.php`: `sluggable()` tanpa `'includeTrashed' => true`, sehingga judul milik program yang sudah dihapus bentrok di slug.
  - `CategoryController.php:37`, `:75`: slug kategori dari nama tanpa cek unik.
- **Perbaikan:**
  - Program: `Rule::unique('programs','link')->ignore($id)` (termasuk baris terhapus) dan `'includeTrashed' => true`.
  - Kategori: validasi slug unik, atau beri akhiran `-2`, `-3` otomatis.

### S12. Akun Google tidak bisa login lagi setelah akunnya pernah dihapus
- **Lokasi:** `database/migrations/2024_03_14_040239_create_social_accounts_table.php:16` (`user_id` tanpa FK); `app/Http/Controllers/Auth/SocialiteController.php:65-71`.
- **Dampak:** baris `social_accounts` yatim tertinggal. Login Google orang itu selamanya ditolak, bahkan setelah daftar ulang. Calon peserta hilang.
- **Perbaikan:**
  - Di `findOrCreateUser`: bila `$socialAccount->user` null, hapus baris yatim lalu lanjutkan alur normal.
  - Migrasi: bersihkan baris yatim, lalu tambah FK `user_id → users.id` `cascadeOnDelete()`.

### S13. File log tidak pernah dirotasi dan mencatat level debug
- **Lokasi:** `config/logging.php:57` (`stack` → `single`); `.env.example` (`LOG_LEVEL=debug`).
- **Dampak:** `storage/logs/laravel.log` membesar terus (notifikasi Midtrans dan sync pembayaran tiap 10 menit). Kuota disk cPanel penuh → sesi dan upload gagal → situs error.
- **Perbaikan:**
  - Kode: ubah `stack` menjadi `['daily']`, dan set `.env.example` `LOG_LEVEL=warning`.
  - Produksi (bisa langsung hari ini): ubah `.env` + `config:clear`, lalu cek ukuran `laravel.log` dan arsipkan/hapus bila sudah besar.
  - Tambahkan ke `CHECKLIST-DEPLOY-FINAL.md`.

### S14. Tambah/edit peserta dengan alamat kosong error 500
- **Lokasi:** `app/Http/Controllers/PesertaController.php:77`, `:120` (validasi `nullable`), sedangkan kolom `alamat` NOT NULL (`2025_12_02_100000_create_pesertas_table.php:25`).
- **Perbaikan:** jadikan `alamat` `required` di form, atau buat kolomnya nullable. `destroy` juga perlu menghapus file foto peserta.

---

## C. Prioritas RENDAH

| # | Masalah | Lokasi | Perbaikan |
|---|---|---|---|
| R1 | Halaman bayar tetap menampilkan "Bayar sekarang" untuk order lunas/batal/kedaluwarsa. Hitung mundur dipatok 2 jam, padahal jendela bayar 24 jam. | `resources/views/guest/payment.blade.php:12, 97-112, 299` | Bercabang sesuai `status`: tampilkan "Lunas" atau "Dibatalkan/Kedaluwarsa", sembunyikan tombol dan script Snap. Hitung mundur dari batas kedaluwarsa sebenarnya. |
| R2 | Kolom "Pendidikan" di export Excel selalu kosong (typo). "Tanggal Lunas" kosong untuk order yang ditandai lunas manual oleh admin. | `app/Exports/PesanProgramExport.php:43` (`pedidikan`); `PesanProgramController::update:134` | Perbaiki nama atribut. Isi `paid_at = now()` saat status berubah ke lunas dan `paid_at` masih kosong. |
| R3 | Kode promo dan referral bisa sama persis. Bila sama, yang terpakai selalu promo dan alumni tidak dapat cashback. | `PromoCodeController:150,200`, `ReferralCodeController:205,235`, `PromoCodeValidationController:315` | Cek keunikan lintas kedua tabel, termasuk di generator kode otomatis. |
| R4 | Diskon/cashback persen bisa lebih dari 100%. | `PromoCodeController:152,202`, `ReferralCodeController:81,238` | `max:100` bila `is_percentage`. Batasi juga di `calculateDiscount` agar tidak melebihi harga. |
| R5 | Laporan cashback melewatkan order lama berstatus `full`/`dp`. | `CashbackReportController.php` (10 tempat), `CashbackTransactionsDataTable.php:26` | Pakai `MidtransPaymentService::PAID_STATUSES`. |
| R6 | Admin yang juga punya role alumni (misalnya pernah tes pesan dengan email sendiri) selalu mendarat di `/alumni` setelah login. | `AuthenticatedSessionController.php:33-35`, `PromoteToAlumni.php:27-28` | Cek role admin dulu. `PromoteToAlumni` jangan menambah role alumni ke akun admin. |
| R7 | Lencana "Anda sudah diterima oleh admin" muncul untuk status apa pun (salah prioritas operator `??`). | `DashboardController.php:30` | `if (($data->status ?? '') === 'diterima')`. |
| R8 | Login Google mengabaikan halaman tujuan awal. | `SocialiteController.php:57` | `redirect()->intended(route('dashboard'))`. |
| R9 | Belum ada halaman error 404/403/419/500 berbahasa Indonesia. Halaman 419 "PAGE EXPIRED" sering muncul di form login/daftar. | `resources/views/errors/` (baru ada 429 dan 503) | Buat 4 view dengan gaya `429.blade.php`, plus tombol kembali/muat ulang. |
| R10 | User yang terhubung Google tidak pernah bisa mengganti password lewat profil, walau sudah membuat password. | `resources/views/profile/edit.blade.php:15`; `Alumni/AlumniController.php:86` | Tampilkan form berdasarkan `blank($user->password)`, bukan berdasarkan ada tidaknya akun sosial. |
| R11 | Portofolio tanpa tanggal tersimpan dengan `created_at` NULL, sehingga tampil paling bawah dan tanggalnya berubah tiap hari. | `PortofolioController.php:87,144` | `$request->input('created_at') ?: now()`. |
| R12 | Tag artikel tersinkron sebelum validasi, tidak bisa dikosongkan, dan tag kosong/berspasi ikut tersimpan. | `ArticleController.php:136-146` | Validasi dulu, `trim` + `array_filter`, sinkronkan juga saat kosong. |
| R13 | Thumbnail FB Ads di admin rusak, dan hapus FB Ads/testimoni meninggalkan file. | `FbAdsController.php:32,159`, `TestimonialController.php:125` | Path `asset('image/fbadds/...')` + `unlink(public_path(...))`; hapus foto saat testimoni dihapus. |
| R14 | Logo partner dan foto testimoni menerima SVG (bisa berisi script). | `PartnerController.php:59,96`, `TestimonialController.php:68,100` | `mimes:jpeg,png,jpg,gif,webp`, tanpa svg. |
| R15 | Kategori induk yang punya sub-kategori bisa dipindah ke bawah kategori lain, sehingga program di level ketiga hilang dari katalog. | `CategoryController.php:70-80` | Tolak `parent_id` bila kategori punya anak. `parent_id` hanya boleh kategori level atas. |
| R16 | Lain-lain kecil | lihat daftar | Lihat daftar di bawah tabel. |

**Rincian R16:**
- `CatalogController`: urutan harga/tanggal tanpa tiebreaker `id`, sehingga program bisa dobel atau hilang antar-halaman.
- `FbMessageController::updateStatus` dan `DataSertifikasiController::updateStatus`: ganti `find()` dengan `findOrFail()`. Status di `DataSertifikasiController` divalidasi `in:` daftar yang sah.
- `MetaLeadController::store`: `max:255` di `name`, `exists:fb_ads,id` di `fbads_id`.
- Judul artikel/portofolio: `max:255`.
- `LmsService`: set `Http::timeout(15)` agar klik enroll admin tidak menggantung.
- Teks "Copy Semua" di halaman enrollment: URL login harus URL LMS, bukan `config('app.url')`.
- Tombol konfirmasi di modal pendaftaran: disable saat request berjalan (cegah klik ganda).

---

## D. Catatan untuk CEO/QA (cek di staging setelah tiap PR)

- [ ] PR-1: hapus akun staf uji coba → surat, promo, dan referral buatannya tetap ada.
- [ ] PR-2: buka halaman verifikasi sertifikat → NIK tersamar. Buka program tanpa link → tidak error.
- [ ] PR-3: minta tim LMS/APL mengirim data uji 2 kali → tidak ada peserta tertimpa dan tidak ada sertifikat ganda.
- [ ] PR-4: buat surat bertanggal Januari 2027 dari bulan Desember, lalu buat surat lain → nomor tidak bentrok.
- [ ] PR-5: daftar dengan alamat panjang → tersimpan. Export Excel → kolom Pendidikan terisi.
- [ ] PR-6: upload cover terlalu besar → muncul pesan error dan isian tidak hilang.
- [ ] PR-7: buka URL ngawur → halaman 404 berbahasa Indonesia.
