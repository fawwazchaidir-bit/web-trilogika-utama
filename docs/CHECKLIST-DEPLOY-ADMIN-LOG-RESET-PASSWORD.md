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
- Suspend akun uji lain: login ditolak dengan pesan "Akun Anda dinonaktifkan. Hubungi super-admin."; sesi yang sedang terbuka terlempar pada klik berikutnya.
- Login sebagai admin biasa: tombol Tambah User, Role, Suspend, Hapus, dan undangan **tidak tampil**; tombol Edit hanya untuk akun alumni/guest.

### B.3 Perubahan perilaku yang perlu diketahui tim

- Form **Tambah User** tidak punya field password lagi (semua role, termasuk alumni/guest, menerima undangan). Form **Edit User** juga tidak lagi bisa mengganti password; reset ada di PR-C.
- **Hapus permanen** hanya super-admin dan hanya untuk akun yang tidak punya data: promo/referral/surat buatannya, pendaftaran alumni, data sertifikasi, atau aktivitas non-login di log. FK `created_by` bersifat `cascade`, jadi menghapus pembuat akan ikut menghapus promo/referral/surat miliknya. Untuk akun seperti itu gunakan **Suspend**.
- Admin biasa tidak bisa lagi menghapus user atau menyunting admin/super-admin lain (sebelumnya policy mengizinkan; tombolnya memang sudah disembunyikan).
- Akun ter-suspend dicek di setiap request web (middleware `EnsureUserIsActive` di grup `web`): berlaku untuk admin, alumni, login Google, dan "ingat saya". Token API (Sanctum) dicabut saat suspend.

### B.4 Rollback

Rollback kode aman. Kolom/tabel baru boleh dibiarkan. Jika harus kembali: `php artisan migrate:rollback --step=2` (hanya bila PR-C belum
dipasang). Ingat: setelah rollback, akun ter-suspend bisa login lagi; aktifkan kembali lewat database bila perlu
(`UPDATE users SET suspended_at = NULL`).

---

## PR-C: Reset password aman

PR ini ditumpuk di atas PR-B (memakai `password_set_at`, `isSuspended()`, dan pola link sekali tampil). Setelah PR-B merge, ganti base PR-C ke `main` sebelum merge.
**Tidak ada migrasi baru di PR-C.**

### C.0 Syarat sebelum live

1. **SMTP produksi sudah jalan** (lihat B.0). Reset password mandiri dan tombol "Kirim link reset" sama-sama bergantung pada email.
2. `php artisan config:clear && php artisan route:clear && php artisan view:clear && php artisan cache:clear`
   (route baru, berkas bahasa baru `lang/`, view email baru di `resources/views/vendor/mail`).
3. Pastikan `lang/id/*.php`, `lang/id.json`, dan `resources/views/vendor/mail/html/header.blade.php` ikut terunggah.
4. **Throttle memakai IP.** Bila situs di belakang proxy/Cloudflare, `TRUSTED_PROXIES` harus benar (lihat A.1). Kalau tidak, semua pengunjung dianggap satu IP dan jatah 5 percobaan/menit habis bersama.

### C.1 Yang berubah untuk pengguna

- **Lupa password:** respons selalu "Jika email terdaftar, link reset sudah kami kirim." (email terdaftar atau tidak, ter-suspend atau tidak). Pengiriman dilakukan setelah respons dikirim, jadi waktu respons juga tidak membocorkan. Maksimal 5 permintaan/menit/IP (`forgot-password` dan `reset-password` punya jatah terpisah); kelebihan dibalas 429.
- **Email dan halaman reset berbahasa Indonesia**, header email memakai logo Trilogika (`public/image/te-logo-1.png`). Pesan login (`auth.failed`, `auth.throttle`) dan validasi akun (wajib diisi, konfirmasi, min/max, aturan password) juga Indonesia. Terjemahan validasi bersifat sebagian; kunci lain tetap bahasa Inggris sampai ditambahkan di `lang/id/validation.php`.
- **Aturan password baru (daftar, reset lewat link, aktivasi undangan, ganti password di Profil, dan ganti password di Pengaturan alumni):** minimal 8 karakter, mengandung huruf dan angka, dan bukan password bocor/umum (`password`, `password123`, tiga password bawaan lama, `trilogika123`, dst. di `App\Support\LeakedDefaultPasswords`). Daftar itu juga menolak pola kata umum/nama lembaga + angka atau simbol di belakang, apa pun kapitalnya, mis. `Trilogika2026`, `Qwerty12345`, `P@ssw0rd!`; termasuk varian leetspeak (`P4ssword`, `Pa55word123`), nama peran (`Alumni2026`), pola papan ketik (`1q2w3e4r`) dan potongan lurus baris papan ketik sepanjang 5 huruf atau lebih (`Qwertyui1`), kata umum yang disambung (`Superpassword1`, `Ilovealumni1`, `Admin@Trilogika1`, `Welcome-to-Trilogika-1`; paling banyak empat kata, sedikitnya satu kata dasar), dan password yang hanya 1-2 huruf dengan deretan angka (`Aa123456`, `12345678a`); frasa panjang yang kebetulan memuat kata umum tetap diterima. Daftarnya dikurasi, bukan jaminan: minimal 8 karakter sengaja tidak dinaikkan (sesuai spesifikasi); bila ingin lebih ketat, naikkan `Password::min()` di `AppServiceProvider`. Semua form memakai satu sumber aturan (`Password::defaults()` di `AppServiceProvider`); form Pengaturan alumni dulu hanya `min:8` sehingga `password123` lolos, kini sama dengan form lain. Pengecekan lokal, tanpa layanan luar. **Password lama pengguna tidak diperiksa ulang**; aturan berlaku saat password dibuat/diganti. Password acak buatan sistem (undangan, akun alumni baru) tidak melewati aturan ini.
- **Tombol "Kirim Link Reset Password" (ikon kunci)** dan **"Salin Link Reset"** di daftar user: super-admin untuk semua akun, admin biasa hanya alumni/guest. Admin tidak membuat dan tidak melihat password. Akun ter-suspend atau belum aktivasi tidak ditawari (ada tombol Aktifkan / Kirim Ulang Undangan).
- **Reset alumni** (halaman Kode Referral) sekarang mengirim link ke email alumni; modal "Password Baru" dihapus.
- **Tidak ada layar admin yang menampilkan password sebagai teks.** Hasil penyapuan seluruh view dan controller; tiga tempat yang dulu menampilkan password kini diganti:
  - **Jadikan Alumni** (halaman Pendaftar Program dan Pendaftar Webinar): akun baru dibuat dengan password acak 40 karakter yang tidak pernah ditampilkan atau dikirim. Alumni langsung menerima **email undangan** (tombol "Atur Password", berlaku 24 jam) dan mengatur passwordnya sendiri. Modal "Alumni Berhasil Dibuat!" kini hanya berisi email dan status undangan. **Bila email gagal terkirim**, modal menampilkan **link atur password** (token kedaluwarsa, bukan password) beserta tombol "Copy Pesan Siap Kirim"; link hanya tampil sekali dan dihapus dari halaman saat modal ditutup. Respons JSON tidak lagi memuat kunci `password` (dulu password 8 karakter). Tercatat di log: `user_dibuat`, `undangan_dikirim` atau `undangan_gagal_dikirim` + `undangan_link_disalin`, tanpa URL/token.
  - **Buat Kode Referral dengan akun alumni baru**: pesan sukses dulu memuat "Email: ... | Password: ..." (tampil di toast dan banner). Kini akun baru diundang lewat email yang sama; bila email gagal, pesan menunjuk tombol "Salin Link Reset" di Daftar User.
  - **LMS Enrollment** (kredensial user LMS): password dibuat dan dikelola sistem LMS sehingga **tetap harus sampai ke peserta**, tetapi sekarang tampil **tersamar** (titik-titik, tombol mata untuk melihat, tombol Copy tetap berfungsi). Baris teks polos "Password: ..." dihapus. Kredensial hanya hidup di flash sesi untuk satu tampilan (muat ulang = hilang), halaman itu dikirim dengan `Cache-Control: no-store` supaya tidak muncul lagi lewat tombol kembali, dan kredensial tidak masuk log aplikasi maupun log aktivitas.
  - Penjaga regresi: `tests/Feature/Security/LayarPasswordTeksTest.php` memindai semua view dan controller (tidak boleh ada input teks bernama/ber-id password, teks "Password: {{ }}", respons JSON berisi `password`, atau pesan yang menempelkan password) dan `LayarPasswordBrowserTest.php` memeriksa tampilannya di Chromium.
  - Di luar layar web (sengaja tidak diubah): perintah konsol `users:audit-default-passwords --rotate` dan `UserSeeder` mencetak password acak **sekali** ke terminal operator server.
- **Reset password LMS**: password tetap dibuat sistem LMS, tetapi sekarang tampil tersamar (lihat di atas) dan log dipastikan tidak memuat `credentials`.
- **Sesi lama putus** setelah password berubah (reset mandiri, reset lewat link, ganti password di profil, atau di pengaturan alumni): middleware `auth.session` dipasang di grup admin, alumni, dashboard, dan route login lainnya (verifikasi email, konfirmasi password, ganti password, logout). Tidak ada logout massal saat deploy: hash password di sesi baru disimpan pada request pertama setelah deploy. Yang terputus hanya sesi yang hash password-nya sudah tidak cocok dengan password akun. Hash password kini juga dicatat ke sesi pada saat login (`App\Listeners\CatatHashPasswordDiSesi`, event `Login`), jadi perangkat yang sudah login tetapi belum sempat membuka halaman terlindungi pun ikut terputus ketika pemilik mengganti password di perangkat lain; dulu perangkat seperti itu lolos karena hash yang dicatat pertama kali adalah hash password BARU. Pengecualian yang tersisa hanya sesi yang sudah login sebelum deploy dan belum membuka halaman apa pun sejak itu (hash-nya tercatat pada request pertama setelah deploy).
- **Pemilik akun yang sedang ganti password tidak ikut terlempar** (profil dan pengaturan alumni, lewat `App\Support\GantiPasswordAktif`): hash di sesi perangkat ini diperbarui eksplisit, `remember_token` dirotasi, dan cookie "Ingat saya" perangkat ini dibuat ulang dengan token + hash baru. Perangkat lain (sesi maupun cookie "Ingat saya" lama) putus. Sebelumnya admin yang mengganti password di profil langsung dilempar ke halaman login, karena `Auth::logoutOtherDevices()` mengubah hash password sekali lagi sedangkan hash di sesi ini tetap hash lama.

### C.2 Verifikasi setelah deploy

1. Dari halaman login, "Lupa password" dengan email Anda: email berbahasa Indonesia tiba (cek Inbox, bukan Spam), tombol membuka halaman berbahasa Indonesia, password baru dengan huruf dan angka diterima, `password123` ditolak.
2. Ulangi dengan email yang tidak terdaftar: pesan di layar harus **identik**, dan tidak ada email.
3. Tekan Kirim 6 kali berturut-turut dalam semenit: percobaan ke-6 mendapat halaman 429.
4. Login dua peramban dengan akun yang sama (satu kali dengan "Ingat saya" dicentang); ganti password di peramban A (Profil): peramban A **tidak** dilempar ke login (klik menu lain 2-3 kali), peramban B diminta login ulang pada klik berikutnya. Ulangi dengan akun alumni lewat menu Pengaturan alumni. Terakhir tutup peramban A lalu buka lagi (sesi habis, cookie "Ingat saya" tersisa): tetap masuk.
5. Super-admin: klik ikon kunci pada akun alumni uji, email link reset tiba; **tidak ada** layar yang menampilkan password.
6. Super-admin, halaman Pendaftar Program: klik **Jadikan Alumni** pada peserta uji (email Anda sendiri): modal hanya menampilkan email dan "Email undangan sudah dikirim" (**tanpa kolom password**), email "Undangan Akun Trilogika Edutama" tiba, tombol **Atur Password** membuka halaman set password, setelah itu alumni bisa login. Ulangi di halaman Pendaftar Webinar.
7. Matikan SMTP sementara (atau pakai email palsu di server uji) lalu **Jadikan Alumni** peserta lain: modal menampilkan peringatan "gagal terkirim" dan **link atur password**; tutup modal lalu buka lagi: link sudah hilang. Link itu bisa dibuka di peramban lain untuk mengatur password.
8. Halaman **LMS Enrollment**: Enroll peserta uji (atau Reset Password): kotak password tampil **titik-titik**, ikon mata menampilkan/menyembunyikan, Copy menyalin password asli, dan **tidak ada** teks "Password: ..." di halaman. Muat ulang halaman: kredensial hilang. Tekan tombol kembali peramban setelah pindah halaman: kredensial tidak muncul lagi.
9. Buat Kode Referral dengan "Buat Akun Affiliate Baru": pesan sukses tidak memuat password; alumni menerima email undangan.
10. `/admin/activity-log`: baris `reset_password_dikirim` (pelaku = admin, objek = akun target) dan `password_direset` (pelaku = pemilik akun) muncul, begitu pula `user_dibuat` dan `undangan_dikirim` untuk alumni baru, tanpa token, URL, atau password pada detail.

### C.3 Rollback

Rollback kode aman (tanpa migrasi). Efek samping: pesan dan email kembali ke bahasa Inggris, dan aturan password kembali ke bawaan Laravel.
