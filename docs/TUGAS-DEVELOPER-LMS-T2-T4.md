# Tugas Developer: PR gabungan LMS T-2, T-3, T-4 (+ T-5 XSS)

**Tanggal:** 10 Des 2026
**Base:** `main` terbaru (≥ `010386d`). Satu PR, tidak stacked.
**Judul PR:** `LMS: hapus password plaintext, URL login /login, pesan admin, XSS tombol konfirmasi (T-2..T-5)`
**Estimasi:** ±1 hari kerja.
**Latar:** jawaban tim LMS 8 Des 2026, lihat `docs/KOORDINASI-TIM-LMS.md` bagian "Hasil konfirmasi Tim LMS". Kontrak API: `docs/TUGAS-DEVELOPER-LMS.md` L-3 dan L-5.

## 0. Kondisi kode sekarang (sudah dicek di `main`)

| Lokasi | Masalah |
|---|---|
| `app/Services/LmsService.php:39-48` `loginUrl()` | Mengembalikan asal domain saja (`https://lms.x`). Halaman `/` LMS adalah landing page, login ada di `/login`. |
| `app/Http/Controllers/Admin/EnrollmentController.php:70-76` (`store`) dan `:103-110` (`resetPassword`) | Masih membaca `data.credentials` (password plaintext dari LMS lama) dan menaruhnya di flash sesi. |
| `resources/views/enrollment/index.blade.php:17-80` | Menampilkan blok "Kredensial User Baru" (password tersamar, bisa dibuka) dan "Copy Semua" yang **menyalin password**. |
| `EnrollmentController:31-37` | Header `no-store` hanya karena kredensial di halaman. |
| `EnrollmentController::resetPassword` | Pesan sukses "Password berhasil direset" menyesatkan: LMS hanya **menjadwalkan email** berisi tautan. 429 (terlalu sering) jatuh ke pesan error umum. |
| `EnrollmentController::store` | Tidak dicatat di log aktivitas (reset sudah: `reset_password_lms`). |
| `resources/views/enrollment/index.blade.php:127` dan `:135` | **XSS (T-5):** `onclick="return confirm('Enroll {{ $payment->nama }} ke LMS?')"`. `{{ }}` meng-escape `'` menjadi `&#039;`, tetapi peramban men-decode entity di atribut **sebelum** menjalankan JS. Nama berisi `');alert(document.cookie);//` dieksekusi saat admin mengklik Enroll. `nama` diisi bebas dari form pendaftaran publik (`StoreRegistrationRequest`: `required|string|max:255`). Email juga boleh memuat `'` menurut aturan `email`. |

## 1. T-2: URL login LMS = `/login`

1. `config/services.php` → `lms`: tambah `'login_url' => env('LMS_LOGIN_URL'),`.
2. `.env.example`, di bawah `LMS_API_KEY=`:
   ```
   # Opsional. Alamat halaman login peserta LMS. Kosong = {asal LMS_API_URL}/login
   LMS_LOGIN_URL=
   ```
3. `LmsService::loginUrl()`:
   - Bila `config('services.lms.login_url')` terisi dan berupa URL `http`/`https` valid, kembalikan apa adanya (`rtrim` garis miring akhir). Nilai bukan URL dianggap kosong.
   - Selain itu: `{skema}://{host}[:port]/login` dari `LMS_API_URL`. Tetap `null` bila URL LMS kosong atau tidak valid.
   - Perbarui docblock.
4. Perbarui dataset test `R16: URL login LMS diturunkan dari asal LMS_API_URL` (`tests/Feature/R16/LmsTimeoutDanUrlLoginTest.php`): semua hasil non-null berakhiran `/login`. Tambah kasus `LMS_LOGIN_URL` terisi, dan kasus `LMS_LOGIN_URL` berisi teks bukan URL (jatuh ke turunan).

## 2. T-4: Jangan pernah membaca atau menampilkan password LMS (keamanan, prioritas tertinggi di PR ini)

### 2.1 `LmsService`
- `enrollUser` dan `resetPassword`: sebelum mengembalikan `data`, **buang** kunci `credentials` dan `password` di level mana pun:
  ```php
  $json = $response->json() ?? [];
  Arr::forget($json, ['credentials', 'data.credentials', 'password', 'data.password']);
  ```
  Ini lapis pertahanan bila LMS lama masih mengirimnya.
- Log gagal saat ini mencatat `body` mentah. Ganti dengan `Str::limit($response->body(), 500)` **setelah** menghapus pola password. Cara paling sederhana: catat `status` + `json('message')` saja, tanpa body.

### 2.2 `EnrollmentController`
- Hapus semua pembacaan `credentials` dan `->with('credentials', …)`.
- Status peserta baru/lama: `$baru = data_get($result['data'], 'data.is_new_user', data_get($result['data'], 'is_new_user'));`
  Kontrak L-3 menyebut `data.is_new_user`; baca keduanya supaya tahan bentuk respons.
- Pesan sukses `store`:
  - `true`: "Akun LMS baru dibuat untuk {nama}. Tautan atur password dikirim ke email peserta (bisa butuh beberapa menit)."
  - `false`: "{nama} sudah punya akun LMS dan sudah didaftarkan ke kursus."
  - `null` (LMS belum mengirim field): "{nama} berhasil didaftarkan ke LMS."
- Hapus blok header `no-store` di `index()`, karena halaman tidak lagi memuat rahasia. Kirim URL login ke view seperti sekarang (`$lmsLoginUrl`).
- `store`: tambahkan `AuditLog::record('enroll_lms', $payment, ['email' => $payment->email, 'lms_course_id' => …, 'berhasil' => …, 'akun_baru' => $baru])`. Ikuti pola `reset_password_lms` dan pastikan label event muncul di halaman log aktivitas, bila labelnya dipetakan.

### 2.3 View `enrollment/index.blade.php`
- Hapus seluruh blok `@if (session('credentials')) … @endif`, termasuk `<style>`, `x-password-input`, `copyToClipboard`, dan `copyAllCredentials`.
- Ganti dengan kartu info kecil yang **selalu** tampil bila `$lmsLoginUrl` ada:
  > Alamat login LMS untuk peserta: `{url}` [Copy]

  Tombol "Copy Pesan untuk Peserta" menyalin teks berikut, **tanpa password**:
  ```
  Halo {nama}, akun LMS Trilogika Edutama Anda sudah aktif.
  Login di: {url}
  Email: {email}
  Bila belum punya password, cek email "Atur password" dari LMS, atau klik "Lupa password" di halaman login.
  ```
  Tombol ini ada **per baris** pada peserta yang sudah enrolled. Nilai dikirim lewat `data-*` + `@js`, bukan disisipkan ke string JS mentah.
- `tests/Feature/Security/LayarPasswordTeksTest.php:162`: keluarkan `enrollment/index.blade.php` dari `$diizinkan`. Setelah PR ini tidak ada view yang boleh memuat password.

### 2.4 Pembersihan di server (sekali, setelah deploy; masukkan ke checklist PR)
```bash
cd ~/public_html
grep -l 'credentials' storage/framework/sessions/* 2>/dev/null | xargs -r rm
grep -n '"password"' storage/logs/*.log    # harus kosong; bila ada, hapus baris/berkas terkait
```
Admin yang sesinya terhapus cukup login ulang.

## 3. T-3: Pesan admin sesuai kode status LMS

Di `LmsService`, kembalikan juga `status` (int) pada hasil gagal. Controller memetakan:

| Kode | `enroll` | `reset-password` |
|---|---|---|
| 200 | lihat 2.2 | "Permintaan berhasil. Tautan atur password dikirim ke email {email} (bisa butuh beberapa menit)." |
| 401 | "Koneksi ke LMS ditolak (API key tidak cocok). Hubungi developer." | sama |
| 422 | `message` dari LMS (berbahasa Indonesia, kontrak L-3). Fallback: "Data ditolak LMS. Periksa email peserta." | sama |
| 429 | n/a | "Terlalu sering meminta reset untuk peserta ini. Coba lagi {menit} menit lagi." `menit` = `ceil(retry_after/60)` bila ada, selain itu "beberapa". |
| 5xx / timeout | pesan sekarang ("Tidak dapat terhubung…" / "LMS menolak…") | sama |

`message` dari LMS ditampilkan lewat `{{ }}`, bukan `{!! !!}`, dan dibatasi 200 karakter.

## 4. T-5: XSS di tombol konfirmasi

Baris 127 dan 135:
```blade
<button … onclick="return confirm(@js('Enroll '.$payment->nama.' ke LMS?'))">
<button … onclick="return confirm(@js('Reset password untuk '.$payment->email.'?'))">
```
`@js` menghasilkan literal JS yang aman di dalam atribut HTML. Alternatif: pindahkan teks ke `data-confirm="{{ … }}"` dan satu listener JS. Sekalian, cari pola yang sama di view lain:
```bash
grep -rn "confirm('[^']*{{" resources/views
```
Per `main` `010386d` hanya dua baris ini yang cocok; pastikan tetap nol setelah PR.

## 5. Test wajib (Feature, SQLite)

1. Respons LMS palsu berisi `credentials` (bentuk top-level **dan** `data.credentials`) → redirect ke halaman enrollment: HTML **tidak** memuat password, sesi **tidak** punya kunci `credentials`.
2. `is_new_user` true / false / tidak ada → tiga pesan sesuai 2.2.
3. `reset-password` 200 → pesan "Tautan atur password dikirim…"; tidak ada kata "berhasil direset".
4. `reset-password` 429 dengan `retry_after: 300` → "Coba lagi 5 menit lagi"; tanpa `retry_after` → "beberapa menit".
5. 401 dan 422 (dengan `message`) → pesan sesuai tabel 3; `message` berisi `<script>` tampil ter-escape.
6. `loginUrl()`: dataset diperbarui (2.1 poin 4).
7. Halaman enrollment memuat URL login LMS yang berakhiran `/login`, tidak memuat `app.url`, dan tidak memuat kata "Password:".
8. **XSS:** pesanan dengan `nama = "x');alert(1);//"` → HTML tombol Enroll memuat literal hasil `@js` dan tidak memuat `confirm('Enroll x');alert(1)`.
9. `enroll_lms` tercatat di `audit_logs` (berhasil dan gagal).
10. Log gagal tidak memuat password: fake respons 500 berisi `"password":"Rahasia-123"` → `Log::spy()` tidak menerima string `Rahasia-123`.

Perbarui test lama yang mengasumsikan kredensial tampil:
- `tests/Feature/Security/LayarPasswordBrowserTest.php:40-…`: ubah menjadi "kredensial dari LMS tidak pernah tampil".
- `tests/Feature/Security/LayarPasswordTeksTest.php:379-431`.
- `tests/Feature/R16/LmsTimeoutDanUrlLoginTest.php:85-101`: "Copy Semua" sekarang berupa "Copy Pesan untuk Peserta".

Full suite hijau, `vendor/bin/pint --test` bersih untuk file yang diubah, CI hijau.

## 6. Checklist deploy (tambahkan ke `docs/CHECKLIST-DEPLOY-FINAL.md`)

1. Deploy kode. Tidak ada migrasi.
2. Opsional: isi `LMS_LOGIN_URL` bila halaman login LMS bukan `{domain}/login`.
3. `php artisan config:cache && php artisan view:clear`.
4. Jalankan pembersihan 2.4.
5. Uji di produksi dengan 1 pesanan uji: Enroll → pesan "Akun LMS baru dibuat…" → email atur password diterima → login lewat URL di kartu info berhasil.

## 7. Di luar cakupan

- Akun LMS lama yang password-nya pernah tampil (L-6): dikerjakan tim LMS setelah persetujuan CEO.
- Aktivasi secret webhook (T-1): tugas tim server + LMS.
- Kirim email/WhatsApp otomatis ke peserta dari website: tidak dikerjakan, tetap lewat tombol Copy.

## 8. Format laporan PR

- Ringkasan per T-2 / T-3 / T-4 / T-5 + file yang diubah.
- Daftar test baru dan test lama yang diubah (dengan alasan).
- Output full suite (jumlah passed) dan pint.
- Screenshot halaman enrollment setelah enroll uji (tanpa password).

## Prompt siap tempel untuk developer

```
Kerjakan docs/TUGAS-DEVELOPER-LMS-T2-T4.md di repo web-trilogika-utama, base main terbaru, satu PR.
Urutan: T-4 (hapus pembacaan dan tampilan password LMS, buang credentials di LmsService), T-5 (XSS tombol
confirm pakai @js), T-2 (loginUrl /login + LMS_LOGIN_URL), T-3 (pesan per kode status, 429 dengan retry_after).
Tulis 10 test di bagian 5 dan perbarui test lama yang disebut. Jangan ubah kontrak API ke LMS.
Jalankan full suite dan pint. Laporkan dengan format bagian 8.
```
