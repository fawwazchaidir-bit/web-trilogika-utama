# Checklist deploy: log aktivitas, kelola admin, reset password

Instruksi sumber: `docs/TUGAS-DEVELOPER-ADMIN-LOG-RESET-PASSWORD.md`. Tiga PR berurutan (A → B → C); bagian di bawah ditambah per PR.
Server: cPanel, `QUEUE_CONNECTION=sync`, cron `schedule:run` aktif.

---

## PR-A: Log aktivitas

### A.0 URUTAN WAJIB: `migrate` SEBELUM kode baru aktif

Kode baru menulis ke tabel `activity_log` setiap ada perubahan data penting, **termasuk dari webhook Midtrans dan LMS** (perubahan
status `PesanProgram`). Bila kode aktif lebih dulu dari migrasinya, webhook pembayaran bisa gagal 500 sampai migrasi selesai.

Migrasi PR-A **aditif** (tabel baru), jadi menjalankannya lebih dulu aman untuk kode lama:

1. Backup database.
2. `php artisan migrate:status`, lalu `php artisan migrate --pretend`: pastikan yang pending hanya empat migrasi log aktivitas
   (`create_activity_log_table`, `add_event_column_...`, `add_batch_uuid_column_...`, `add_ip_and_user_agent_to_activity_log_table`).
3. Unggah **hanya berkas migrasi tadi** ke `database/migrations/`, jalankan `php artisan migrate --force`, baru `git pull` /
   unggah sisa kode dan `composer install --no-dev --optimize-autoloader` (paket baru `spatie/laravel-activitylog`).
4. `php artisan config:clear && php artisan route:clear && php artisan view:clear` (config baru `activitylog`).

### A.1 Setelah deploy

- Login sebagai super-admin: menu **Setting → Log Aktivitas** harus muncul, dan baris `login` Anda harus tampil.
- Login sebagai admin biasa: menu itu tidak tampil dan `/admin/activity-log` menjawab 403.
- **Cek IP (`TRUSTED_PROXIES`):** bila situs di belakang proxy/Cloudflare, `request()->ip()` berisi IP proxy. Lihat kolom IP di
  halaman log sehari setelah deploy; bila semua baris berisi IP yang sama, isi `TRUSTED_PROXIES` di `.env` sesuai dokumentasi hosting.
- Retensi berjalan otomatis lewat cron yang sudah ada: log otentikasi 180 hari (`audit:prune-auth`), semua log 365 hari
  (`activitylog:clean`). Cek sekali: `php artisan schedule:list`.

### A.2 Rollback

Rollback kode aman. Tabel `activity_log` boleh dibiarkan (data audit). Hanya bila benar-benar perlu:
`php artisan migrate:rollback --step=4`.

---

## PR-B: Super-admin kelola admin (undangan, suspend, pengaman)

PR ini ditumpuk di atas PR-A (butuh `AuditLog`). Setelah PR-A merge, ganti base PR-B ke `main` sebelum merge.

### B.0 SMTP produksi WAJIB jalan SEBELUM PR-B live

Menambah user kini **tidak lagi memakai password yang diketik**: sistem mengirim email undangan. Tanpa SMTP yang berfungsi, user baru
tidak bisa mengaktifkan akunnya. Sebelum deploy:

1. Isi `MAIL_*` di `.env` produksi (akun email cPanel, mis. `noreply@trilogikaedutama.id`, port 465/SSL atau 587/TLS) dan `MAIL_FROM_ADDRESS`.
2. Uji kirim: `php artisan tinker` → `Mail::raw('uji', fn ($m) => $m->to('email-anda@...')->subject('Uji SMTP'));` dan pastikan masuk **Inbox**, bukan Spam.
3. Pasang **SPF** dan **DKIM** untuk domain pengirim di cPanel (Email Deliverability). Tanpa itu email undangan sering masuk Spam.
4. Fallback bila email tetap bermasalah: tombol **Salin Link Undangan** di daftar user (tampil sekali, berlaku 24 jam).

### B.1 Migrasi (aditif; jalankan SEBELUM kode baru aktif)

| Migrasi | Isi |
|---|---|
| `2026_12_07_170000_add_suspend_and_password_set_to_users_table` | kolom `users.password_set_at`, `suspended_at`, `suspended_by` (FK `users.id`, `nullOnDelete`) + indeks `suspended_at`; **backfill** `password_set_at = COALESCE(updated_at, created_at)` untuk user yang sudah punya password |
| `2026_12_07_170100_create_admin_invitation_tokens_table` | tabel token undangan (terpisah dari `password_reset_tokens`) |

Urutan: backup DB → `php artisan migrate --pretend` (pastikan hanya dua migrasi ini yang pending) → unggah dua berkas migrasi →
`php artisan migrate --force` → baru unggah sisa kode → `php artisan config:clear && php artisan route:clear && php artisan view:clear`
(broker `invites` baru di `config/auth.php`, route baru).

Kode lama aman terhadap kolom baru (semua nullable). **Backfill penting**: tanpa itu semua admin lama tampil "Belum aktivasi".

### B.2 Verifikasi setelah deploy

- `/admin/user` sebagai super-admin: muncul kolom **Status** (Aktif / Belum aktivasi / Ter-suspend). Admin lama harus berstatus **Aktif**.
- Tambah user uji (role `admin`, email Anda sendiri): email "Undangan Admin Trilogika Edutama" tiba, tombol **Atur Password** membuka halaman set password, setelah itu bisa login. Hapus akun uji sesudahnya.
- **Link undangan mati setelah password diatur (uji sekali):** undang akun uji (email Anda sendiri), JANGAN klik tombol di email. Buka
  "Lupa Password" untuk email itu dan selesaikan reset dari email kedua. Lalu buka lagi link dari email pertama: harus tampil
  "Link undangan ini sudah tidak berlaku" tanpa form. Hapus akun uji sesudahnya.
- Cek jadwal: `php artisan schedule:list` memuat `auth:clear-resets invites` (harian 02:30, membersihkan token undangan kedaluwarsa;
  butuh cron `schedule:run` yang sudah ada).
- Suspend akun uji lain: login ditolak dengan pesan "Akun Anda dinonaktifkan. Hubungi super-admin."; sesi yang sedang terbuka terlempar pada klik berikutnya.
- Login sebagai admin biasa: tombol Tambah User, Role, Suspend, Hapus, dan undangan **tidak tampil**; tombol Edit hanya untuk akun alumni/guest.

### B.3 Perubahan perilaku yang perlu diketahui tim

- Form **Tambah User** tidak punya field password lagi (semua role, termasuk alumni/guest, menerima undangan). Form **Edit User** juga tidak lagi bisa mengganti password; reset ada di PR-C.
- **Hapus permanen** hanya super-admin dan hanya untuk akun yang tidak punya data: promo/referral/surat buatannya, pendaftaran alumni, data sertifikasi, atau aktivitas non-login di log. FK `created_by` bersifat `cascade`, jadi menghapus pembuat akan ikut menghapus promo/referral/surat miliknya. Untuk akun seperti itu gunakan **Suspend**.
- Admin biasa tidak bisa lagi menghapus user atau menyunting admin/super-admin lain (sebelumnya policy mengizinkan; tombolnya memang sudah disembunyikan).
- **Link undangan hanya hidup sampai password akun ditetapkan, lewat jalur apa pun** (link undangan itu sendiri, Lupa Password, ganti password di
  profil, link reset dari super-admin, tinker/command). Pencabutan dipasang di model `User` (event `updated`), jadi berlaku untuk semua jalur.
  Token undangan dan token Lupa Password atas email itu juga dicabut saat **email diganti**, akun **di-suspend**, atau akun **dihapus**.
  Konsekuensi: setelah akun yang belum aktivasi di-suspend lalu diaktifkan kembali, super-admin harus memakai **Kirim Ulang Undangan**.
- Form undangan menolak akun yang `password_set_at`-nya sudah terisi (balasan sama dengan token tidak valid), dan halaman link undangan yang
  sudah mati tidak menampilkan form. Ini lapis kedua untuk perubahan yang melewati event model.
- **Token hanya bisa dipakai sekali, juga bila dikirim bersamaan.** Dua request dengan token yang sama (link bocor ditekan pada detik yang sama dengan
  pemiliknya) dulu bisa sama-sama berhasil dan password terakhir menang. Sekarang pemakaian token berjalan dalam satu transaksi: baris akun dikunci,
  lalu token diambil lewat satu `DELETE` yang hasilnya diperiksa. Berlaku untuk link undangan dan link Lupa Password. Diuji dengan 6 request
  serentak ke MariaDB: tepat 1 yang berhasil.
- **Batasan yang diketahui:** `password_set_at` kosong berarti pemilik belum pernah memilih password sendiri. Akun yang mendaftar sendiri sudah
  diisi saat mendaftar. Akun alumni yang dibuat sistem dengan password acak, dan akun yang hanya pernah masuk lewat Google (tanpa password), tetap kosong:
  bila dinaikkan jadi admin mereka tampil **Belum aktivasi** dan bisa dibuatkan link undangan, itu disengaja karena memang belum punya password pilihan sendiri.
- **Catatan operasional:** mengubah password lewat SQL mentah / query builder (`UPDATE users SET password = ...`) TIDAK memicu event model. Bila
  terpaksa, isi juga `password_set_at` dan hapus barisnya: `DELETE FROM admin_invitation_tokens WHERE email = '...'` (juga `password_reset_tokens`).
- Akun ter-suspend dicek di setiap request web (middleware `EnsureUserIsActive` di grup `web`): berlaku untuk admin, alumni, login Google, dan "ingat saya". Token API (Sanctum) dicabut saat suspend.

### B.4 Rollback

Rollback kode aman. Kolom/tabel baru boleh dibiarkan. Jika harus kembali: `php artisan migrate:rollback --step=2` (hanya bila PR-C belum
dipasang). Ingat: setelah rollback, akun ter-suspend bisa login lagi; aktifkan kembali lewat database bila perlu
(`UPDATE users SET suspended_at = NULL`).
