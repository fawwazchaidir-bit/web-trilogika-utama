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
- **Cek kebocoran (sekali):** buka halaman Log Aktivitas dengan DevTools > Network, lalu lihat respons `activity-log?...`. Tiap baris
  hanya boleh berisi kunci `created_at`, `pelaku`, `jenis`, `event`, `objek`, `ip_address`, `detail`, `DT_RowIndex`; tidak boleh ada
  `subject`, `causer`, atau `properties` di luar `detail`. Pastikan juga `APP_DEBUG=false` di `.env` produksi. Nilai Setting yang
  kuncinya sensitif (mis. `midtrans_server_key`) tampil `[disembunyikan]` di kolom Detail.
- Retensi berjalan otomatis lewat cron yang sudah ada: log otentikasi 180 hari (`audit:prune-auth`), semua log 365 hari
  (`activitylog:clean`). Cek sekali: `php artisan schedule:list`.

### A.2 Rollback

Rollback kode aman. Tabel `activity_log` boleh dibiarkan (data audit). Hanya bila benar-benar perlu:
`php artisan migrate:rollback --step=4`.
