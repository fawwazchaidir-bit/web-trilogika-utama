# Tugas Developer LMS: Integrasi dengan Website Utama (per 8 Des 2026)

Untuk: developer aplikasi LMS Trilogika Edutama.
Dari: website utama (`main` @ `2bfbbf8`; PR #45 dan #49 sudah merge).
Acuan: `KOORDINASI-TIM-LMS.md` (hasil konfirmasi 8 Des), `LMS-WEBHOOK-HMAC.md` (kontrak HMAC).

| # | Tugas | Prioritas | Butuh koordinasi waktu |
|---|---|---|---|
| L-1 | Deploy webhook HMAC (LMS PR #5) | **Tinggi**: sinkron kursus saat ini putus | Ya, bersamaan dengan website |
| L-2 | Penanganan respons webhook | Tinggi | Tidak |
| L-3 | Jaga kontrak API `enroll` dan `reset-password` | Tinggi | Tidak |
| L-4 | Jaga kontrak `GET /courses` | Sedang | Tidak |
| L-5 | Konfirmasi URL login | Sedang | Tidak |
| L-6 | Akun peserta lama dengan password awal yang pernah terlihat admin | Sedang (keamanan) | Tidak |

---

## L-1. Deploy webhook HMAC (LMS PR #5) — bersamaan dengan website

Website utama sudah **hanya** menerima webhook ber-HMAC. Pengirim LMS lama ditolak 401, jadi perubahan kursus di LMS tidak sampai ke website sampai L-1 selesai.

**Langkah (jadwal disepakati, mis. Selasa 10.00 WIB):**
1. Tim website membuat secret baru (`openssl rand -hex 32`), mengisi `LMS_WEBHOOK_SECRET` di website, lalu `config:clear`.
2. Tim website menyerahkan secret yang sama lewat **password manager / tautan sekali-buka**. Jangan lewat WhatsApp/email, dan jangan commit ke repo.
3. Developer LMS mengisi `WEB_UTAMA_WEBHOOK_SECRET` dan `WEB_UTAMA_WEBHOOK_URL=https://<domain-web-utama>/api/webhooks/lms/course-update` di `.env` produksi LMS, lalu `config:clear`.
4. Pastikan jam server LMS sinkron NTP (`timedatectl`). Toleransi website ±300 detik.
5. Deploy LMS PR #5.
6. Uji: `php artisan courses:sync-to-main`. Semua kursus harus mendapat 200/201.
7. Uji manual: ubah judul/harga satu kursus percobaan di LMS → cek halaman program di website ikut berubah.
8. Laporkan ke tim website: jumlah kursus tersinkron dan respons yang bukan 2xx (bila ada).

**Jika gagal 401 setelah deploy:** cek berurutan: (1) secret sama persis, tanpa spasi atau baris baru; (2) jam server; (3) signature dihitung dari raw body yang **persis** dikirim. Jangan mematikan verifikasi di sisi website.

---

## L-2. Penanganan respons webhook

Endpoint: `POST /api/webhooks/lms/course-update`, body `{"event": "course.created|course.updated|course.deleted", "course": {...}}`.

**Field `course` yang dibaca website (jangan dihapus atau diubah tipenya):**

| Field | Tipe | Keterangan |
|---|---|---|
| `id` | integer | ID kursus LMS, disimpan sebagai `programs.lms_course_id` (wajib) |
| `title` | string | Judul (wajib untuk created/updated) |
| `status` | string | `published` → program aktif; nilai lain → nonaktif |
| `price` | number | Harga; `0` eksplisit = gratis. Bila tidak dikirim, harga di website tidak diubah. |
| `description` | string (scalar) | Deskripsi program |
| `category_name` | string (scalar) | Nama kategori |
| `thumbnail` | string (scalar, URL) | Gambar program |

Field opsional harus **teks/angka**. Array/objek ditolak 422.

**Perlakuan respons:**

| Respons website | Arti | Tindakan LMS |
|---|---|---|
| 201 `Program created` / 200 `Program updated` / 200 `Program deactivated` | Sukses | Selesai |
| 200 `Program deleted, event ignored` | Program sudah dihapus admin website; sengaja tidak dibuat ulang | **Anggap sukses**, jangan retry |
| 400 / 422 `Invalid payload` | Payload salah | Jangan retry. Catat dan perbaiki data. |
| 401 | Signature/secret/jam salah, atau replay | Jangan retry berulang. Cek konfigurasi (lihat L-1). |
| 503 `Busy, please retry` | Event kursus yang sama sedang diproses | Retry dengan **signature + timestamp baru**, jeda 5–10 detik, maks. 3× |
| 500 / timeout | Error server | Retry maks. 3× dengan backoff, signature baru tiap kali |

---

## L-3. Kontrak API `enroll` dan `reset-password` (dipanggil website)

Website memanggil LMS dengan header `X-API-KEY` dan **timeout 15 detik**.

**`POST {LMS_API_URL}/enroll`.** Body yang dikirim website:
```json
{ "name": "…", "email": "…", "course_id": 123, "payment_ref": "ORDER-ID atau null" }
```
- Respons sukses (200) **wajib** memuat `data.is_new_user` (boolean). Website memakainya untuk pesan ke admin.
- **Jangan pernah** mengirim `credentials`/password dalam respons apa pun. Website sedang menghapus kode lama yang membacanya.
- Kode status: 200 / 401 / 422 / 500 (sesuai konfirmasi LMS). Pesan error dalam `message` berbahasa Indonesia, karena ditampilkan ke admin.
- Pemanggilan ulang `enroll` untuk email + kursus yang sama harus **idempotent**: 200, tanpa enrol ganda dan tanpa email ganda.

**`POST {LMS_API_URL}/reset-password`.** Body: `{ "email": "…" }`.
- 200 = tautan dibuat dan email dijadwalkan. 429 = terlalu sering. Sertakan `retry_after` (detik) bila memungkinkan.
- Tanpa `credentials`.

**Waktu respons:** di bawah 5 detik pada kondisi normal. Proses lambat (kirim email, PDF, API eksternal) dijalankan setelah respons, seperti yang sudah dilakukan.

---

## L-4. Kontrak `GET {LMS_API_URL}/courses`

Website memakai daftar ini di form admin program (memilih kursus LMS). Field yang dipakai: **`id`, `title`**. Field lain boleh berubah.

`GET /courses/{id}` **tidak** dipanggil website, dan `content` lesson tidak dibaca di mana pun. LMS PR #4 aman.

---

## L-5. URL login peserta

Website menampilkan URL login LMS ke admin (kartu info dan tombol "Copy Pesan untuk Peserta" di halaman enrollment) dengan format `{domain LMS}/login`.
- Konfirmasi domain final produksi (`https://lms.trilogikaedutama.id`?).
- Konfirmasi path `/login` tidak akan berubah. Bila berubah, kabari tim website: URL ini bisa diatur lewat `LMS_LOGIN_URL`.

---

## L-6. Akun peserta lama yang dibuat dengan password acak sebelum 27 Feb 2026

Sebelum commit `c281372` (27 Feb 2026), LMS mengirim password awal dalam bentuk teks ke website. Password itu tampil di layar admin dan bisa saja diteruskan lewat chat. Akun yang **belum pernah mengganti password** sejak dibuat masih memakai password yang pernah dilihat pihak lain.

**Yang diminta:**
1. Query jumlah akun peserta yang dibuat lewat `enroll` sebelum 27 Feb 2026 dan password-nya belum pernah diubah. Gunakan kolom `password_changed_at`/`updated_at`, atau penanda yang tersedia di LMS.
2. Laporkan angkanya ke tim website. Jangan kirim daftar email lewat chat.
3. Setelah disetujui CEO: untuk akun-akun itu, set password acak baru (tidak ditampilkan ke siapa pun) dan kirim email "Atur password Anda" dengan tautan reset. Lakukan bertahap (mis. 50 email per jam) supaya SMTP tidak diblokir.
4. Pastikan tidak ada password plaintext di log LMS: `grep -rn "password" storage/logs`. Bila ada, hapus file log terkait.

---

## Format laporan balik ke tim website

| # | Status (Selesai / Dijadwalkan / Butuh info) | Tanggal | Catatan |
|---|---|---|---|
| L-1 | | | jumlah kursus tersinkron, respons non-2xx |
| L-2 | | | |
| L-3 | | | contoh respons `enroll` (tanpa data pribadi) |
| L-4 | | | |
| L-5 | | | domain + path final |
| L-6 | | | jumlah akun terdampak |

---

## Prompt siap tempel (Claude Code / AI assistant di repo LMS)

```text
Kamu bekerja di repo aplikasi LMS Trilogika Edutama. Baca docs ini (disalin dari website utama)
dan kerjakan L-2 s.d. L-6 di sisi LMS; L-1 adalah deploy terkoordinasi, siapkan saja checklistnya.

1. Webhook pengirim (L-2): pastikan payload course berisi id (int), title, status ('published'
   untuk aktif), price (number), description/category_name/thumbnail sebagai string (bukan
   array/objek). Terapkan tabel perlakuan respons: 200 "Program deleted, event ignored" = sukses;
   400/422/401 jangan retry; 503 dan 500/timeout retry maks 3x dengan backoff dan signature +
   timestamp BARU tiap percobaan.
2. API enroll (L-3): respons sukses selalu memuat data.is_new_user (bool); TIDAK PERNAH memuat
   credentials/password; idempotent untuk email+course yang sama (tanpa enrol/email ganda);
   pesan error berbahasa Indonesia; respons < 5 detik (email dikirim setelah respons).
   Tambah test untuk semua poin ini.
3. API reset-password (L-3): 200 tanpa credentials; 429 dengan retry_after bila memungkinkan.
4. GET /courses (L-4): pastikan id dan title tetap ada di setiap item.
5. L-6: buat artisan command (dry-run default) yang MENGHITUNG akun peserta dibuat via enroll
   sebelum 2026-02-27 yang password-nya belum pernah diubah; opsi --execute untuk set password
   acak baru + kirim email atur-password bertahap (rate limit), tanpa pernah menampilkan password.
   Jangan jalankan --execute; cukup siapkan dan laporkan hasil dry-run.
6. Cari sisa kode yang mengembalikan atau me-log password plaintext; laporkan file:baris.

Laporkan dalam tabel: Item | Status | File:baris | Perubahan | Test.
```
