# Audit Ulang PR #39, #40, #41, #44, #48, #50 (2026-12-08)

- **Basis:** `main` @ `2bfbbf8` (sudah memuat #42, #43, #45, #46, #47, #49).
- **Acuan:** audit putaran 1 di `docs/AUDIT-PR-39-50.md`.
- **Metode:** cek tiap temuan lama ke kode terbaru. Perbaikan yang dulu dibuktikan dengan test dibuktikan ulang. Lalu simulasi merge ke `main` terbaru + test.

| PR | Head | Status | Sisa sebelum merge |
|---|---|---|---|
| #39 Log aktivitas | `59980cc` | 🟡 Hampir | (1) `AuditLog::record` dibungkus try/catch; (2) selesaikan 1 konflik `UserController::destroy` |
| #40 Kelola admin | `4cc3aa3` | 🟡 Hampir | (1) pesan gagal-email untuk alumni/guest; (2) konflik `destroy` (409 + `DataTerkaitAkun`) |
| #41 Reset password | `26ba7db` | 🟡 Hampir | Selesaikan 6 file konflik dengan `main` + sesuaikan 3 test |
| #44 Halaman publik | `9b2afd1` (tidak berubah) | 🟡 | CI merah: format kode 1 baris |
| #48 Form admin | `466be8d` (tidak berubah) | 🟡 | `->withInput()` 1 baris (+ test S10 bila #41 merge lebih dulu) |
| #50 Dashboard | `6182762` (tidak berubah) | 🟡 | Jejak audit + sinkron Midtrans sebelum "Tandai batal" massal |

**Hasil simulasi:**
- #44 + #48 + #50 di atas `main` terbaru: tanpa konflik, **1.732 test lulus**. Yang tersisa hanya 1 temuan format kode (#44).
- #39: 1 konflik. #41 (termasuk #39/#40): 6 file konflik, dan setelah diselesaikan hanya test yang perlu disesuaikan.

---

## 1. PR #39 Log aktivitas

| Temuan putaran 1 | Status |
|---|---|
| CI merah (Pint) | ✅ Beres |
| **Halaman log membocorkan secret/data pribadi** | ✅ Beres. Respons dibatasi `only(RESPONSE_COLUMNS)`, causer hanya `id,name,email`. Ada test yang memastikan hash password, `remember_token`, data pribadi, dan secret Setting tidak muncul di seluruh respons. |
| Migrasi gagal di MySQL (nama tabel dari config) | ✅ Beres (`?: 'activity_log'`, idempotent) |
| Banjir log tanpa login | ✅ Beres. `throttle:login` per IP (30/menit, 300/jam), batas penulisan log per IP/global, `login_terkunci` maksimal 1 baris per akun+IP per menit. `CACHE_DRIVER` tidak diubah. |
| **Gagal tulis log = gagal aksi bisnis** | ❌ **Belum** |
| Nit: pelaku `login_terkunci` = korban | ❌ Belum |
| Nit: index `created_at`, filter pelaku pakai subquery | 🟡 Sebagian |
| Baru: nilai Setting hanya dicatat untuk kunci daftar putih | ✅ Benar. Tidak ada kunci rahasia di daftar putih. |

**Wajib sebelum merge:**
1. **`app/Support/AuditLog.php:59-74`**: bungkus isi `record()` dengan `try { … } catch (\Throwable $e) { report($e); return null; }`. Lakukan hal yang sama di `AuditsChanges::tapActivity`.
   - **Kenapa wajib:** kalau tulis log gagal setelah aksinya terjadi, admin melihat error padahal aksinya sudah jalan.
   - **Contoh:** password alumni sudah diganti tetapi admin dapat 500; sertifikat sudah terbit tetapi muncul "Gagal mempublish"; login peserta 500.
2. **Konflik `UserController::destroy`** dengan #43: urutannya `authorize` → guard `DataTerkaitAkun::ada()` (409/redirect) → `AuditLog::record('user_dihapus', …)` → `delete()` → respons versi `main`. Dengan urutan ini, hapus yang ditolak tidak tercatat sebagai penghapusan. (Auditor sudah menguji urutan ini: 606 test lulus.)

**Nit (boleh menyusul):**
- `LogAuthActivity.php:88`: causer `null`, user cukup jadi subjek.
- Tambah index `created_at`.
- Filter pelaku pakai subquery `User::select('id')`, bukan `pluck()`.
- Kunci ringkasan `AuthLogLimiter` ditambah `{kelompok}`.

---

## 2. PR #40 Kelola admin

| Temuan putaran 1 | Status |
|---|---|
| **Token undangan tetap berlaku setelah akun aktif** | ✅ Beres, dibuktikan ulang dengan test. Token kedua broker dicabut saat password diset, token diklaim dengan lock + DELETE tunggal, dan undangan ditolak bila password sudah ada. |
| Pesan gagal-email untuk alumni/guest menunjuk tombol khusus staf | ❌ **Belum** (`UserController@store`, pesan di baris 169 versi #41) |
| `password_set_at` hanya terisi saat reset | ✅ Beres (registrasi + hook `saving`) |
| Nit: `Role::findById('2')` | ✅ Diganti `User::role('admin')` |
| Nit: backfill `COALESCE(…, NOW())`, toast `&quot;`, route mati `admin.user.data` | ❌ Belum |

**Wajib sebelum merge:**
1. Pesan gagal-email dibedakan per role. Untuk staf: "Salin Link Undangan / Kirim Ulang Undangan". Untuk alumni/guest: "Salin Link Reset".
2. **Konflik `destroy` dengan #43:**
   - Pakai transaksi + guard super-admin terakhir dari #40.
   - Kondisi tolak: `hasTransactionalData() || DataTerkaitAkun::ada($user)`, dengan pesan `DataTerkaitAkun::PESAN` dan JSON **409** `{"message": PESAN}`.
   - Sukses JSON: `{"message":"data berhasil di hapus"}`. Test T1 di `main` memakai `assertExactJson`.
   - Ubah `KelolaAdminTest:494` dan `:510` dari 422 ke 409.
   - View: pakai versi #40/#41 (sudah menampilkan `body.message`).

---

## 3. PR #41 Reset password

| Temuan putaran 1 | Status |
|---|---|
| **[Blocker] Ganti password di profil langsung logout** | ✅ Beres, dibuktikan dengan simulasi sesi file sungguhan. Sesi yang sama tetap masuk dan sesi lain terputus. Login biasa, remember-me, Google, dan lupa-password tidak menyebabkan logout tak terduga. |
| Form ganti password alumni melewati aturan baru | ✅ Beres (`Password::defaults()` + `GantiPasswordAktif`) |
| Password teks di flash referral & JSON promote-to-alumni | ✅ Beres (diganti link undangan) |
| Password teks di halaman enrollment LMS (`credentials`, tugas **T-4**) | ❌ Belum. Hanya disamarkan + `no-store`; "Copy Semua" masih menyalin password. **Dikerjakan sebagai PR terpisah** (lihat bagian 5). |
| Nit: admin biasa bisa menyalin link reset alumni | Tidak diubah (disengaja). Diterima. |
| Baru: daftar password umum diperluas | Wajar. "Hello World 2025" dan "Mymaster5" ditolak, frasa normal lolos, performa aman. Pastikan pesan error menjelaskan alasannya. |

**Wajib sebelum merge (penyelesaian konflik dengan `main`):**

| File | Penyelesaian |
|---|---|
| `UserController.php` | Sama dengan #40 butir 2 |
| `user/index.blade.php` | Pakai versi PR, buang `deleteUser` lama dari `main` |
| `Actions/Alumni/PromoteToAlumni.php` | Pakai docblock #41 + catatan dari `main` bahwa admin tidak diberi role alumni. Tulis ulang `LoginAdminAlumniR6Test:66-89` sesuai kontrak baru (`[User, bool]`, tanpa password 8 karakter). |
| `Alumni/AlumniController.php` | Pakai validasi + `GantiPasswordAktif` dari #41, **dan pertahankan** cek dari `main`: bila password kosong (akun Google), arahkan ke lupa password. Kalau dibuang, `FormPasswordProfilR10Test:115` gagal. |
| `Admin/EnrollmentController.php` | Gabungkan `$lmsLoginUrl` (#49) dengan header `no-store` (#41) |
| `enrollment/index.blade.php` | Pakai `@js($lmsLoginUrl)` dari `main` |

Bahasa validasi Indonesia dari #41 tidak merusak test apa pun di `main`. Yang terdampak hanya test S10 di #48 yang belum merge (bagian 4).

---

## 4. PR #44, #48, #50 (tidak berubah sejak putaran 1)

- **#44:** `tests/Feature/Payment/HalamanBayarStatusTest.php:102` melanggar `single_quote`. Jalankan `vendor/bin/pint` pada file itu. Logika lainnya sudah OK di putaran 1.
- **#48:** `CategoryController.php:80` perlu `->withInput()`. Bila #41 merge lebih dulu, ubah assertion `FormAdminErrorDanIsianLamaTest.php:104` agar tidak bergantung bahasa (`__('validation.required', …)`). Sebelum deploy, jalankan query kategori level-3 (putaran 1).
- **#50:** "Tandai batal" massal:
  - **(a)** di dalam transaksi, ambil daftar `id`/`order_id` dan catat lewat `AuditLog::record` setelah #39 merge (sebelum itu `Log::warning`, karena `info` tidak tertulis dengan `LOG_LEVEL=warning`);
  - **(b)** jalankan `MidtransPaymentService::sync()` pada kandidat sebelum dibatalkan, atau batasi ke `midtrans_status` null/gagal.

---

## 5. Tugas terpisah: T-4 (permintaan tim LMS)

Belum dikerjakan di PR mana pun. Buat **PR baru setelah #41 merge**, mengikuti `docs/KOORDINASI-TIM-LMS.md` T-4:
- `EnrollmentController` berhenti membaca `data.credentials` dan memakai `data.is_new_user` untuk pesan admin.
- Blok kredensial di view dihapus. "Copy Semua" berisi URL login + email saja.
- Gabungkan dengan T-2 (`/login` pada `LmsService::loginUrl()` + `LMS_LOGIN_URL`) dan T-3 (pesan "tautan dikirim ke email", 429).
- Setelah deploy, hapus file sesi yang berisi `credentials`.

---

## 6. Urutan merge yang disarankan

1. **#44** (setelah pint) dan **#48** (setelah `withInput`), bisa kapan saja.
2. **#39** (try/catch + konflik), lalu ubah base **#40** ke `main`.
3. **#40** (pesan per role + konflik), lalu ubah base **#41** ke `main`.
4. **#41** (6 file konflik + test).
5. **#50** (jejak audit via `AuditLog` + sinkron Midtrans).
6. PR baru **T-2/T-3/T-4** (LMS).

Sebelum tiap merge: CI hijau di head terbaru, dan `mergeable_state` = clean.

---

## 7. Pembaruan: audit ulang semua PR terbuka (2026-12-08, sore)

PR terbuka: #39, #40, #41, #44, #48, #50. Basis tetap `main` @ `2bfbbf8`.

| PR | Head | Berubah? | Status |
|---|---|---|---|
| #44 | `387c931` | Ya, perbaikan pint `HalamanBayarStatusTest.php:102` | ✅ **Siap merge** (CI hijau, clean) |
| #48 | `84acc4b` | Ya, `->withInput()` di `CategoryController.php:80`, test S10 tidak lagi bergantung bahasa, dan test baru untuk isian lama | ✅ **Siap merge** (CI hijau, clean) |
| #39 | `59980cc` | Tidak | 🟡 try/catch `AuditLog::record` belum ada. GitHub kini menandai **konflik** (`dirty`). |
| #40 | `4cc3aa3` | Tidak | 🟡 Sama seperti bagian 2 |
| #41 | `26ba7db` | Tidak | 🟡 Sama seperti bagian 3 |
| #50 | `6182762` | Tidak | 🟡 Jejak audit + sinkron Midtrans untuk "Tandai batal" massal belum ada |

**Simulasi** `main` + #44 + #48 + #50: tanpa konflik, **1.733 test lulus**, dan pint pada file baru bersih.
Test S10 versi baru mengambil pesan dari validator, sehingga tetap lulus setelah #41 memasang bahasa Indonesia.

Urutan merge tetap seperti bagian 6. Langkah 1 (#44, #48) sudah bisa dijalankan.

---

## 8. Audit putaran 3 dan merge (2026-12-08, malam)

**Merge ke `main`:**

| PR | Head diaudit | Commit merge |
|---|---|---|
| #44 | `387c931` | `12c8b05` |
| #48 | `84acc4b` | `132d1e6` (cek kategori level 3 di produksi: 0, aman) |
| #39 | `31f5fb8` | `988e430` |
| #40 | `fd853de` | `b6fc9b8` |
| #41 | `2f36e06` | `6b15e6f` |

**Verifikasi:**
- Simulasi `main` + #39 + #40 + #41 + #50: **2.441 test lulus**, pint pada file baru bersih.
- Isi `main` setelah merge identik dengan simulasi itu, dikurangi #50.

**Hasil audit per PR:**
- **#39:**
  - `AuditLog::record` dan `ActivityLoggerAman` tidak lagi menggagalkan aksi bisnis.
  - Deadlock dan koneksi putus tetap dilempar ulang, supaya transaksi tidak setengah tersimpan.
  - `UserController::destroy` sudah sesuai urutan: guard, lalu log, lalu hapus.
- **#40:**
  - Pesan gagal-email dibedakan per role.
  - `destroy` memakai 409 + `DataTerkaitAkun` di dalam transaksi berkunci, dan menjawab 503 bila log tidak terbaca.
- **#41:** konflik dengan `main` sudah diselesaikan dengan benar. `$lmsLoginUrl` + `no-store` dipertahankan, begitu juga cek password kosong (akun Google).

**#50 belum bisa merge:**
- **Logikanya sudah benar.** Tiap pesanan dicek ke Midtrans sebelum dibatalkan ("tidak tahu = jangan batalkan"), pesanan yang ternyata sudah dibayar diubah jadi lunas, jejaknya dicatat, dan ada batas waktu/jumlah per klik.
- **Sisa (dikerjakan developer):**
  1. Selesaikan konflik `routes/web.php` dengan `main`: pertahankan route #40/#39 **dan** route `dashboard/tandai-batal-menggantung`.
  2. Karena #39 sudah merge, ganti `Log::warning` (TODO di `DashboardMetrics::tandaiBatalMenggantung`) dengan `AuditLog::record('pesanan_batal_massal', null, [...])`, supaya muncul di halaman Log Aktivitas super-admin.

**Fitur ubah status pembayaran manual (permintaan CEO):** tetap tersedia dan tidak diubah PR mana pun.
- **Lokasi:** Pendaftaran PBK/Webinar → ikon pensil → pilihan **Paid DP / Paid Full / Canceled** → Simpan. Bisa dipakai admin dan super-admin.
- **Lunas manual** mengisi `paid_at` dan memicu perhitungan kuota promo/referral.
- **Sejak #39,** setiap perubahan status tercatat di Log Aktivitas: siapa, kapan, status lama → baru.

---

## 9. Merge #50 (2026-12-08, malam)

- **Head diaudit:** `628c4d0`. **Merge:** `9b89750`.
- **Perbaikan sejak putaran 3:**
  - Konflik `routes/web.php` diselesaikan; route #39/#40/#41 dan `dashboard/tandai-batal-menggantung` dipertahankan.
  - Pembatalan massal dicatat lewat `AuditLog::record('pesanan_batal_massal', …, $pelaku)`. Kalau gagal, ditulis ke `Log::warning`.
- **Verifikasi:**
  - CI hijau.
  - Simulasi `main` + #50: **2.444 test lulus**, pint bersih.
  - Isi `main` setelah merge identik dengan simulasi.
- **Status:** seluruh PR #39–#50 sudah merge.
- **Antrean berikutnya:**
  1. Riwayat Pembayaran (`docs/TUGAS-DEVELOPER-RIWAYAT-PEMBAYARAN.md`)
  2. Pendaftar Manual (`docs/TUGAS-DEVELOPER-PENDAFTAR-MANUAL.md`)
  3. T-2/T-3/T-4 LMS
