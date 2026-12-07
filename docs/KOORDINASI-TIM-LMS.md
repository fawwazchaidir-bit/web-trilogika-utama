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
