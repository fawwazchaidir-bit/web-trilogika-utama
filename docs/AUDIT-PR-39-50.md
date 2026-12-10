# Audit PR #39–#50 (2026-12-07)

Basis: `main` @ `510e714`. Spesifikasi acuan:
- #39–#41: `docs/TUGAS-DEVELOPER-ADMIN-LOG-RESET-PASSWORD.md`
- #42–#50: `docs/TUGAS-DEVELOPER-PERBAIKAN-FITUR-EKSISTING.md`

Metode:
1. Review kode tiap PR terhadap spesifikasi, item per item.
2. Temuan kunci dicek ulang ke kode dan sebagian dibuktikan dengan test.
3. Simulasi merge **semua** PR ke `main` lalu menjalankan full test suite.

---

## 1. Ringkasan

| PR | Isi | Status | Yang harus diperbaiki sebelum merge |
|---|---|---|---|
| #42 | Satu klik S&K | ✅ **Siap merge** | — |
| #46 | Surat & sertifikat (S4, **S5 tenggat 1 Jan**, S6) | ✅ **Siap merge** | — (S6 halaman create/edit = tindak lanjut, lihat 3.#46) |
| #43 | Hapus akun aman, login Google | ✅ Siap merge | — (lihat konflik dengan #40, bagian 4) |
| #47 | Pendaftaran, pembayaran, promo | ✅ Siap merge | — |
| #49 | Login & infrastruktur | ✅ Siap merge | — (penjaga klik ganda ada di #42) |
| #44 | Halaman publik & privasi | 🟡 Hampir | CI merah karena format kode (1 baris) |
| #48 | Form admin & konten | 🟡 Hampir | 1 baris `withInput()` |
| #45 | Integrasi API APL & LMS | 🟡 Hampir | Konfirmasi tim LMS/APL soal kode status baru + simpan `course_id` |
| #50 | Dashboard data riil | 🟡 Hampir | Jejak audit tombol "Tandai batal" massal |
| #39 | Log aktivitas | 🔴 Belum | CI merah, **log page membocorkan secret**, migrasi gagal di MySQL bila ikut checklist, banjir log dari login |
| #40 | Kelola admin | 🔴 Belum | Token undangan tetap berlaku setelah akun aktif, fallback email gagal untuk alumni/guest |
| #41 | Reset password | 🔴 Belum | **Ganti password di profil membuat user langsung ter-logout** |

**Simulasi merge semua PR:**
- Konflik git hanya 2 dan keduanya bisa diselesaikan (bagian 4).
- Hasil test gabungan: **1.816 lulus, 13 gagal**. Ke-13 kegagalan itu akibat tabrakan antar-PR, bukan bug aplikasi (bagian 4).

---

## 2. Urutan merge yang disarankan

Semua pakai "Create a merge commit".

1. **#42**: siap sekarang.
2. **#46**: siap sekarang. Wajib live sebelum 1 Januari 2027 karena penomoran surat.
3. **#43**, **#47**, **#49**: siap sekarang.
4. **#44**, **#48**: setelah perbaikan 1 baris masing-masing.
5. **#45**: setelah tim LMS/APL mengonfirmasi (bagian 3).
6. **#39 → #40 → #41**: setelah perbaikan bagian 3.
   - #40 base-nya branch #39, dan #41 base-nya branch #40. Setelah #39 merge, **ubah base #40 ke `main`** dulu, begitu juga #41 setelah #40. Repo tidak memindahkan base otomatis.
   - Karena #43 sudah merge lebih dulu, #40 wajib menyelesaikan konflik di `UserController`/`user/index` (bagian 4.1).
7. **#50**: terakhir, setelah #39 masuk, supaya tombol "Tandai batal" bisa memakai `AuditLog::record`. Ada konflik ringan di `routes/web.php` dengan #40 (bagian 4.3).

---

## 3. Perbaikan per PR

### #39 Log aktivitas: 🔴 belum siap
1. **[Blocker] CI merah.** `pint` mempermasalahkan `ordered_imports` di 3 migrasi bawaan paket (`2026_12_07_151737_*`, `151738_*`, `151739_*`). Semua 1.268 test lulus. Perbaikan: `vendor/bin/pint` pada 3 file itu.
2. **[Blocker, keamanan] Halaman log membocorkan rahasia.**
   - **Lokasi:** `Admin/ActivityLogController.php:44` (`with(['causer','subject'])->select('activity_log.*')`).
   - **Masalah:** datatables ikut mengirim **seluruh model `subject`** di JSON.
   - **Contoh:** log perubahan Setting `midtrans_server_key` sudah menyamarkan nilai di kolom log, tetapi JSON yang sama memuat `subject.value` = server key **asli**. Pesanan ikut mengirim `snap_token`, alamat KTP, dan nomor HP.
   - **Perbaikan:** `->with(['causer:id,name,email'])` dan jangan kirim `subject`/`properties` mentah (`removeColumn` atau `only([...])`). Tambah test: respons tidak memuat nilai secret.
3. **[Should-fix] Migrasi gagal di MySQL bila mengikuti checklist.**
   - **Masalah:** migrasi memakai `config('activitylog.table_name')`. Checklist hanya menyuruh unggah migrasi lalu `migrate`. Tanpa `config/activitylog.php` di server, nama tabelnya kosong dan MySQL menolak. SQLite di test diam saja, jadi test tidak menangkapnya.
   - **Perbaikan:** tulis langsung `'activity_log'` di migrasi, atau ubah checklist: unggah config + `config:clear` sebelum `migrate`.
4. **[Should-fix] Tabel log bisa dibanjiri tanpa login.**
   - **Masalah:** setiap POST `/login` saat email terkunci menambah baris `login_terkunci`. `login_gagal` tercatat per email, dan rate limiter berbasis email+IP, sehingga mengganti-ganti email tidak pernah terbatasi. Akibatnya disk hosting bisa penuh.
   - **Perbaikan:** catat `login_terkunci` sekali per jendela kunci (`Cache::add`), dan tambahkan `throttle:20,1` per IP pada POST login.
5. **[Should-fix] Gagal mencatat log = gagal aksi bisnis.**
   - **Masalah:** bila insert log error, admin melihat "Gagal mempublish" padahal sertifikat/surat sudah terbit.
   - **Perbaikan:** isi `AuditLog::record` dibungkus `try { … } catch (\Throwable $e) { report($e); }`.
6. Nit:
   - `login_terkunci` mencatat admin korban sebagai "pelaku"; jadikan subjek saja.
   - Pola kunci sensitif di `AuditLog` dan `Setting` disatukan, dan tambahkan `pass|authorization|signature`.
   - Tambahkan index `created_at`.
   - Filter pelaku memakai subquery, bukan `whereIn` ribuan ID.
   - Tanggal filter yang tidak valid ditolak.

### #40 Kelola admin: 🔴 belum siap
1. **[Should-fix, keamanan] Token undangan tetap berlaku setelah akun aktif.**
   - **Masalah:** admin baru mengatur password lewat lupa-password, tetapi link undangan 24 jam (di email atau tersalin di chat) masih bisa dipakai untuk mereset passwordnya. Sudah dibuktikan dengan test.
   - **Perbaikan:** di callback reset, hapus token di **kedua** broker (`invites` dan `users`). Tolak broker `invites` bila `password_set_at` sudah terisi.
2. **[Should-fix] Fallback saat email gagal untuk alumni/guest menunjuk tombol yang tidak ada.**
   - **Masalah:** pesannya menyuruh "Salin Link Undangan", tetapi tombol itu hanya untuk staf. Akun jadi tanpa password yang diketahui.
   - **Perbaikan:** untuk non-staf pakai link reset, atau ubah pesan per role.
3. **[Should-fix] `password_set_at` hanya terisi saat reset.**
   - **Masalah:** user yang mendaftar biasa lalu dinaikkan jadi admin tampil "Belum aktivasi", dan tombol "Kirim link reset" ditolak.
   - **Perbaikan:** isi `password_set_at` di registrasi, ganti password alumni, `PromoteToAlumni`, atau saat `updateRole` bila password sudah ada.
4. Nit:
   - Migrasi backfill: `COALESCE(updated_at, created_at, NOW())`.
   - Toast menampilkan `&quot;` (escape ganda).
   - Route `admin.user.data` (`getUsers`) tidak dipakai di mana pun; hapus saja daripada menebak role.

### #41 Reset password: 🔴 belum siap
1. **[Blocker] Ganti password di profil langsung membuat user ter-logout.**
   - **Lokasi:** `routes/auth.php:58`: `PUT password` hanya `auth`, tanpa `auth.session`. `logoutOtherDevices()` mengganti hash, sehingga request berikutnya ke `/profile` (yang memakai `auth.session`) menganggap sesi ini sesi lama.
   - **Bukti:** sudah diuji, setelah PUT berhasil, `GET /profile` redirect ke `/login`.
   - **Perbaikan:** tambahkan `auth.session` ke route itu, atau perbarui `password_hash_web` di sesi setelah `logoutOtherDevices`. Tambah test: sesi yang sama tetap bisa membuka `/profile`.
2. **[Should-fix] Form ganti password alumni melewati aturan baru.**
   - **Lokasi:** `Alumni/AlumniController.php:72-95`.
   - **Masalah:** form masih `min:8` saja, sehingga `password123` diterima. `remember_token` dan `password_set_at` juga tidak diperbarui.
   - **Perbaikan:** `Password::defaults()` + pola `forceFill` yang sama dengan `PasswordController`.
3. **[Should-fix] Masih ada layar admin yang menampilkan password teks.**
   - **Lokasi:** `ReferralCodeController@store` (flash "Password: …") dan promote-to-alumni di `PesanProgramController` (JSON `password`). Ini melanggar kriteria selesai §5.
   - **Perbaikan:** buat akun dengan password acak dan kirim link reset (`PasswordResetLinks::kirim`).
4. Nit: "Salin link reset" untuk alumni sebaiknya hanya untuk super-admin; admin biasa cukup "kirim via email".

### #42 Satu klik S&K: ✅ siap
Semua poin terpenuhi di kedua halaman (form daftar dan halaman bayar). Tidak ada sisa referensi `agreeTerms`, dan tombol aktif kembali di semua jalur error. Nit: penanda `data-waktu-habis` di halaman bayar tidak pernah diisi; isi di cabang countdown habis.

### #43 Keamanan data: ✅ siap
FK `created_by` → SET NULL dengan nama FK dibaca dari `information_schema`, idempotent. Baris yatim `social_accounts` dibersihkan sebelum FK ditambahkan. Admin tidak bisa menghapus akunnya sendiri. Tidak ditemukan akses `creator->name` yang bisa null.

Nit: alumni/guest masih bisa menghapus akunnya sendiri, sehingga kepemilikan kode referralnya hilang. Ini keputusan produk.

### #44 Halaman publik & privasi: 🟡
1. **[Blocker CI] Format kode:** `tests/Feature/Payment/HalamanBayarStatusTest.php:102` melanggar `single_quote`. Run CI yang hijau adalah run *push* yang tidak memeriksa file ini. Perbaikan: `pint` file tersebut.
2. Nit: `data-waktu-habis` sama seperti #42. Halaman menganggap kedaluwarsa 24 jam dari `created_at`, sedangkan VA yang dipilih di jam ke-23 mungkin masih bisa dibayar (teks halaman sudah menjelaskan, cukup).

### #45 Integrasi API: 🟡
1. **[Should-fix] Kontrak API berubah.** Sertifikat yang sudah ada sekarang dijawab **200** (sebelumnya 201), lock timeout **503**, program terhapus **422**, dan APL tanpa email+NIK **422**.
   - **Tim LMS dan APL wajib diberi tahu dan mengonfirmasi** sebelum merge.
   - Usulan: ganti 503 menjadi 409, atau perpanjang tunggu lock.
2. **[Should-fix] S2.3 baru tuntas bila LMS mengirim `course_id`.**
   - **Masalah:** saat ini LMS belum mengirimnya, sehingga program yang judulnya diganti admin tetap memunculkan program duplikat (sudah tidak 500).
   - **Perbaikan:** saat program ditemukan lewat judul dan `course_id` dikirim, simpan `lms_course_id` ke program tersebut. Minta tim LMS mengirim `course_id`.
3. Nit: `Peserta::where('email')->first()` tambahkan `orderBy('id')`.

### #46 Surat & sertifikat: ✅ siap (S5 aman untuk tenggat 1 Januari)
**Tindak lanjut (PR kecil terpisah, boleh setelah merge):** halaman berdiri sendiri `sertifikat-kompetensi/create` dan `edit`, serta `SertifikatKompetensiController::update`, belum punya pilihan batch. Sertifikat yang dibuat dari sana masih memakai batch pertama. Tambahkan select batch yang sama dengan modal.

### #47 Pendaftaran, pembayaran, promo: ✅ siap
Aturan validasi baru sudah dicocokkan field per field dengan form dan tidak menolak input sah. Parameter `expiry` Snap valid.

Nit (opsional):
- `start_time` Snap = `created_at` pesanan, supaya jendela bayar dan jendela kuota persis sama.
- Kosongkan `paid_at` saat admin mengubah status kembali ke belum lunas.
- `PesanProgramDataTable:141` dan `EnrollmentController:22` juga pakai `PAID_STATUSES`.

### #48 Form admin & konten: 🟡
1. **[Should-fix, 1 baris]** `CategoryController.php:80`: penolakan "tidak boleh memilih diri sendiri sebagai induk" belum `->withInput()`.
2. **Cek produksi sebelum deploy:** kategori level-3 lama akan gagal divalidasi saat diedit.
   ```sql
   SELECT c.id, c.name FROM categories c JOIN categories p ON c.parent_id = p.id WHERE p.parent_id IS NOT NULL;
   ```
3. Nit:
   - `FbAdsController::update` belum memakai pengaman `basename`/`is_file` seperti `destroy`.
   - `accept` di input cover program menerima webp, tetapi validasi tidak.
   - File SVG lama partner/testimoni masih tersimpan di server; bersihkan sekali.

### #49 Login & infrastruktur: ✅ siap
Nit: dengan `LOG_LEVEL=warning`, log `Log::info` tidak tertulis. Pencatatan audit (termasuk #50) wajib memakai `warning` atau `AuditLog`.

### #50 Dashboard: 🟡
1. **[Should-fix] "Tandai batal" massal tanpa jejak.**
   - **Masalah:** hanya `Log::info` (yang hilang dengan `LOG_LEVEL=warning`) dan hanya jumlahnya, bukan daftar order.
   - **Perbaikan:** di dalam transaksi, ambil daftar `id`/`order_id`, update berdasarkan daftar itu, lalu catat lewat `AuditLog::record('pesanan_batal_massal', null, ['order_ids' => …])`. Ini butuh #39 sudah merge.
2. **[Should-fix] Jangan membatalkan order yang mungkin sudah dibayar di Midtrans.**
   - **Masalah:** bila cron mati lebih dari 72 jam, status lokal bisa basi.
   - **Perbaikan:** sinkronkan kandidat (`MidtransPaymentService::sync`) sebelum membatalkan, atau batasi ke `midtrans_status IS NULL` atau status gagal.
3. Nit:
   - Pembanding "30 hari" tidak sama panjang.
   - Pembanding "Tahun ini" bergeser di tahun kabisat (pakai `subYearNoOverflow`).
   - Email NULL di grafik terhitung satu.

**Catatan validasi CEO:** query E.5 di dokumen spesifikasi sudah saya perbarui dengan `AND deleted_at IS NULL`, sesuai implementasi.

---

## 4. Konflik antar-PR (hasil simulasi merge)

### 4.1 #43 × #40: `UserController::destroy` dan `user/index.blade.php` (konflik git)
Keduanya menambahkan penolakan hapus user.

**Penyelesaian** (dikerjakan di #40 karena #43 merge lebih dulu):
- Pakai versi #40 (transaksi + guard super-admin terakhir + `AuditLog`).
- Kondisi tolak = `$user->hasTransactionalData() || DataTerkaitAkun::ada($user)`. `DataTerkaitAkun` milik #43 mencakup pesanan berdasarkan email dan sertifikat berdasarkan peserta, yang tidak dicakup #40.
- Satu pesan sesuai spesifikasi: **"Akun ini punya data terkait. Gunakan fitur Suspend."**
- Satu kode status JSON (409, sesuai test #43).
- View: pakai `window.deleteUser` versi #40, yang sudah menampilkan alasan penolakan.
- Sesudahnya `HapusAkunDataTerkaitT1Test` (12 test) harus lulus.

### 4.2 #41 × #48: test S10 mengharapkan pesan bahasa Inggris (konflik semantik, hanya test)
#41 menambahkan `lang/id/validation.php`, sehingga pesan menjadi Bahasa Indonesia. `FormAdminErrorDanIsianLamaTest.php:104` masih mencari `'The name field is required.'`.

**Perbaikan:** tulis assertion bebas bahasa, misalnya `__('validation.required', ['attribute' => __('validation.attributes.name')])`, atau ambil pesan dari `session('errors')`. Kerjakan di PR yang merge belakangan.

### 4.3 #50 × #40: `routes/web.php` (konflik git ringan)
Keduanya menambah route di grup super-admin. Ambil keduanya.

Setelah 3 penyelesaian di atas, full suite gabungan diharapkan **1.829 test lulus**.

---

## 5. Hal yang perlu keputusan / tindakan di luar developer

1. **Tim LMS & APL:** konfirmasi kode status API baru (#45), dan minta LMS mengirim `course_id`.
2. **Produksi, sebelum deploy #48:** jalankan query kategori level-3 (3.#48).
3. **Produksi, sebelum deploy #39–#41:** SMTP sudah berjalan (lihat bagian 6 dokumen admin).
