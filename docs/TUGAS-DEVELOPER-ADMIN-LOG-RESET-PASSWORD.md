# Tugas Developer: Kelola Admin oleh Super-Admin, Log Aktivitas, dan Reset Password

Basis: `main` @ `510e714` (setelah PR #36–#38). Dokumen ini instruksi kerja, bukan kode jadi.

Tujuan bisnis: super-admin bisa menambah admin dengan aman, setiap aksi penting tercatat (siapa, kapan, apa, dari mana), dan password bisa direset tanpa ada password yang dikirim lewat WhatsApp/chat.

---

## 0. Kondisi kode saat ini (sudah dicek)

| Area | Sudah ada | Celah |
|---|---|---|
| Role | Spatie Permission: `super-admin`, `admin`, `alumni`, `guest` (`EnsureRolesSeeder`) | — |
| Tambah user | `UserController@store` + modal "Tambah User" di `resources/views/user/index.blade.php` (hanya super-admin, via `UserPolicy@create`) | Super-admin **mengetik password** untuk admin baru lalu harus mengirimkannya manual. Password beredar di chat. |
| Ubah user | `UserController@update` (`UserPolicy@update`) | Admin biasa boleh **mengganti password admin lain** lewat form edit. Ini celah pengambilalihan akun. |
| Ubah role | `UserController@updateRole`, hanya super-admin (route group `role:super-admin`) | Tidak ada pengaman "super-admin terakhir". |
| Hapus user | `UserController@destroy` | Satu-satunya cara menonaktifkan akun adalah **menghapus**. Tidak ada suspend. |
| `getUsers()` | — | `Role::findById('2')` hardcode ID role. Rapuh bila urutan seeder beda di produksi. |
| Lupa password | Breeze: `/forgot-password`, `/reset-password/{token}`, link di halaman login | POST `forgot-password` tanpa `throttle`. SMTP produksi belum dipastikan. |
| Reset alumni | `ReferralCodeController@resetAlumniPassword` | Membuat password acak lalu **mengembalikannya dalam JSON** (plaintext tampil di layar admin). |
| Reset LMS | `Admin\EnrollmentController@resetPassword` → `LmsService::resetPassword` | Tidak tercatat siapa yang mereset. |
| Ganti password sendiri | Breeze `PUT /password` + `/profile` | Sesi di perangkat lain tidak diputus setelah ganti password. |
| Log aktivitas | **Tidak ada sama sekali** | — |

Infrastruktur: cPanel, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=file`, cron `schedule:run` aktif (lihat `CHECKLIST-DEPLOY-FINAL.md`), PHP 8.1+.

---

## 1. Pembagian PR (wajib urut)

| PR | Isi | Alasan urutan |
|---|---|---|
| **PR-A** | Log aktivitas (fondasi) | PR-B dan PR-C mencatat ke log ini. |
| **PR-B** | Kelola admin oleh super-admin (undangan, suspend, pengaman) | Butuh log dari PR-A. |
| **PR-C** | Reset password (mandiri + oleh super-admin) + putus sesi | Butuh log dari PR-A dan helper undangan/link dari PR-B. |

Base PR-B = `main` setelah PR-A merge (jangan stacked, supaya tidak perlu retarget manual).

---

## 2. PR-A: Log Aktivitas

### 2.1 Paket

Pakai `spatie/laravel-activitylog` `^4.8` (kompatibel Laravel 10, satu keluarga dengan Spatie Permission yang sudah dipakai). Jangan bikin tabel log sendiri.

```bash
composer require spatie/laravel-activitylog:^4.8
php artisan vendor:publish --provider="Spatie\Activitylog\ActivitylogServiceProvider" --tag="activitylog-migrations"
php artisan vendor:publish --provider="Spatie\Activitylog\ActivitylogServiceProvider" --tag="activitylog-config"
```

Tambahkan migrasi kecil: kolom `ip_address` (varchar 45, nullable) dan `user_agent` (varchar 255, nullable) di `activity_log`, plus index `(causer_id, created_at)` dan `(log_name, created_at)`.

### 2.2 Satu pintu pencatatan

Buat `app/Support/AuditLog.php` dengan method statis `record(string $event, ?Model $subject = null, array $properties = [], string $log = 'admin')`. Isinya:
- `activity($log)->causedBy(auth()->user())->performedOn($subject)->event($event)->withProperties(...)`;
- isi `ip_address` = `request()->ip()`, `user_agent` dipotong 255 karakter;
- **buang kunci sensitif** dari `$properties` sebelum disimpan: `password`, `password_confirmation`, `remember_token`, `token`, `api_key`, `server_key`, `client_key`, apa pun yang mengandung `secret`/`token`/`password` (case-insensitive, rekursif).

Semua controller memanggil `AuditLog::record(...)`, tidak memanggil `activity()` langsung. Tujuannya supaya masking dan IP selalu konsisten.

### 2.3 Apa yang dicatat

**A. Otentikasi** (`log_name = auth`), lewat listener event Laravel di `EventServiceProvider`:

| Event Laravel | `event` di log |
|---|---|
| `Illuminate\Auth\Events\Login` | `login` |
| `Logout` | `logout` |
| `Failed` | `login_gagal`, simpan email yang dicoba di properties (bukan password) |
| `Lockout` | `login_terkunci` |
| `PasswordReset` | `password_direset` |

Catat event auth **hanya untuk user ber-role `admin`/`super-admin`**, plus `login_gagal` untuk email apa pun (deteksi brute force). Login alumni/guest tidak perlu, supaya tabel tidak membengkak.

**B. Perubahan data penting** (`log_name = data`), pakai trait `LogsActivity` di model:

| Model | Atribut yang dilog |
|---|---|
| `User` | `name`, `email` (bukan `password`/`remember_token`) |
| `Program` | `title`, `slug`, `harga`, `harga_dp`, `status`, `category_id` |
| `PesanProgram` | status pembayaran, `payment_type`, nominal |
| `PromoCode`, `ReferralCode` | kode, nilai diskon, status, kuota |
| `SertifikatKompetensi`, `ESertif`, `Certificate` | status/publish |
| `Setting` | key + value. **Kecualikan** key yang mengandung `key`/`secret`/`token`. |

Konfigurasi per model: `->logOnly([...])->logOnlyDirty()->dontSubmitEmptyLogs()`.

**C. Aksi sensitif** (`log_name = admin`), panggil `AuditLog::record` eksplisit di controller:

- tambah admin / kirim ulang undangan (PR-B);
- ubah role: simpan role lama dan baru;
- suspend / aktifkan / hapus user;
- reset password oleh admin (web, alumni, LMS), tanpa menyimpan password;
- publish/ACC sertifikat, publish surat;
- export data peserta/pendaftar (bila ada).

### 2.4 Halaman log (khusus super-admin)

- Route: `GET /admin/activity-log` di dalam grup `role:super-admin`, name `admin.activity-log.index`. Datatable server-side seperti `UserController@index`.
- Kolom: waktu (WIB), pelaku (nama + email), jenis log, event, objek (tipe + ID/judul), IP, tombol "detail" (modal JSON `old` vs `attributes`).
- Filter: rentang tanggal, pelaku, `log_name`, event.
- `->whitelist([...])` untuk kolom yang boleh dicari, sama seperti pola di `UserController`.
- Menu di sidebar admin, hanya tampil untuk super-admin.
- **Read-only.** Tidak ada tombol hapus/edit log dari UI.

### 2.5 Retensi

Di `app/Console/Kernel.php`: `$schedule->command('activitylog:clean --days=365')->daily();`

Log `auth` boleh 180 hari, log lain 365 hari. Kalau mau beda retensi, buat command kecil sendiri. Cron sudah aktif, jadi tidak perlu setup baru.

### 2.6 Catatan IP

`TRUSTED_PROXIES` kosong secara bawaan. Kalau situs di belakang Cloudflare/proxy hosting, `request()->ip()` akan berisi IP proxy. Cek di produksi. Bila semua log berisi IP yang sama, isi `TRUSTED_PROXIES` sesuai dokumentasi hosting.

### 2.7 Test wajib (PR-A)

- Login admin tercatat; login alumni **tidak** tercatat; login gagal tercatat tanpa password.
- Ubah `Program.harga` tercatat dengan nilai lama dan baru.
- Ubah password user **tidak** memunculkan `password` di `properties` mana pun (assert pada seluruh isi kolom `properties`).
- Simpan `Setting` dengan key mengandung `key`/`secret`: value tidak tersimpan di log.
- `/admin/activity-log`: super-admin 200, admin 403, tamu redirect ke login.

---

## 3. PR-B: Super-Admin Mengelola Admin

### 3.1 Tambah admin lewat undangan (tanpa mengetik password)

Ganti alur modal "Tambah User" untuk role `admin`/`super-admin`:

1. Super-admin mengisi **nama, email, role**. Field password **dihapus** dari form ini.
2. Sistem membuat user dengan password acak 40 karakter yang tidak pernah ditampilkan, `email_verified_at = now()`.
3. Sistem mengirim email "Undangan Admin Trilogika Edutama" berisi link set password, memakai broker reset password bawaan (`Password::broker()->createToken($user)`) dan route `password.reset` yang sudah ada.
   - Masa berlaku link undangan: buat broker kedua `invites` di `config/auth.php` (`expire` = 1440 menit/24 jam). Broker `users` (lupa password) tetap 60 menit.
   - Notification baru `AdminInvitation` (Markdown mail, Bahasa Indonesia, tombol "Atur Password").
4. Setelah admin mengatur password lewat link itu, ia langsung bisa login.
5. Di daftar user, tampilkan badge **"Belum aktivasi"** untuk admin yang belum pernah set password. Tambah kolom `password_set_at` (nullable timestamp) di `users`, diisi saat event `PasswordReset`.
6. Tombol **"Kirim ulang undangan"** muncul untuk admin yang belum aktivasi (super-admin saja).
7. **Fallback bila email gagal:** tombol "Salin link undangan" menampilkan link sekali di modal. Link ini tetap token yang kedaluwarsa 24 jam, bukan password. Catat `undangan_link_disalin` di log.

Role `alumni`/`guest` yang dibuat manual boleh tetap memakai alur lama atau ikut undangan. Pilih undangan bila tidak menambah kerja besar.

### 3.2 Suspend, bukan hapus

- Migrasi: kolom `suspended_at` (nullable timestamp) dan `suspended_by` (nullable FK `users.id`, `nullOnDelete`) di `users`.
- Tombol **Suspend / Aktifkan** di daftar user (super-admin saja), dengan konfirmasi.
- User ter-suspend:
  - tidak bisa login: cek di `LoginRequest::authenticate()` setelah kredensial valid, pesan "Akun Anda dinonaktifkan. Hubungi super-admin.";
  - sesi yang sedang berjalan langsung putus: middleware kecil `EnsureUserIsActive` di grup `admin` dan `alumni` melakukan logout + redirect ke login bila `suspended_at` terisi;
  - tidak bisa memakai lupa password: `PasswordResetLinkController@store` tetap membalas pesan generik yang sama, tapi tidak mengirim email.
- Hapus permanen tetap ada, tapi hanya untuk user yang **tidak punya** data transaksi/sertifikat. Bila punya, tampilkan pesan "Gunakan Suspend".

### 3.3 Pengaman wajib

| Aturan | Di mana |
|---|---|
| Tidak bisa suspend/hapus/turunkan role **diri sendiri** | `UserPolicy` + `updateRole` (yang ada sudah menolak ubah role sendiri; tambahkan untuk suspend) |
| Tidak bisa suspend/hapus/turunkan role **super-admin terakhir yang aktif** | Helper `User::activeSuperAdminCount()`; tolak bila hasil aksi membuat jumlahnya 0 |
| Admin biasa **tidak boleh** mengubah email/password user ber-role `admin` atau `super-admin` | `UserPolicy@update`: admin hanya boleh menyunting `alumni`/`guest`. Super-admin boleh semua. |
| Admin biasa tidak bisa melihat tombol tambah admin, suspend, atau ubah role | View + policy (jangan hanya disembunyikan di view) |
| Form edit user **tidak lagi** punya field password | Reset lewat tombol khusus di PR-C |

### 3.4 Bersih-bersih kecil

- `UserController@getUsers`: ganti `Role::findById('2')` dengan nama role eksplisit. Cek dulu role apa yang dimaksud (lihat pemakaiannya di view unit kompetensi), lalu pakai `User::role('<nama>')`.
- `UserController@updateRole`: catat role lama dan baru ke log (`role_diubah`).

### 3.5 Test wajib (PR-B)

- Super-admin menambah admin: user terbuat, `Notification::fake()` menerima `AdminInvitation`, tidak ada field password di request.
- Admin biasa POST ke `admin.user.store`: 403.
- Link undangan valid 24 jam; setelah 25 jam ditolak (`$this->travel(25)->hours()`).
- Admin biasa mencoba update email/password user admin lain: 403. Update alumni: boleh.
- Suspend: user tidak bisa login; sesi aktifnya terlempar pada request berikutnya; lupa password tidak mengirim email tapi respons tetap sama.
- Super-admin terakhir tidak bisa disuspend/diturunkan; super-admin tidak bisa suspend diri sendiri.
- Setiap aksi di atas memunculkan baris log yang benar.

---

## 4. PR-C: Reset Password

### 4.1 Lupa password mandiri (web)

Alurnya sudah ada (Breeze). Yang perlu dikerjakan:

1. **Throttle:** tambahkan `->middleware('throttle:5,1')` pada `POST forgot-password` dan `POST reset-password` di `routes/auth.php`.
2. **Pesan generik:** `PasswordResetLinkController@store` selalu membalas "Jika email terdaftar, link reset sudah kami kirim." Jangan bocorkan apakah email ada (sekarang Breeze membalas error "We can't find a user..."). Tetap kirim email bila user ada dan tidak ter-suspend.
3. **Bahasa:** pastikan email dan halaman reset berbahasa Indonesia (folder `lang/` belum ada: jalankan `php artisan lang:publish`, lalu buat `lang/id/passwords.php` dan set `APP_LOCALE`/`config/app.php` locale `id` bila belum; plus notification `ResetPassword` dikustom lewat `ResetPassword::toMailUsing`), dengan logo dan nama Trilogika Edutama.
4. **Aturan password baru:** `Password::min(8)->letters()->numbers()` dan tolak password yang ada di `App\Support\LeakedDefaultPasswords`.
5. **Log:** event `password_direset` (dari PR-A) + isi `password_set_at`.

### 4.2 Reset oleh super-admin (admin/alumni/guest)

- Tombol **"Kirim link reset password"** di daftar user. Super-admin untuk semua user; admin biasa hanya untuk `alumni`/`guest`.
- Aksinya mengirim email link reset (broker `users`, 60 menit), **tidak** membuat atau menampilkan password.
- Fallback sama seperti undangan: "Salin link reset" (sekali tampil, kedaluwarsa 60 menit, tercatat di log).
- Log: `reset_password_dikirim` (subjek = user target, pelaku = admin).

### 4.3 Ganti alur reset alumni yang ada

`ReferralCodeController@resetAlumniPassword` saat ini membuat password acak dan menampilkannya. Ubah menjadi memanggil aksi yang sama dengan 4.2 (kirim link). Response JSON cukup `success` + pesan, **tanpa** field `password`. Sesuaikan JS di view alumni yang menampilkan password.

### 4.4 Reset password LMS (aplikasi)

`Admin\EnrollmentController@resetPassword` → `LmsService::resetPassword` tetap dipakai, karena password LMS dikelola sistem LMS. Tambahkan:
- `AuditLog::record('reset_password_lms', null, ['email' => ...])`;
- jangan simpan `credentials` dari respons LMS ke log.

Bila LMS kelak menyediakan reset berbasis link, ikuti pola 4.2.

### 4.5 Putus sesi setelah password berubah

- Tambahkan middleware `auth.session` (`Illuminate\Session\Middleware\AuthenticateSession`, sudah ada alias di Laravel 10 Kernel) ke grup route `admin` dan `alumni`.
- Setelah reset password (mandiri maupun lewat link), panggil `Auth::logoutOtherDevices()` bila user sedang login. Ganti juga `remember_token` (Breeze `NewPasswordController` sudah melakukan ini, pastikan tidak terhapus).
- Ganti password lewat profil (`PUT /password`): sama, putus sesi lain.

### 4.6 Test wajib (PR-C)

- `POST forgot-password` ke-6 dalam 1 menit: 429.
- Email tidak terdaftar dan email terdaftar: pesan respons identik.
- Super-admin "Kirim link reset" ke admin: notifikasi terkirim, tidak ada password di respons/log.
- Admin biasa "Kirim link reset" ke admin lain: 403; ke alumni: sukses.
- `resetAlumniPassword` tidak lagi mengembalikan kunci `password`.
- Setelah reset password, sesi lama user tersebut ditolak pada request berikutnya.
- Password `password123` / yang ada di `LeakedDefaultPasswords` ditolak.

---

## 5. Kriteria selesai (cek oleh CEO/QA di staging)

- [ ] Super-admin menambah admin baru hanya dengan nama + email + role. Admin baru menerima email, mengatur password sendiri, lalu bisa login.
- [ ] Tidak ada satu pun layar admin yang menampilkan password dalam bentuk teks.
- [ ] Admin biasa tidak bisa menambah admin, mengubah role, suspend, atau mengganti email/password admin lain.
- [ ] Admin yang di-suspend langsung terlempar dan tidak bisa login lagi.
- [ ] Halaman Log Aktivitas menampilkan: login, login gagal, tambah admin, ubah role, ubah harga program, reset password, publish sertifikat, lengkap dengan pelaku, waktu, dan IP.
- [ ] Lupa password dari halaman login mengirim email berbahasa Indonesia, dan link-nya berfungsi.
- [ ] Full test suite hijau, CI hijau.

---

## 6. Catatan deploy (tambahkan ke `CHECKLIST-DEPLOY-FINAL.md` saat merge)

1. **SMTP produksi wajib jalan sebelum PR-B/PR-C live.** Isi `MAIL_*` di `.env` produksi (akun email cPanel, mis. `noreply@trilogikaedutama.id`, port 465/SSL atau 587/TLS). Uji dengan:
   ```bash
   php artisan tinker --execute="Mail::raw('tes', fn(\$m) => \$m->to('<email-uji>')->subject('Tes SMTP'));"
   ```
   Tanpa SMTP, undangan dan reset password tidak sampai (fallback "salin link" tetap bisa dipakai).
2. Set SPF/DKIM domain di cPanel (Email Deliverability) supaya email tidak masuk spam.
3. Migrasi baru: `activity_log` (+ kolom IP/user agent), `users.password_set_at`, `users.suspended_at`, `users.suspended_by`. Semuanya additive, aman di-rollback.
4. Setelah deploy: isi `password_set_at = updated_at` untuk admin lama lewat migrasi data, supaya mereka tidak tampil "Belum aktivasi".
5. Jalankan `php artisan config:clear && php artisan route:clear` setelah deploy (ada config baru `activitylog` dan broker `invites`).
6. Cek `/admin/activity-log` sehari setelah deploy: kalau semua IP sama, atur `TRUSTED_PROXIES` (lihat 2.6).

---

## 7. Di luar cakupan (jangan dikerjakan di PR ini)

- 2FA untuk super-admin: usulkan sebagai tindak lanjut setelah log berjalan.
- Permission granular per menu (Spatie permissions): role `admin`/`super-admin` yang ada sudah cukup untuk kebutuhan sekarang.
