# Checklist Deploy Produksi — Perbaikan Fitur Eksisting (Audit 2026-12-07)

Dokumen ini dikumpulkan per PR perbaikan (`docs/TUGAS-DEVELOPER-PERBAIKAN-FITUR-EKSISTING.md`). Setiap PR menambah bagiannya sendiri. Langkah dasar deploy (Midtrans, cron, `.env` lengkap) ada di `README.md` bagian *Deploy ke cPanel* dan `docs/CHECKLIST-TIM.md`.

Penanda: **[WAJIB]** tidak boleh dilewati · **[CEK]** verifikasi · **[OPSIONAL]** boleh ditunda.

---

## PR-7 · S13 — Log dirotasi harian dan hanya mencatat warning ke atas

Penyebab: `LOG_CHANNEL=stack` memakai channel `single` (satu file `storage/logs/laravel.log` tanpa batas) dan `LOG_LEVEL=debug` mencatat semuanya, termasuk notifikasi Midtrans dan sinkron pembayaran tiap 10 menit. Kuota disk cPanel bisa penuh, lalu sesi dan upload gagal sehingga situs error.

Kode sudah mengubah channel `stack` menjadi `daily` (rotasi per hari, file lama dihapus otomatis setelah 14 hari) dan `.env.example` menjadi `LOG_CHANNEL=daily`, `LOG_LEVEL=warning`. **File `.env` produksi tidak ikut berubah dari kode**, jadi langkah di bawah wajib dikerjakan manual.

Langkah produksi (bisa dikerjakan hari ini juga, tanpa menunggu deploy kode):

- [ ] **[WAJIB]** Cek ukuran log saat ini: `ls -lh storage/logs/` dan `df -h` (atau lihat kuota disk di cPanel).
- [ ] **[WAJIB]** Ubah `.env` produksi:
  ```
  LOG_CHANNEL=daily
  LOG_LEVEL=warning
  ```
- [ ] **[WAJIB]** `php artisan config:clear` (bila memakai cache konfigurasi: lanjutkan `php artisan config:cache`).
- [ ] **[WAJIB]** Arsipkan atau hapus `storage/logs/laravel.log` lama bila besar. Rotasi harian hanya membuat dan menghapus file berpola `laravel-YYYY-MM-DD.log`; file `laravel.log` lama **tidak** dihapus otomatis. Contoh arsip: `gzip -c storage/logs/laravel.log > ~/laravel-$(date +%F).log.gz && : > storage/logs/laravel.log`.
- [ ] **[CEK]** Setelah ada trafik, `storage/logs/` berisi `laravel-<tanggal hari ini>.log`, dan tidak ada lagi pertumbuhan pada `laravel.log`.

Dampak yang perlu diketahui tim:

- Nama file log berubah menjadi `storage/logs/laravel-YYYY-MM-DD.log`. Dokumen lama (`docs/CHECKLIST-TIM.md`, `docs/CHECKLIST-DEPLOY-PR-3-25.md`, `docs/LMS-WEBHOOK-HMAC.md`) yang menyebut `storage/logs/laravel.log` kini berarti file harian itu.
- Dengan `LOG_LEVEL=warning`, baris level `info` seperti *Midtrans notification diproses* dan *LMS Enrollment Success* **tidak lagi tercatat**. Untuk memverifikasi satu transaksi riil, cukup lihat status pesanan dan kolom `payment_synced_at`. Bila perlu menelusuri sementara, set `LOG_LEVEL=info`, `php artisan config:clear`, lalu kembalikan ke `warning` setelah selesai.
- Peringatan konfigurasi (mis. *PESERTA_API_KEY belum dikonfigurasi*, *LMS_WEBHOOK_SECRET belum dikonfigurasi*) dan error tetap tercatat karena levelnya warning ke atas.
- Retensi 14 hari diatur di `config/logging.php` (`channels.daily.days`).

---

## PR-7 · R6 — Admin yang juga punya role alumni (pengecekan data, opsional)

Kode: setelah login, admin/super-admin selalu masuk ke `/dashboard` (bukan `/alumni`) walau masih memegang role `alumni`, dan promosi alumni tidak lagi menambah role `alumni` ke akun admin/super-admin. Role `alumni` yang **sudah telanjur** menempel pada akun admin tidak dihapus otomatis.

- [ ] **[OPSIONAL]** Lihat akun admin yang masih punya role alumni (tidak berbahaya, hanya untuk dirapikan lewat menu kelola user bila diinginkan). Sintaks MySQL (backslash pada nama kelas digandakan):
  ```sql
  SELECT u.id, u.email
  FROM users u
  JOIN model_has_roles mhr ON mhr.model_id = u.id AND mhr.model_type = 'App\\Models\\User'
  JOIN roles r ON r.id = mhr.role_id
  GROUP BY u.id, u.email
  HAVING SUM(r.name IN ('admin', 'super-admin')) > 0 AND SUM(r.name = 'alumni') > 0;
  ```

---

## PR-7 · R16 — Perbaikan kecil (tanpa migrasi)

Tidak ada migrasi dan tidak ada variabel `.env` baru. Yang perlu dicek setelah deploy:

- [ ] **[CEK]** `LMS_API_URL` terisi benar (mis. `https://<domain-lms>/api/v1`). Tombol *Copy Semua* di `/admin/enrollment` kini menulis `Silakan login di: <asal LMS_API_URL>` (skema + host, tanpa path `/api/v1`), bukan `APP_URL` web utama. Bila halaman login LMS bukan di akar domainnya, beri tahu developer.
- [ ] **[CEK]** Form lead Meta (`/meta/sukses`) kini menolak `fbads_id` yang tidak ada (422). Halaman iklan yang sudah dihapus dari admin tidak bisa lagi menerima lead; ini disengaja.
- [ ] **[CEK]** Klik tombol status sertifikasi (Diterima / Tidak Diterima) dan tombol status pesan Facebook di admin tetap berfungsi. Id yang tidak ada kini menjawab 404, bukan 500.
- [ ] **[CEK]** Judul artikel atau portofolio lebih dari 255 karakter kini ditolak dengan pesan validasi (dulu 500 di MySQL).
- [ ] Urutan katalog `/programs` dan `/category-program/*` kini stabil antar-halaman (tiebreaker `id`); tidak ada perubahan tampilan.
- [ ] Panggilan ke LMS (enroll, reset password, daftar course) kini dibatasi 15 detik. Bila LMS sering lambat dari 15 detik, admin melihat pesan *Tidak dapat terhubung ke LMS* dan bisa mengulang.
