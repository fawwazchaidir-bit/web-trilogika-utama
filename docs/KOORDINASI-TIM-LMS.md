# Koordinasi dengan Tim LMS: Perubahan API Web Utama (PR #45, #49)

Dokumen ini berisi dua bagian:
- **A.** Pesan siap kirim ke penanggung jawab LMS (WhatsApp/email).
- **B.** Prompt siap tempel untuk tim LMS. Jika mereka memakai Claude Code / AI coding assistant di repo LMS, prompt ini memeriksa kode mereka secara otomatis.

Target: konfirmasi tertulis dari tim LMS **sebelum PR #45 di-merge**.

---

## A. Pesan ke Tim LMS (siap kirim)

> Halo tim LMS,
>
> Kami sedang merapikan integrasi LMS ↔ website utama Trilogika Edutama. Ada beberapa perubahan di sisi website utama yang menyentuh sistem LMS. Mohon dicek dan dikonfirmasi **sebelum [tanggal]**, supaya penerbitan sertifikat dan sinkron kursus tidak terganggu.
>
> **1. API terbit sertifikat (`POST /api/lms/certificates`): ada kode status baru**
>
> | Situasi | Sebelumnya | Sekarang |
> |---|---|---|
> | Sertifikat baru terbit | 201 | 201 (tetap) |
> | Sertifikat untuk peserta + kursus yang sama **sudah pernah** terbit (mis. retry) | 201 + sertifikat **ganda** | **200** + sertifikat yang sudah ada (tidak dobel) |
> | Request yang sama sedang diproses (dua request bersamaan) | — | **503**: coba lagi beberapa detik kemudian |
> | Program kursus sudah dihapus admin website | 500 / sertifikat di program liar | **422**: sertifikat tidak diterbitkan |
>
> Bentuk JSON sukses **tidak berubah** (`success`, `message`, `data.uuid`, `data.no_sertifikat`, `data.validation_url`, dst.).
>
> Mohon dipastikan:
> - LMS menganggap **200 dan 201 sama-sama sukses** (cek `success: true`), bukan hanya 201.
> - Pada **503**, LMS mengulang request setelah jeda (mis. 5 detik, maksimal 3 kali).
> - Pada **422**, LMS **tidak** mengulang. Cukup catat dan beri tahu admin.
>
> **2. Mohon kirim `course_id` di API sertifikat**
>
> Tambahkan field `course_id` (ID kursus di LMS, integer) pada body `POST /api/lms/certificates`. Sekarang program dicari dari judul. Kalau admin mengganti judul program di website, sertifikat bisa masuk ke program duplikat. Dengan `course_id`, sertifikat selalu masuk ke program yang benar.
>
> **3. `jenis_kelamin`**
>
> Nilai yang diterima: `Laki-Laki`, `Perempuan`, `L`, atau `P` (boleh kosong). Nilai lain ditolak 422.
>
> **4. Webhook kursus (`POST /api/webhooks/lms/course-update`)**
>
> Bila kursus yang programnya sudah **dihapus admin** di website diedit di LMS, website kini menjawab **200 "Program deleted, event ignored"** dan **tidak** membuat ulang program. Mohon perlakukan respons ini sebagai sukses (tidak perlu retry).
>
> **5. Panggilan website → LMS (enroll & reset password peserta)**
>
> Website kini memberi batas waktu **15 detik** per panggilan ke API LMS. Mohon konfirmasi endpoint enroll dan reset password LMS normalnya menjawab di bawah 15 detik.
>
> **6. URL login LMS**
>
> Di teks "Copy Semua" pada halaman enrollment admin, website kini menuliskan URL login LMS dari alamat API LMS (`LMS_API_URL`, hanya domain). Mohon konfirmasi alamat login peserta yang benar, apakah ada subfolder/path khusus (contoh: `https://lms.trilogikaedutama.id/login`).
>
> Mohon balasan berisi:
> - [ ] Poin 1: LMS sudah/akan menangani 200, 503, 422 (+ estimasi tanggal bila perlu perubahan)
> - [ ] Poin 2: LMS akan mengirim `course_id` (estimasi tanggal)
> - [ ] Poin 3: nilai `jenis_kelamin` yang dikirim LMS saat ini
> - [ ] Poin 4: respons webhook 200 "event ignored" tidak menimbulkan error di LMS
> - [ ] Poin 5: waktu respons enroll/reset password normal
> - [ ] Poin 6: URL login peserta yang benar
>
> Terima kasih.
>
> Fawwaz Chaidir, CEO Trilogika Edutama

---

## B. Prompt untuk Tim LMS (tempel ke Claude Code / AI assistant di repo LMS)

```text
Kamu bekerja di repository aplikasi LMS Trilogika Edutama. Website utama (Laravel) mengubah
kontrak API yang dipanggil LMS dan yang memanggil LMS. Tugasmu: AUDIT kode LMS terhadap
perubahan di bawah, lalu laporkan apa yang sudah kompatibel dan apa yang perlu diubah.
Jangan mengubah kode dulu, cukup laporan + usulan patch.

=== A. LMS -> Website: POST {WEB_UTAMA}/api/lms/certificates (header X-API-Key) ===
Body (JSON): nama*, email*, course_title*, course_id (BARU, integer ID kursus LMS, mohon dikirim),
nik, telepon, tanggal_lahir (Y-m-d), tempat_lahir, jenis_kelamin (Laki-Laki|Perempuan|L|P),
predikat, predikat_en, schema_id.

Respons:
- 201 {success:true, data:{...}}  -> sertifikat baru terbit
- 200 {success:true, data:{...}}  -> BARU: sertifikat peserta+kursus ini sudah ada, dikembalikan (bukan dobel)
- 503 {success:false, message}    -> BARU: request sama sedang diproses; ulangi setelah jeda
- 422 {success:false, message}    -> validasi gagal ATAU (BARU) program kursus sudah dihapus admin; JANGAN retry
- 500 {success:false, message}    -> error server; boleh retry dengan backoff
Bentuk data sukses: data.id, data.no_sertifikat, data.uuid, data.tanggal_terbit, data.status,
data.validation_url, data.peserta{id,nama,email}, data.program{id,title}.

Periksa:
1. Di mana LMS memanggil endpoint ini (cari "lms/certificates", "certificates", "X-API-Key").
2. Apakah sukses hanya dicek dengan status === 201? Harus menerima 200 dan 201 (atau cek success === true).
3. Penanganan 503: ada retry dengan jeda (usul: 5 detik, maks 3x)?
4. Penanganan 422: tidak di-retry, dicatat, dan admin diberi tahu?
5. Apakah course_id sudah dikirim? Bila belum, tunjukkan tempat menambahkannya (ID kursus LMS).
6. Nilai jenis_kelamin yang dikirim: pastikan salah satu dari Laki-Laki|Perempuan|L|P atau null.
7. Timeout dan retry: request yang timeout lalu diulang kini aman (tidak dobel); pastikan retry
   tidak lebih dari 3x dan memakai backoff.

=== B. LMS -> Website: webhook POST {WEB_UTAMA}/api/webhooks/lms/course-update (HMAC) ===
Respons baru: 200 {"message":"Program deleted, event ignored"} bila program sudah dihapus admin
di website. Periksa: respons 200 dengan body ini dianggap sukses dan tidak di-retry.
(Kontrak HMAC tidak berubah: header X-LMS-Timestamp + X-LMS-Signature.)

=== C. Website -> LMS (endpoint milik LMS) ===
Website kini memakai timeout 15 detik untuk memanggil API LMS (enroll peserta, reset password).
Periksa endpoint enroll dan reset password di LMS: apakah ada proses lambat (kirim email sinkron,
generate PDF, panggilan eksternal) yang bisa melebihi 15 detik? Bila ya, usulkan dipindah ke queue.

=== D. URL login ===
Sebutkan URL login peserta LMS yang benar (domain + path), dan apakah berbeda dari base URL API.

Format laporan:
- Tabel: Poin | Status (OK / Perlu ubah) | File:baris | Usulan perubahan
- Estimasi effort per perubahan
- Daftar pertanyaan bila ada yang ambigu
```

---

## Setelah tim LMS membalas

| Jawaban LMS | Tindakan di website |
|---|---|
| LMS hanya menerima 201 dan belum bisa diubah cepat | Minta developer mengubah respons "sudah ada" di #45 kembali ke **201** (tetap tanpa duplikat), lalu merge |
| LMS tidak punya retry untuk 503 | Minta developer mengganti 503 menjadi **409** atau memperpanjang tunggu lock, sebelum merge |
| LMS belum bisa kirim `course_id` dalam waktu dekat | Merge #45 tetap aman (tidak lagi 500). Minta developer menyimpan `lms_course_id` saat program cocok lewat judul (temuan #45 di `AUDIT-PR-39-50.md`) |
| URL login berbeda dari domain API | Tambah variabel `.env` `LMS_LOGIN_URL` (perubahan kecil di #49) |
| Semua OK | Merge #45 dan #49. Deploy **bersamaan** dengan perubahan LMS (bila ada) |

---

## Hasil konfirmasi Tim LMS (8 Des 2026) dan tindak lanjut

### Ringkasan jawaban LMS
| # | Jawaban LMS | Dampak ke website |
|---|---|---|
| 1 | Tidak ada LMS di produksi yang memanggil `/api/lms/certificates` | **#45 aman di-merge.** Kode status baru tidak memengaruhi siapa pun. |
| 2 | Pengirim webhook LMS lama masih mengirim secret mentah, sehingga ditolak 401 oleh website (HMAC). Patch LMS PR #5 siap. | **Sinkron kursus LMS → website saat ini kemungkinan putus** (sejak HMAC live). Perlu aktivasi bersamaan, lihat T-1. |
| 3 | Login peserta di `{domain}/login`; `/` adalah landing page | #49 perlu menambahkan `/login` (T-2) |
| 4 | Email atur/reset password dikirim setelah respons. `enroll`: 200/401/422/500. `reset-password`: 200/401/422/429/500. `/courses/{id}` akan berhenti mengirim `content` lesson. | Pesan admin disesuaikan (T-3). **Website tidak membaca `content` lesson** (dicek di kode), jadi aman. |
| 5 | LMS lama (sebelum 27 Feb 2026) mengirim `credentials` berisi password plaintext. Website masih membacanya. | **Benar** (dicek di kode). Hapus kode itu dan bersihkan salinan di sesi (T-4) |

### Tindak lanjut developer

**T-1. Aktivasi webhook HMAC (bersamaan dengan LMS PR #5). Prioritas tinggi, sinkron kursus sedang putus.**
1. Buat secret baru di server website: `openssl rand -hex 32`.
2. Isi `LMS_WEBHOOK_SECRET` di `.env` produksi website, lalu `php artisan config:clear`.
3. Serahkan nilai yang **sama** ke tim LMS untuk `WEB_UTAMA_WEBHOOK_SECRET` lewat jalur aman: password manager bersama atau tautan sekali-buka. **Jangan** lewat WhatsApp/email biasa.
4. Pastikan jam kedua server sinkron (NTP); toleransi website 300 detik.
5. Tim LMS men-deploy PR #5 dan menjalankan `php artisan courses:sync-to-main`.
6. Cek di website: program hasil sinkron terbarui, dan `storage/logs` tidak berisi 401 webhook baru.

**T-2. #49: URL login LMS ditambah `/login` (sebelum merge #49).**
- **Status:** dikerjakan di PR `LMS: hapus password plaintext, URL login /login, pesan admin, XSS tombol konfirmasi (T-2..T-5)` (spesifikasi `docs/TUGAS-DEVELOPER-LMS-T2-T4.md`, langkah deploy di `docs/CHECKLIST-DEPLOY-FINAL.md` bagian *LMS · T-2..T-5*).
- `LmsService::loginUrl()` mengembalikan `{skema}://{host}[:port]/login`.
- Tambahkan `LMS_LOGIN_URL` (opsional) di `.env.example` + `config/services.php`. Bila terisi, nilainya dipakai apa adanya. Ini berguna kalau hosting LMS kelak berbeda dari domain API.
- Sesuaikan test `loginUrl`.

**T-3. Pesan admin enroll/reset password LMS.**
- **Status:** dikerjakan di PR `LMS: hapus password plaintext, URL login /login, pesan admin, XSS tombol konfirmasi (T-2..T-5)` (spesifikasi `docs/TUGAS-DEVELOPER-LMS-T2-T4.md`, langkah deploy di `docs/CHECKLIST-DEPLOY-FINAL.md` bagian *LMS · T-2..T-5*).
- Sukses (200): ganti "Password berhasil direset" menjadi **"Permintaan berhasil. Tautan atur password dikirim ke email peserta (bisa butuh beberapa menit)."** Teks lama terdengar seperti email sudah pasti sampai.
- `reset-password` 429: tampilkan "Terlalu sering meminta reset untuk peserta ini. Coba lagi beberapa menit lagi." (bukan pesan error umum).

**T-4. Hapus pembacaan `credentials` plaintext dari respons LMS. Prioritas tinggi (keamanan).**
- **Status:** dikerjakan di PR `LMS: hapus password plaintext, URL login /login, pesan admin, XSS tombol konfirmasi (T-2..T-5)` (spesifikasi `docs/TUGAS-DEVELOPER-LMS-T2-T4.md`, langkah deploy di `docs/CHECKLIST-DEPLOY-FINAL.md` bagian *LMS · T-2..T-5*).
- **Lokasi:**
  - `app/Http/Controllers/Admin/EnrollmentController.php:57-63` dan `:86-91` (`->with('credentials', ...)`);
  - `resources/views/enrollment/index.blade.php:17-45` (menampilkan email + password dan tombol "Copy Semua").
- **Ubah:**
  - Jangan pernah membaca `data.credentials`.
  - Pakai `data.is_new_user`. Bila `true`, tampilkan "Akun LMS baru dibuat; tautan atur password dikirim ke email peserta". Bila `false`, tampilkan "Peserta sudah punya akun LMS dan sudah didaftarkan ke kursus".
  - Blok kredensial dan teks "Copy Semua" yang memuat password dihapus. "Copy Semua" cukup berisi URL login (T-2) + email. *(Hasil akhir: tombol "Copy Semua" tidak ada lagi; diganti kartu alamat login + tombol "Copy Pesan untuk Peserta" per baris, berisi URL login `/login` dan email, tanpa password.)*
- **Kerjakan di atas #39** (atau setelah #39 merge), karena #39 menyentuh `EnrollmentController` yang sama (`AuditLog`).
- **Bersihkan salinan lama di server** (sekali, setelah deploy):
  - Sesi: `grep -l 'credentials' storage/framework/sessions/* | xargs -r rm`. Hanya admin yang sesinya berisi kredensial yang perlu login ulang.
  - Log: `grep -n '"password"' storage/logs/*.log` harus kosong. Kode saat ini hanya mencatat email saat sukses dan body respons saat gagal.
- **Test:**
  - Respons LMS palsu yang masih berisi `credentials` → halaman enrollment **tidak** memuat password.
  - `is_new_user` true/false menampilkan pesan yang sesuai.

### Jawaban untuk Tim LMS (siap kirim)

> Terima kasih atas konfirmasinya. Jawaban kami:
>
> **(a) Secret webhook:** kami buatkan secret baru, diisi di `LMS_WEBHOOK_SECRET` produksi website, dan diserahkan ke tim LMS lewat [password manager / tautan sekali-buka] pada [tanggal, jam]. Mohon PR #5 dideploy di jam yang sama, lalu jalankan `php artisan courses:sync-to-main` dan kabari hasilnya.
>
> **(b) URL LMS:** `LMS_API_URL` produksi website = `[isi dari .env produksi]`. Kami setuju menambahkan `/login`. Mohon konfirmasi domain final dari hosting (`https://lms.trilogikaedutama.id`?).
>
> **(c) `content` lesson:** website **tidak** membaca `content` lesson. Website hanya memanggil `/enroll`, `/reset-password`, dan `/courses` (daftar), dan dari webhook hanya memakai `description`. PR LMS #4 aman di-merge.
>
> **(5) `credentials`:** benar, website masih membacanya. Kami hapus dan ganti dengan `is_new_user`, serta membersihkan sisa di sesi server.
>
> Fawwaz Chaidir, CEO Trilogika Edutama
