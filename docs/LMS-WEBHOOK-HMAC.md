# Webhook LMS → Web Utama: Tanda Tangan HMAC-SHA256

**Terkait:** TUGAS 1.2 di [`TUGAS-DEVELOPER.md`](./TUGAS-DEVELOPER.md)

Mulai rilis Fase 1, endpoint `POST /api/webhooks/lms/course-update` di web utama **hanya** menerima request yang ditandatangani HMAC-SHA256. Skema lama (secret mentah dikirim di header `X-LMS-Signature`) **otomatis ditolak 401**.

> ⚠️ Sisi LMS dan web utama harus di-deploy **bersamaan**. Kalau web utama naik duluan, sinkron kursus dari LMS berhenti (401) sampai LMS ikut diperbarui.

## Kontrak

| Header | Isi |
|---|---|
| `Content-Type` | `application/json` |
| `X-LMS-Timestamp` | Unix time (detik) saat request dibuat, mis. `1764720000` |
| `X-LMS-Signature` | `hex( HMAC-SHA256( "{timestamp}.{raw_body}", LMS_WEBHOOK_SECRET ) )` |

- `raw_body` = string JSON **persis** yang dikirim (jangan di-encode ulang setelah ditandatangani).
- Request ditolak jika selisih `X-LMS-Timestamp` dengan jam server web utama > 300 detik (anti-replay). Pastikan jam server LMS sinkron (NTP).
- **Satu signature hanya berlaku sekali.** Web utama mengingat signature yang sudah diterima (cache, selama 2× toleransi) dan menjawab `401` bila request yang sama persis dikirim ulang. Tanda "sudah dipakai" **dilepas lagi bila pemrosesan gagal** (error 500, DB timeout, atau respons ≥ 400), jadi retry atas request yang gagal dengan payload/header yang sama tetap diterima. Yang ditolak (`401`) hanya pengiriman ulang request yang **sudah sukses** diproses. Praktik terbaik tetap: buat `X-LMS-Timestamp` dan `X-LMS-Signature` baru untuk tiap pengiriman (panggil ulang `sendCourseWebhook()`), supaya retry yang tertunda lama tidak melewati batas toleransi 300 detik.
- Jika `LMS_WEBHOOK_SECRET` di web utama kosong, semua request ditolak `401` dan `storage/logs/laravel.log` mencatat warning *LMS_WEBHOOK_SECRET belum dikonfigurasi* (website lain tetap jalan).
- Body tidak berubah: `{"event": "course.created|course.updated|course.deleted", "course": {...}}`.

## Kode pengirim (aplikasi LMS, Laravel)

```php
// config/services.php (aplikasi LMS)
'web_utama' => [
    'webhook_url'    => env('WEB_UTAMA_WEBHOOK_URL'), // https://<domain-web-utama>/api/webhooks/lms/course-update
    'webhook_secret' => env('WEB_UTAMA_WEBHOOK_SECRET'), // SAMA dengan LMS_WEBHOOK_SECRET di web utama
],
```

```php
use Illuminate\Support\Facades\Http;

function sendCourseWebhook(string $event, array $course): void
{
    $body      = json_encode(['event' => $event, 'course' => $course]);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, config('services.web_utama.webhook_secret'));

    Http::timeout(10)
        ->withHeaders([
            'X-LMS-Timestamp' => $timestamp,
            'X-LMS-Signature' => $signature,
            'Accept'          => 'application/json',
        ])
        ->withBody($body, 'application/json')
        ->post(config('services.web_utama.webhook_url'))
        ->throw();
}
```

## Setup secret

1. Generate sekali:
   ```bash
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   ```
2. Simpan nilai yang **sama** di:
   - `.env` web utama → `LMS_WEBHOOK_SECRET=...`
   - `.env` LMS → `WEB_UTAMA_WEBHOOK_SECRET=...`
3. `php artisan config:cache` di kedua aplikasi.

## Uji cepat dari terminal

```bash
SECRET='isi-secret'
BODY='{"event":"course.updated","course":{"id":1,"price":100000,"status":"published"}}'
TS=$(date +%s)
SIG=$(printf '%s' "$TS.$BODY" | openssl dgst -sha256 -hmac "$SECRET" | awk '{print $NF}')
curl -i -X POST "https://<domain>/api/webhooks/lms/course-update" \
  -H "Content-Type: application/json" -H "X-LMS-Timestamp: $TS" -H "X-LMS-Signature: $SIG" \
  --data "$BODY"
```

Hasil: `200`. Ubah satu huruf di `SIG` → `401`. Jalankan `curl` yang **sama persis** kedua kalinya → `401` (replay); untuk mengulang, hitung ulang `TS` dan `SIG`.
