# Daftar Tugas Developer — web-trilogika-utama

**Disusun:** 3 Desember 2026
**Sumber temuan:** [`docs/AUDIT-KEAMANAN-2026-12-02.md`](./AUDIT-KEAMANAN-2026-12-02.md)
**Branch kerja:** `claude/epic-volta-mwvc1q`

Dokumen ini adalah daftar kerja yang bisa langsung dieksekusi. Setiap tugas punya: prioritas, estimasi, file yang disentuh, langkah, dan **kriteria selesai** (Definition of Done). Kerjakan berurutan per fase; jangan lompat ke Fase 2 sebelum Fase 0 dan Fase 1 live di production.

---

## Ringkasan

| Fase | Isi | Estimasi | Status |
|---|---|---|---|
| **0** | Deploy perbaikan pembayaran otomatis (C1) & kuota promo (C2) | 0,5 hari | ✅ Kode sudah jadi, tinggal deploy & konfigurasi |
| **1** | Celah kritis sisa: C3, C4, C5, bug namespace LMS, perbaikan test | 2–3 hari | ✅ Kode sudah jadi (lihat *Status Fase 1*), tinggal deploy + sisi LMS + rotasi secret |
| **2** | Hardening (Warning W1–W10) | 4–5 hari | ✅ Kode sudah jadi & teruji (lihat *Status Fase 2*); tinggal deploy + langkah di [`CHECKLIST-TIM.md`](./CHECKLIST-TIM.md) |
| **3** | Refactor & maintainability (Suggestion S1–S6) | 1–2 minggu | ⏳ Backlog |

### Keputusan bisnis yang sudah ditetapkan

| Topik | Keputusan |
|---|---|
| Kode promo | Boleh berlaku **global** (tidak di-link ke program = berlaku semua program). Jika di-link ke program tertentu, hanya berlaku di program itu. |
| Kuota promo | Dihitung saat pembayaran **lunas**, bukan saat daftar. |
| Reservasi kuota | Pendaftar yang belum bayar menahan 1 slot kuota selama **24 jam** (sama dengan masa berlaku pembayaran Midtrans). |
| Kuota lama (sebelum deploy) | **Dibiarkan apa adanya**. Tidak ada hitung ulang `used_count`. |
| Webhook LMS | LMS dikelola tim yang sama → ganti ke tanda tangan **HMAC-SHA256** di kedua sisi. |
| Hosting | **Shared hosting / cPanel**. |

---

## FASE 0 — Deploy Pembayaran Otomatis (C1) & Kuota Promo (C2)

> Kode sudah selesai di branch ini dan lulus 17 feature test (`tests/Feature/Payment/MidtransPaymentSyncTest.php`). Tugas developer: review, deploy, konfigurasi, uji di sandbox.

### Apa yang berubah

**Masalah lama:** status lunas diubah oleh browser (`POST /pay-success/{id}`) tanpa cek ke Midtrans, sehingga bisa dipalsukan. Pada saat yang sama, sinkronisasi dengan Midtrans sering tidak jalan sehingga admin harus verifikasi manual.

**Akar masalah kenapa Midtrans "tidak sinkron" sebelumnya** (kemungkinan besar gabungan dari ini):
1. Tidak ada endpoint webhook (HTTP Notification) Midtrans sama sekali. Status hanya diubah dari callback JavaScript, yang tidak jalan kalau user menutup tab, bayar lewat VA/QRIS di aplikasi lain, atau koneksi putus.
2. Kredensial Midtrans dibaca dengan `env()` di controller. Setelah `php artisan config:cache`, `env()` mengembalikan `null`, sehingga server key kosong dan `isProduction` jadi `null` (mengarah ke sandbox).
3. Pembayaran VA/transfer selalu memicu `onPending` (bukan `onSuccess`), jadi status tidak pernah ter-update dari browser.

**Solusi baru: 3 jalur sinkronisasi, semuanya mengambil status langsung dari API Midtrans (server-to-server):**

```
                    ┌──────────────────────────────┐
 Webhook Midtrans ─▶│                              │
 (real-time)        │  MidtransPaymentService      │
                    │  ::sync($order)              │
 Browser selesai ──▶│   1. GET status ke API       │──▶ pesan_programs.status
 bayar (cepat)      │      Midtrans                │    (paid_full / paid_dp /
                    │   2. cek nominal = tagihan   │     canceled)
 Cron tiap 10 mnt ─▶│   3. update atomik           │
 (jaring pengaman)  │      (lockForUpdate)         │──▶ Observer: hitung kuota
                    └──────────────────────────────┘    promo/referral 1x
```

| File | Perubahan |
|---|---|
| `app/Services/Payment/MidtransPaymentService.php` | **Baru.** Satu-satunya tempat penentu status bayar. Idempoten, verifikasi signature & nominal. |
| `app/Http/Controllers/Payment/MidtransNotificationController.php` | **Baru.** Endpoint webhook `POST /api/payments/midtrans/notification`. |
| `app/Console/Commands/SyncPendingPayments.php` | **Baru.** `php artisan payments:sync-pending`, dijadwalkan tiap 10 menit. |
| `app/Observers/PesanProgramObserver.php` | **Baru.** Menghitung kuota promo/referral tepat 1x saat lunas (termasuk saat admin ubah status manual). |
| `app/Models/Concerns/ReservesUsageQuota.php` | **Baru.** Logika kuota = lunas + reservasi 24 jam. |
| `database/migrations/2026_12_02_100000_...php` | **Baru.** Kolom `midtrans_status`, `payment_synced_at`, `paid_at`, `code_usage_counted_at` + index. Data lama ditandai "sudah dihitung" agar tidak dobel. |
| `app/Http/Controllers/PageController.php` | `paySuccess` tidak lagi percaya browser, sekarang memicu `sync()`. Promo tidak lagi `incrementUsage()` saat daftar; kode teks wajib cocok dengan ID; dicek per program. |
| `app/Http/Controllers/PesanProgramController.php` | `env()` dihapus; halaman detail admin otomatis sync ke Midtrans. |
| `app/Providers/AppServiceProvider.php` | Konfigurasi Midtrans sekali dari `config/midtrans.php` + daftarkan observer. |
| `config/midtrans.php`, `config/payment.php` | Key baru (`snap_url`, `reconcile_lookback_hours`, `promo_reservation_hours`). |
| `routes/web.php` | `/pay-success/{uuid}` (bukan ID berurutan) + throttle 20/menit. |
| `routes/api.php` | Route webhook Midtrans (throttle 600/menit). |
| 3 view pembayaran | Pakai `config()` bukan `env()`; panggil pay-success dengan UUID; input kode promo punya `name="promo_code"`. |

### TUGAS 0.1 — Review kode & jalankan test lokal
- **Estimasi:** 1–2 jam
- **Langkah:**
  ```bash
  composer install
  composer require --dev doctrine/dbal:^3.8   # lihat TUGAS 1.5
  php artisan test tests/Feature/Payment
  ```
- **Selesai jika:** 17 test lulus; developer paham alur 3 jalur di atas.

### TUGAS 0.2 — Uji end-to-end di Midtrans Sandbox
- **Estimasi:** 2 jam
- **Langkah:**
  1. Deploy ke staging (atau lokal + `ngrok` agar webhook bisa diterima).
  2. Dashboard Midtrans **Sandbox** → *Settings → Payment → Notification URL*:
     `https://<domain-staging>/api/payments/midtrans/notification`
  3. Uji skenario berikut, cek kolom `status`, `midtrans_status`, `paid_at` di tabel `pesan_programs`:

| # | Skenario | Hasil yang diharapkan |
|---|---|---|
| a | Bayar Full via QRIS/GoPay simulator | `paid_full` dalam hitungan detik |
| b | Bayar DP via VA (simulator VA) | Popup ke `onPending`. Setelah bayar di simulator → `paid_dp` via webhook |
| c | Daftar, tutup popup, bayar VA 5 menit kemudian | `paid_*` via webhook |
| d | Matikan Notification URL sementara, bayar | `paid_*` maksimal 10 menit kemudian via cron |
| e | Biarkan VA kadaluarsa | `canceled` |
| f | `curl -X POST /pay-success/<uuid>` sebelum bayar | Status **tetap** `process_*` |
| g | `POST /pay-success/123` (ID angka) | 404 |
| h | Kirim webhook dengan `signature_key` asal | 403, status tidak berubah |
| i | Promo kuota 1: user A daftar (belum bayar), user B coba pakai | B ditolak "Kuota penggunaan kode sudah habis" |
| j | Lanjutan (i): pembayaran A kadaluarsa/cancel | B bisa memakai promo |
| k | Promo global (tidak di-link program) | Bisa dipakai di semua program |
| l | Promo yang di-link ke Program X dipakai di Program Y | Ditolak "tidak berlaku untuk program ini" |
| m | Daftar pakai promo → bayar → cek `promo_codes.used_count` | Naik tepat 1 |

- **Selesai jika:** semua skenario a–m sesuai.

### TUGAS 0.3 — Deploy ke production (cPanel)
- **Estimasi:** 1–2 jam
- **Langkah:**
  1. Backup database.
  2. Pastikan `.env` production berisi:
     ```dotenv
     MIDTRANS_SERVER_KEY=Mid-server-xxxx
     MIDTRANS_CLIENT_KEY=Mid-client-xxxx
     MIDTRANS_IS_PRODUCTION=true
     MIDTRANS_IS_SANITIZED=true
     MIDTRANS_IS_3DS=true
     MIDTRANS_URI=https://app.midtrans.com/snap/snap.js
     # opsional (default sudah sesuai):
     # PROMO_RESERVATION_HOURS=24
     # MIDTRANS_RECONCILE_LOOKBACK_HOURS=72
     ```
  3. Deploy kode, lalu:
     ```bash
     php artisan migrate --force
     php artisan config:cache
     php artisan view:clear
     ```
     > `route:cache` aman dijalankan setelah TUGAS 1.4 (sudah selesai).
  4. **Cron di cPanel** → *Cron Jobs* → tambah (Every Minute):
     ```
     * * * * * cd /home/<user>/<folder-aplikasi> && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
     ```
     (Path PHP bisa berbeda; cek dengan `which php` di Terminal cPanel. Gunakan versi PHP yang sama dengan website.)
  5. Dashboard Midtrans **Production** → *Settings → Payment → Notification URL*:
     `https://<domain>/api/payments/midtrans/notification`
     Klik **Test notification URL**; respons yang benar `200` dengan `"Order not found, ignored"` (order tes tidak ada di database). Di Production kolom ini kini berisi dua alamat (website utama dan LMS, dipisah koma): jangan menimpa; lihat `docs/NOTIFIKASI-MIDTRANS-BERSAMA-LMS.md`.
  6. Jalankan sekali manual untuk menyapu pesanan pending yang tertinggal:
     ```bash
     php artisan payments:sync-pending --hours=168
     ```
- **Selesai jika:**
  - Satu transaksi riil kecil (mis. program webinar murah) berubah `paid_*` otomatis tanpa sentuhan admin.
  - `storage/logs/laravel.log` berisi log `Midtrans notification diproses`.
  - Cron tercatat jalan (cek `payment_synced_at` terisi pada pesanan pending).

### TUGAS 0.4 — Rekonsiliasi pesanan lama yang mungkin dipalsukan
- **Estimasi:** 2–3 jam
- **Latar:** sebelum perbaikan, siapa pun bisa menandai pesanan lunas lewat `pay-success`.
- **Status:** command sudah dibuat: `app/Console/Commands/AuditPaidOrders.php` (`php artisan payments:audit-paid`, cara menjalankan di `CHECKLIST-TIM.md`). Sketsa di bawah hanya gambaran awal.
- **Langkah:** buat command sekali pakai (mode laporan saja, **tidak mengubah data**):
  ```php
  // app/Console/Commands/AuditPaidOrders.php  (signature: payments:audit-paid)
  PesanProgram::whereIn('status', ['paid_full', 'paid_dp'])
      ->whereNotNull('order_id')
      ->chunkById(100, function ($orders) use ($payments) {
          foreach ($orders as $order) {
              $trx = $payments->fetchStatus($order->order_id);
              $ok = $trx && in_array($trx->transaction_status, ['settlement', 'capture']);
              if (! $ok) {
                  $this->line("{$order->id}\t{$order->nama}\t{$order->email}\t" . ($trx->transaction_status ?? 'TIDAK ADA DI MIDTRANS'));
              }
          }
      });
  ```
  Ekspor hasilnya ke CSV untuk tim keuangan.
- **Selesai jika:** daftar pesanan "lunas tanpa pembayaran" diserahkan ke Finance/CEO untuk ditindaklanjuti. Perubahan status dilakukan manual oleh admin setelah dicek.

---

## FASE 1 — Celah Kritis Sisa

### Status Fase 1 (3 Des 2026)

| Tugas | Status | Catatan |
|---|---|---|
| 1.1 IDOR APL-01 | ✅ Kode + test | `PATCH /form-app` tanpa ID, `FormAppRequest`, `updateOrCreate` data pekerjaan. Tidak ada fitur admin-edit data peserta saat ini (`UserDataController` kosong & tidak di-route), jadi `UserDataPolicy` belum dibuat. |
| 1.2 Secret & HMAC LMS | ✅ Kode + test (sisi web utama) | ⏳ Sisi LMS: ikuti [`LMS-WEBHOOK-HMAC.md`](./LMS-WEBHOOK-HMAC.md). ⏳ Rotasi `PESERTA_API_KEY` & `LMS_API_KEY` (manual, di server). |
| 1.3 Upload & storage | ✅ Kode + test (`.htaccess` perlu dicek di hosting nyata: gambar tampil, `.php` → 403) | Semua upload pakai nama dari server (`hashName()`/`store()`). `public/image/.htaccess` ikut Git; `storage/app/public/.htaccess` disalin dari `deploy/storage-htaccess` saat deploy. Bonus: route `DELETE /admin/program/delete-content-image` sebelumnya tertangkap `destroy` resource → dipindah ke atas. |
| 1.4 Namespace LMS | ✅ | `route:list` & `route:cache` jalan. |
| 1.5 Fondasi test & CI | ✅ 69/69 test hijau | `doctrine/dbal` dev, `UserFactory` hash runtime, `.github/workflows/tests.yml`. Test lama yang usang diselaraskan: `RegistrationTest` (role `guest` dibuat di test), `ProgramManagementTest` (nama route `admin.program.*`, jadwal kini dikelola UI terpisah & soft delete). Pint di CI wajib untuk file PHP **baru**; file lama dirapikan di Fase 3 (S4/S5). |

**`.env` production wajib berisi** (hanya `MIDTRANS_SERVER_KEY` yang membuat aplikasi menolak boot jika kosong; sisanya kosong = endpoint terkait 401 + warning log):
```dotenv
MIDTRANS_SERVER_KEY=...
PESERTA_API_KEY=...        # baru, hasil rotasi. Update juga di LMS (header X-API-Key)
APL_API_KEY=               # kosongkan sampai integrasi LSP dinyalakan, lalu isi kunci baru yang sama dengan .env LSP (ikuti docs/DEPLOY.md repo LSP)
LMS_WEBHOOK_SECRET=...     # baru, sama dengan WEB_UTAMA_WEBHOOK_SECRET di LMS
LMS_API_URL=https://<lms>/api/v1
LMS_API_KEY=...            # hasil rotasi
```
Sejak integrasi LSP (Paket 8, 10 Des 2026), kiriman LSP memakai `APL_API_KEY` (lihat [`KONTRAK-APL-WEB-UTAMA.md`](./KONTRAK-APL-WEB-UTAMA.md)); `PESERTA_API_KEY` hanya untuk LMS.

> Isi `.env` **sebelum** `composer install` / `php artisan ...` di production. Jika `MIDTRANS_SERVER_KEY` kosong, semua perintah artisan dan website error `Config midtrans.server_key wajib diisi` (disengaja: pembayaran tidak boleh jalan setengah). `APL_API_KEY` / `PESERTA_API_KEY` / `LMS_WEBHOOK_SECRET` kosong **tidak** mematikan website: `APL_API_KEY` kosong membuat `/api/peserta/*` (kiriman LSP) menjawab 401, `PESERTA_API_KEY` kosong membuat endpoint LMS berkunci menjawab 401, `LMS_WEBHOOK_SECRET` kosong membuat webhook LMS ditolak, dan `laravel.log` memuat warning *belum dikonfigurasi* yang menyebut nama variabelnya.

### TUGAS 1.1 — C3: IDOR pada form APL-01 (`PATCH /form-app/{userData}`)
- **Prioritas:** 🔴 Critical · **Estimasi:** 2–3 jam
- **File:** `routes/web.php:125`, `app/Http/Controllers/GuestController.php:78-112`, `app/Policies/UserDataPolicy.php` (baru)
- **Masalah:** user login mana pun bisa menimpa NIK/alamat user lain dengan mengganti ID di URL.
- **Rekomendasi (dipilih):** hilangkan ID dari URL. Data selalu diambil dari user yang login, sehingga tidak ada lagi yang bisa dimanipulasi.
  ```php
  // routes/web.php
  Route::patch('/form-app', [GuestController::class, 'formAppUpdate'])->name('form.app.update');

  // GuestController
  public function formAppUpdate(UpdateFormAppRequest $request)
  {
      $userId = $request->user()->id;

      UserData::where('user_id', $userId)->firstOrFail()
          ->update($request->validated('pribadi'));

      DataPekerjaan::updateOrCreate(
          ['user_id' => $userId],
          $request->validated('pekerjaan') ?? []
      );

      return redirect('dashboard')->with('success', 'Data Anda berhasil di update');
  }
  ```
  Ubah `action` form di `resources/views/guest/form_app_edit.blade.php` ke `route('form.app.update')` tanpa parameter.
  Untuk admin yang perlu mengedit data peserta, buat route admin terpisah + `UserDataPolicy`.
- **Selesai jika:**
  - Feature test: user A `PATCH` → hanya data A yang berubah; data B tidak tersentuh.
  - Tidak ada lagi route publik/user yang menerima `{userData}` ID.
  - Bonus: bug `$dataPekerjaan` null (W9) ikut beres karena `updateOrCreate`.

### TUGAS 1.2 — C4: Secret API & webhook LMS (HMAC)
- **Prioritas:** 🔴 Critical · **Estimasi:** 1 hari (2 sisi: web utama + LMS)
- **File:** `config/app.php:29`, `config/services.php`, `app/Http/Middleware/ValidateApiKey.php`, `app/Http/Controllers/API/LmsWebhookController.php`, `app/Services/LmsService.php`, `app/Http/Controllers/ProgramController.php:316-317`, **dan kode pengirim webhook di aplikasi LMS**
- **Langkah:**
  1. Pindahkan semua secret ke `config/services.php`, **tanpa nilai default**:
     ```php
     'apl' => ['api_key' => env('PESERTA_API_KEY')],
     'lms' => [
         'url'            => env('LMS_API_URL'),
         'api_key'        => env('LMS_API_KEY'),
         'webhook_secret' => env('LMS_WEBHOOK_SECRET'),
     ],
     ```
     Hapus `'peserta_api_key' => env('PESERTA_API_KEY', 'apl_secret_key_default')` dari `config/app.php`.
  2. `ValidateApiKey`: tolak jika config kosong, bandingkan dengan `hash_equals`.
     ```php
     $valid = (string) config('services.apl.api_key');
     $given = (string) $request->header('X-API-Key');
     if ($valid === '' || ! hash_equals($valid, $given)) {
         return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
     }
     ```
  3. **Webhook LMS → HMAC-SHA256** (kedua sisi di-deploy bersamaan):
     - **Sisi LMS (pengirim):**
       ```php
       $body = json_encode($payload);
       Http::withHeaders([
           'X-LMS-Signature' => hash_hmac('sha256', $body, config('services.web_utama.webhook_secret')),
           'X-LMS-Timestamp' => (string) time(),
       ])->withBody($body, 'application/json')->post($url);
       ```
     - **Sisi web utama (penerima)**, `LmsWebhookController::handleCourseUpdate`:
       ```php
       $secret    = (string) config('services.lms.webhook_secret');
       $timestamp = (int) $request->header('X-LMS-Timestamp');
       $expected  = hash_hmac('sha256', $request->getContent(), $secret);

       if ($secret === ''
           || abs(time() - $timestamp) > 300                       // tolak replay > 5 menit
           || ! hash_equals($expected, (string) $request->header('X-LMS-Signature'))) {
           Log::warning('LMS webhook ditolak', ['ip' => $request->ip()]); // JANGAN log secret
           abort(401);
       }
       ```
       Agar timestamp ikut terlindungi, tanda tangani `"{$timestamp}.{$body}"` di kedua sisi.
  4. Ganti semua `env('LMS_*')` di `LmsService` dan `ProgramController` menjadi `config('services.lms.*')`.
  5. Generate secret baru (`php -r "echo bin2hex(random_bytes(32));"`), simpan di `.env` kedua aplikasi. **Rotasi** `PESERTA_API_KEY` dan `LMS_API_KEY` yang lama, karena nilai default-nya sempat ada di repository.
  6. Fail-fast di production, di `AppServiceProvider::boot()`, **hanya untuk `midtrans.server_key`** (keputusan review PR #1: secret integrasi yang kosong cukup membuat endpoint-nya 401 + warning log, jangan mematikan seluruh website):
     ```php
     if ($this->app->isProduction()) {
         foreach (['midtrans.server_key'] as $key) {
             throw_if(blank(config($key)), \RuntimeException::class, "Config {$key} wajib diisi");
         }
     }
     ```
- **Selesai jika:**
  - `grep -rn "env(" app resources routes` → kosong.
  - Webhook LMS tanpa/salah signature → 401; dengan signature benar → diproses.
  - Feature test untuk kedua kasus.
  - Secret lama sudah dirotasi.

### TUGAS 1.3 — C5: Upload gambar program (potensi RCE) + proteksi folder storage
- **Prioritas:** 🔴 Critical · **Estimasi:** 2–3 jam
- **File:** `app/Http/Controllers/ProgramImageController.php`, `public/storage/.htaccess` (baru, lihat catatan), `storage/app/public/.htaccess` (baru)
- **Langkah:**
  1. Validasi pakai rule Laravel + nama file dari server:
     ```php
     $request->validate([
         'content_images'   => 'required',
         'content_images.*' => 'image|mimes:jpg,jpeg,png,webp,gif|max:5120|dimensions:max_width=4000,max_height=4000',
     ]);
     $file = \Illuminate\Support\Arr::wrap($request->file('content_images'))[0];
     $path = $file->store('program-content', 'public'); // nama acak + ekstensi dari MIME
     return response($path, 200)->header('Content-Type', 'text/plain');
     ```
  2. Batasi endpoint `delete` hanya ke folder `program-content/`:
     ```php
     $path = ltrim((string) $request->getContent(), '/');
     abort_unless(Str::startsWith($path, 'program-content/') && ! Str::contains($path, '..'), 422);
     ```
  3. Jangan kirim `$e->getMessage()` ke response (bocor info server). Log saja.
  4. **Shared hosting cPanel:** matikan eksekusi PHP di folder upload. Buat file `storage/app/public/.htaccess` (folder ini yang di-symlink ke `public/storage`):
     ```apache
     # Blokir eksekusi script di folder upload
     <FilesMatch "\.(php[0-9]?|phtml|phar|pl|py|cgi|sh)$">
         Require all denied
     </FilesMatch>
     <IfModule mod_mime.c>
         RemoveHandler .php .phtml .phar
         RemoveType .php .phtml .phar
     </IfModule>
     ```
     > Jangan menambah `Options ...` atau `php_flag ...`: banyak shared hosting menolak direktif itu di `.htaccess` dan seluruh folder jadi error 500 (gambar hilang). `-Indexes` sudah diwarisi dari `public/.htaccess`. Isi final ada di `deploy/storage-htaccess`.
     Karena `storage/` ada di `.gitignore`, file ini **tidak ikut di Git**. Simpan template-nya di `deploy/storage-htaccess` dan salin saat deploy (masukkan ke checklist deploy).
  5. Terapkan pola yang sama di semua upload lain yang masih memakai `getClientOriginalName()`/`getClientOriginalExtension()`:
     ```bash
     grep -rn "getClientOriginal" app/
     ```
- **Selesai jika:**
  - Upload file `shell.php` berisi header GIF → ditolak atau tersimpan dengan ekstensi `.gif`.
  - Akses `https://<domain>/storage/test.php` (file uji) → 403.
  - `grep -rn "getClientOriginalExtension" app/` → kosong.

### TUGAS 1.4 — 🆕 Bug namespace `LmsWebhookController` (webhook LMS error 500 di Linux)
- **Prioritas:** 🔴 Critical · **Estimasi:** 30 menit
- **Temuan baru** saat pengujian: file ada di `app/Http/Controllers/API/` tetapi namespace & route memakai `Api`. Di Windows/macOS jalan; di server Linux (case-sensitive) class **tidak ditemukan**. Akibatnya:
  - `php artisan route:list` dan `route:cache` gagal (`Class "App\Http\Controllers\Api\LmsWebhookController" does not exist`).
  - Webhook LMS (`/api/webhooks/lms/course-update`) kemungkinan besar error 500 di production.
- **Langkah:**
  ```php
  // app/Http/Controllers/API/LmsWebhookController.php
  namespace App\Http\Controllers\API;   // sebelumnya: ...\Api

  // routes/api.php
  Route::post('/webhooks/lms/course-update', [\App\Http\Controllers\API\LmsWebhookController::class, 'handleCourseUpdate']);
  ```
  Lalu `composer dump-autoload`.
- **Selesai jika:** `php artisan route:list` jalan tanpa error, `php artisan route:cache` berhasil di production.

### TUGAS 1.5 — Perbaiki fondasi test agar CI bisa jalan
- **Prioritas:** 🟠 · **Estimasi:** 2–3 jam
- **Masalah:**
  1. Migrasi lama butuh `doctrine/dbal` untuk mengubah kolom di SQLite (DB test). Tanpa itu, **semua** test yang memakai database gagal.
  2. `database/factories/UserFactory.php:24` memakai hash bcrypt cost-10 yang di-hardcode, sedangkan `phpunit.xml` memakai `BCRYPT_ROUNDS=4`. Akibatnya 22 test bawaan (Auth, Profile, ProgramManagement) gagal dengan `Could not verify the hashed value's configuration`.
- **Langkah:**
  ```bash
  composer require --dev doctrine/dbal:^3.8
  ```
  ```php
  // UserFactory
  'password' => static::$password ??= Hash::make('password'),
  ```
  Tambahkan GitHub Actions (`.github/workflows/tests.yml`): `composer install` → `php artisan test` → `./vendor/bin/pint --test`.
- **Selesai jika:** `php artisan test` hijau seluruhnya; CI berjalan di setiap push/PR.

---

## FASE 2 — Hardening (Warning)

Detail masalah & contoh kode Before/After ada di laporan audit, bagian W1–W10.

### Status Fase 2 (3 Des 2026)

Dikerjakan 6 kelompok paralel, tiap kelompok direview 2 reviewer independen (regresi vs keamanan/DoD) lalu diperbaiki. Hasil gabungan: **272 test lulus**, `route:cache`/`config:cache` aman, tidak ada `env()` di luar `config/`, tidak ada `dd()`/`getClientOriginal`.
**Semua langkah manual untuk tim (Fase 0+1+2, urut deploy) ada di [`CHECKLIST-TIM.md`](./CHECKLIST-TIM.md).**

| Tugas | Status | Catatan penting |
|---|---|---|
| 2.1 Rate limit | ✅ | Form publik 60/menit & 500/jam per IP (awalnya 5/menit & 60/jam; dinaikkan karena peserta seminar/WiFi venue dan kantor klien berbagi satu IP, review PR #2). Pesan 429 kini berbahasa Indonesia, promo 10/menit, sertifikat 30/menit. Validasi kode: tidak ditemukan → generik "Kode tidak valid"; ditemukan → alasan spesifik (kuota penuh/kedaluwarsa/tidak berlaku untuk program/tidak aktif), tetap di bawah throttle 10/menit (review PR #2). **Wajib tentukan `TRUSTED_PROXIES`** (lihat bagian *Syarat Deploy: Reverse Proxy*), dan `CACHE_DRIVER` bukan `array`. |
| 2.2 Otorisasi | ✅ | Route `/programs/{id}/edit` & `/cek-imagick` dihapus (404). Grup alumni `role:alumni` (admin biasa kini 403 di `/alumni/*`). `UserPolicy` + `authorize` di `UserController` store/edit/update/destroy. |
| 2.3 Sanitasi HTML | ✅ | `mews/purifier`, sanitasi saat simpan (Program, Article, Portofolio, Surat). Data lama baru bersih setelah `php artisan content:sanitize --force`. Partner.content tidak ikut (bukan WYSIWYG) — lihat risiko di checklist. |
| 2.4 Pencarian sertifikat | ✅ | Wajib nomor sertifikat (exact) atau NIK, hanya `published`. Kolom pencarian "Nama Peserta" dihapus dari form. **Migrasi `2026_12_03_100000_publish_legacy_issued_e_sertifs`** memulihkan sertifikat lama yang ikut berstatus `draft` saat kolom `status` ditambahkan (hanya yang sudah punya nomor + UUID + tanggal terbit; draft sungguhan tidak tersentuh). |
| 2.5 Upload berkas | ✅ | `type` whitelist (cocok dengan kenyataan), nama file acak, `firstOrNew` per type, file lama dihapus setelah file baru aman tersimpan. View `bukti_persyaratan_edit` ikut diperbaiki (indeks posisi → per type). |
| 2.6 DataTables | ✅ | 8 endpoint server-side. Ukur 50.000 baris: halaman admin 17,7 dtk & ±1,6 GB → ~0,06 dtk. **Browser perlu `serverSide: true`** (ditambahkan di 4 view). Belum diuji di MySQL — uji di staging. |
| 2.7 Sisa `env()` | ✅ | Sudah bersih sejak Fase 1; `config:cache` terverifikasi. |
| 2.8 Socialite | ✅ | Hanya `google` (tombol GitHub dihapus), state OAuth aktif, tidak ada auto-link ke akun admin, pre-hijacking ditutup (akun lokal belum-terverifikasi yang di-link: password lokal dicabut; pemilik diberi pemberitahuan setelah login Google dan arahan di halaman login; Lupa Password teruji untuk akun ber-password null). |
| 2.9 Bug kecil | ✅ | `articleSlug`→404, schema sertifikasi per id, `dd()` dibuang, method mati dihapus, `status` & tanggal export divalidasi, redirect destroy valid. |
| 2.10 Mass assignment | ✅ | `$fillable` eksplisit di 5 model. **Kolom sensitif kini diabaikan diam-diam di production** bila ditulis lewat `create()/update()` — kode di luar repo (seeder, tinker, job) harus pakai `forceFill()`. Guard otomatis aktif di test. |

**Ditemukan reviewer & sudah diperbaiki (jangan sampai hilang saat refactor):**
- DataTables: blacklist yajra bawaan tertimpa → hash `password` bisa ditebak lewat parameter pencarian. Sekarang pakai `->whitelist([...])` (UserController, DataSertifikasiController).
- `fb_messages.no_tlp` dirender mentah di atribut `href` → stored XSS dari form publik `/meta/sukses`. Sekarang dinormalkan jadi angka + validasi regex di `metaStore`.
- Socialite pre-hijacking (lihat 2.8).
- `daftarSertifikasi`: input array → 500.

**Bug lama yang ditemukan, sudah diperbaiki (diperiksa ke kode `main` pada 25 Des 2026):**
- `PesanProgramController@updateStatus` tidak ada padahal dipanggil JS: route `pesan-program/update-status` dan handler `.updateStatusBtn` di `pesan_program/index` dan `webinar_index` dihapus bersama karena kode mati (commit `d790a38`). Status pesanan diubah lewat form edit (`PesanProgramController::update`).
- `/admin/getDataSertifikasi`: typo nama method diperbaiki di `d790a38`, lalu route yang tidak dipakai (`data-sertifikasi.data`) dihapus di `5cbbe06` dan methodnya di `d022d2a`. `tests/Feature/Admin/TombolEditDraftSertifikatDanKodeMatiTest.php` memastikan method itu tidak ada.
- `FbAdsController::update`: `$fileName` sudah diberi nilai awal `$fbAd->image` sebelum pemeriksaan gambar baru, jadi tidak lagi tak terdefinisi (`app/Http/Controllers/FbAdsController.php`, awal method `update`). Baris itu sudah ada sejak commit awal repo ini, jadi laporan lama tidak terbukti di `main`. Diperiksa dengan membaca kode; tidak ada test untuk mengubah iklan tanpa gambar baru. Pola `file_exists` lalu `unlink` untuk gambar lama masih ada di method itu dan tidak seaman `destroy()` (yang memakai `basename()` dan `is_file()`); berisiko hanya bila kolom `image` berisi string kosong. Kolomnya wajib saat tambah, tetapi data dari seeder atau impor belum diperiksa.

**Bug lama yang ditemukan, belum diperbaiki (butuh keputusan, tidak ditebak):**
- `GET /sertifikat/validasi/{uuid}` tidak memfilter `published` (risiko kecil: UUID acak).
- Registrasi lokal tidak memverifikasi email (akar masalah pre-hijacking).

| ID | Tugas | File utama | Estimasi | Selesai jika |
|---|---|---|---|---|
| 2.1 | **W2 Rate limit** form publik: `pesan-program/store`, `meta/sukses`, `api/promo-code/validate`, `sertifikat/search`. Samakan pesan error promo ("Kode tidak valid"). | `routes/web.php`, `RouteServiceProvider` | 2 jam | Request ke-6/menit dari IP sama → 429 |
| 2.2 | **W3 Otorisasi**: hapus route `/programs/{program}/edit` (non-admin); tambah `role:alumni` di grup alumni; `UserPolicy` (admin tidak bisa hapus super-admin/diri sendiri); hapus `/cek-imagick`. | `routes/web.php`, `UserController`, `app/Policies` | 3 jam | Feature test 403 untuk tiap kasus |
| 2.3 | **W1 Sanitasi HTML** konten WYSIWYG (program, artikel, portofolio, surat) dengan `mews/purifier` saat simpan + command sekali jalan untuk membersihkan data lama. | Model terkait, `config/purifier.php` | 1 hari | `<script>` di konten tersimpan sebagai teks/terhapus; tampilan konten lama tidak rusak |
| 2.4 | **W4 Pencarian sertifikat publik**: wajib nomor sertifikat (exact) atau NIK; hanya `status = published`. | `SertifikatService::searchSertifikat` | 2 jam | `?search=1` tanpa parameter → kosong; draft tidak muncul |
| 2.5 | **W5 Upload berkas persyaratan**: `type` whitelist (`ijazah,sk_kerja,ktp,foto,cv`), nama file acak, `firstOrNew` per type. | `GuestController:162-235` | 3 jam | Type di luar daftar → 422; file lama terhapus dengan benar |
| 2.6 | **W6 DataTables** server-side: ganti `->get()` + `datatables()->of()` menjadi `datatables()->eloquent($query)` di 9 controller. | Lihat daftar di audit W6 | 1 hari | Halaman admin tetap < 1 detik dengan 50 rb baris data dummy |
| 2.7 | **W7 Sisa `env()`** di luar config (LMS, `APP_NAME`, `APP_URL` di view). | `header.blade.php:7`, `enrollment/index.blade.php:66`, `LmsService` | 1 jam | `grep -rn "env(" app resources routes` kosong; `config:cache` aman |
| 2.8 | **W8 Socialite**: whitelist provider `google`, hapus `stateless()`, jangan tempel role `guest` ke akun lama, jangan tampilkan pesan exception. | `SocialiteController` | 2 jam | Login Google tetap jalan; `/auth/xyz` → 404 |
| 2.9 | **W9 Bug kecil**: `articleSlug` null → `firstOrFail`; `Schema::findOrFail()->first()`; `dd()` di `FbMessageController::show`; method mati `PageController::edit/update`; `route('home')` tidak ada; validasi `status` & tanggal export. | Lihat tabel W9 di audit | 3 jam | Tidak ada 500 untuk slug salah; `grep -rn "dd(" app` kosong |
| 2.10 | **W10 Mass assignment**: ganti `$guarded = ['id']` jadi `$fillable` eksplisit di `PesanProgram`, `DataSertifikasi`, `FbMessage`, `Notification`; `SocialAccount` `$guarded = []`. Kolom sensitif (status, harga, cashback) di-set via `forceFill`. | `app/Models/*` | 2 jam | Test pendaftaran & pembayaran tetap hijau |

---

## FASE 3 — Refactor & Maintainability (Backlog)

| ID | Tugas | Estimasi | Manfaat |
|---|---|---|---|
| 3.1 | **S1 Pecah fat controller**: `PageController` → `CatalogController`, `ArticlePageController`, `CheckoutController` (+ `Route::view` untuk halaman statis). Logika harga/fee/promo → `PricingService`; pembuatan pesanan → `Actions/Checkout/CreateRegistration`; validasi → `StoreRegistrationRequest`. | 3 hari | Developer baru cepat paham; logika harga bisa di-test |
| 3.2 | **S2 Raw PHP di Blade** → accessor/cast model (`kurikulum` → cast `array`, `nearest_schedule`, `tipe_pelaksanaan_info`) + Blade component `<x-meta-pixel>` + View Composer sidebar admin. | 1 hari | View bersih, logika bisa di-test |
| 3.3 | **S3 N+1**: perbaiki accessor `Program::getStartDateAttribute`; aktifkan `Model::preventLazyLoading(! app()->isProduction())`. | 2 jam | N+1 ketahuan sejak development |
| 3.4 | **S4 Rapikan routes**: satu grup `prefix('admin')->name('admin.')`, hapus resource `pesan-program` ganda (baris 170 & 196), seragamkan nama route, hapus import & komentar mati. Setelah itu aktifkan `php artisan route:cache` di deploy. | 1 hari | Route lebih cepat & mudah dibaca |
| 3.5 | **S5 Kebersihan repo**: hapus `check_roles.php`, `htaccess` (duplikat rusak), `database/seeders/list_tables.php`, file `*-backup.css`; tulis `README.md` (setup, env wajib, deploy cPanel, URL webhook); buat `.env.example`. | 3 jam | Onboarding developer & vendor lebih cepat |
| 3.6 | **S6 Test bisnis kritis**: pendaftaran end-to-end (mock Snap), IDOR, policy, promo global vs per-program. Target coverage alur Checkout ≥ 80%. | 2 hari | Perubahan berikutnya tidak merusak alur uang |
| 3.7 | **Skalabilitas** (lihat audit bagian 4): Redis untuk cache/session/queue, PDF & enrol LMS via queue, index database, upload ke object storage, evaluasi pindah dari shared hosting ke VPS/managed. | Bertahap | Siap trafik 10x |

---

## Checklist Deploy (dipakai setiap rilis)

```bash
# 1. Backup DB
# 2. Upload kode / git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan view:cache
php artisan route:cache        # aman sejak TUGAS 1.4
# 3. cp deploy/storage-htaccess storage/app/public/.htaccess
#    Cek: gambar di /storage/... & /image/... tetap tampil; file uji .php di folder itu -> 403
# 4. Pastikan cron cPanel "schedule:run" aktif
# 5. Smoke test: daftar program murah -> bayar -> status otomatis lunas
```

## Syarat Deploy: Reverse Proxy & Rate Limit (Fase 2.1)

Semua rate limit (`public-form`, `promo-check`, `sertifikat-search`, login) memakai `$request->ip()` sebagai kunci. Jika produksi berada di belakang reverse proxy (Cloudflare, load balancer, nginx di host lain), IP yang terlihat aplikasi adalah IP proxy, sehingga **semua pengunjung berbagi satu counter** dan pendaftaran sah bisa kena 429.

Sebelum rilis, tim **wajib memastikan topologi produksi**:

- **Tanpa proxy** (cPanel diakses langsung): jangan isi apa pun. `TRUSTED_PROXIES` kosong = header `X-Forwarded-For` dari klien diabaikan.
- **Di belakang proxy**: isi `.env` dengan IP/CIDR proxy yang dipercaya, dipisah koma, mis. `TRUSTED_PROXIES=173.245.48.0/20,103.21.244.0/22` (daftar resmi Cloudflare: https://www.cloudflare.com/ips/). Jangan pakai `*` kecuali proxy dijamin menimpa `X-Forwarded-For`, karena penyerang bisa memalsukan header untuk menghindari limit.
- Setelah deploy, cek dari dua jaringan berbeda bahwa limit dihitung per pengunjung (bukan satu counter global). Test: `tests/Feature/Security/TrustedProxiesTest.php`.

## Aturan Kerja untuk Developer

1. Satu tugas = satu branch = satu Pull Request, dengan judul diawali ID tugas (mis. `[1.1] Fix IDOR form APL-01`).
2. Setiap PR yang menyentuh pembayaran, promo, atau otorisasi **wajib** menyertakan feature test.
3. Dilarang memakai `env()` di luar folder `config/`.
4. Dilarang mengubah status pembayaran selain lewat `MidtransPaymentService` (atau admin secara manual, yang tetap tercatat oleh observer).
5. Secret tidak boleh punya nilai default di kode dan tidak boleh ditulis ke log.
