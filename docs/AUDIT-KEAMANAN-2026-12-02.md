# Laporan Audit Kode — web-trilogika-utama

**Tanggal:** 2 Desember 2026
**Commit:** `d390cf3` (branch default)
**Stack:** Laravel 10, Blade, Spatie Permission, Midtrans Snap, Yajra DataTables, DomPDF/mPDF
**Cakupan:** `app/`, `routes/`, `config/`, `resources/views/`, `database/` (~49 rb baris, tanpa vendor/aset)

> **Update 3 Des 2026:** C1 (pembayaran otomatis via webhook + sinkronisasi API Midtrans) dan C2 (kuota promo dihitung saat lunas, reservasi 24 jam) **sudah diperbaiki** di branch `claude/epic-volta-mwvc1q`. Catatan C2: kode promo **global** (tidak di-link ke program) tetap berlaku untuk semua program sesuai aturan bisnis; pembatasan per program hanya berlaku untuk kode yang di-link ke program tertentu. Rencana kerja lengkap ada di [`TUGAS-DEVELOPER.md`](./TUGAS-DEVELOPER.md).

---

## 1. Ringkasan Eksekutif

**Skor saat ini: 4/10**

Fondasinya sudah benar: Laravel 10, route admin dibungkus `role:admin|super-admin`, model banyak memakai `$fillable`, validasi request ada di sebagian besar endpoint, dan sebagian query sudah eager loading. Struktur folder standar Laravel, ada Service class (`SertifikatService`, `SuratService`, `LmsService`).

Tapi ada **celah yang langsung berdampak ke uang dan data peserta**:

1. **Status pembayaran bisa dipalsukan** dari browser — siapa pun bisa mengubah pesanan jadi `paid_full` tanpa membayar. Tidak ada webhook Midtrans yang memverifikasi pembayaran.
2. **Kode promo bisa dipakai lintas program dan ditebak berdasarkan ID**, jadi diskon 100% bisa dipakai di program yang bukan targetnya.
3. **IDOR**: user login bisa menimpa data pribadi (NIK, alamat) milik user lain.
4. **Secret default di-hardcode** (`apl_secret_key_default`, `default-webhook-secret`). Kalau `.env` lupa diisi, API dan webhook bisa dibuka siapa saja.

Dari sisi maintainability: controller gemuk (PageController 697 baris), konfigurasi Midtrans diduplikasi di 2 controller lewat `env()`, DataTables memuat seluruh tabel ke memori, ada `dd()` di kode produksi, dan cakupan test hampir nol untuk alur bisnis kritis (pendaftaran → bayar → sertifikat).

| Area | Skor | Catatan |
|---|---|---|
| Keamanan | 3/10 | Bypass pembayaran, IDOR, promo abuse, secret default |
| Performa | 5/10 | DataTables mode collection, accessor lazy-load, tanpa cache |
| Arsitektur | 4/10 | Fat controller, logika bisnis di controller, duplikasi |
| Routing & Config | 5/10 | Route ganda, `env()` di luar config, route debug publik |
| Testing | 2/10 | Hanya test bawaan Breeze + 1 feature test |

---

## 2. Temuan per Tingkat Keparahan

### 🔴 CRITICAL

#### C1. Bypass pembayaran — endpoint publik `pay-success` mengubah status jadi LUNAS tanpa verifikasi

- **File:** `routes/web.php:91`, `app/Http/Controllers/PageController.php:500-534` (`paySuccess`)
- **Dipanggil dari:** `resources/views/guest/payment.blade.php:324`, `pay_program.blade.php:460`, `guest/form_daftar_program.blade.php:698`

**Masalah:** Route `POST /pay-success/{pesanProgram}` publik (tanpa auth), memakai **ID integer berurutan**, dan langsung set status `paid_full`/`paid_dp` **tanpa cek ke Midtrans**. CSRF tidak melindungi di sini karena penyerang cukup membuka halaman mana saja untuk dapat token. Siapa pun bisa:
1. Daftar program → dapat `pesan_program_id` di response JSON (`PageController.php:474`).
2. `POST /pay-success/{id}` → status jadi lunas → masuk alur alumni/sertifikat/LMS.
3. Bahkan mengubah status pesanan **orang lain** (ID bisa dienumerasi). Pesanan `canceled` pun jadi `paid_dp` karena ada `else`.

Selain itu **tidak ada handler notifikasi (webhook) Midtrans** sama sekali, jadi status pembayaran sepenuhnya bergantung pada callback JavaScript di browser.

**Before:**
```php
// routes/web.php
Route::post('/pay-success/{pesanProgram}', [PageController::class, 'paySuccess'])->name('pay.success');

// PageController
public function paySuccess(PesanProgram $pesanProgram)
{
    if ($pesanProgram->status == 'process_full') {
        $pesanProgram->update(['status' => 'paid_full']);
    } else {
        $pesanProgram->update(['status' => 'paid_dp']);
    }
}
```

**After:** status hanya diubah oleh webhook Midtrans yang terverifikasi signature-nya. Callback browser cukup menampilkan halaman "menunggu konfirmasi".
```php
// routes/api.php  (tanpa CSRF, tanpa session)
Route::post('/payments/midtrans/notification', MidtransNotificationController::class)
    ->middleware('throttle:120,1')
    ->name('midtrans.notification');

// app/Http/Controllers/Payment/MidtransNotificationController.php
class MidtransNotificationController extends Controller
{
    public function __invoke(Request $request, PaymentService $payments)
    {
        $p = $request->validate([
            'order_id'           => 'required|string',
            'status_code'        => 'required|string',
            'gross_amount'       => 'required|string',
            'signature_key'      => 'required|string',
            'transaction_status' => 'required|string',
            'fraud_status'       => 'nullable|string',
        ]);

        $expected = hash('sha512',
            $p['order_id'].$p['status_code'].$p['gross_amount'].config('midtrans.server_key'));

        abort_unless(hash_equals($expected, $p['signature_key']), 403);

        // Jangan percaya payload: ambil status langsung dari API Midtrans
        $payments->syncFromMidtrans($p['order_id']);

        return response()->json(['ok' => true]);
    }
}

// app/Services/PaymentService.php
public function syncFromMidtrans(string $orderId): void
{
    $trx   = \Midtrans\Transaction::status($orderId);
    $order = PesanProgram::where('order_id', $orderId)->lockForUpdate()->firstOrFail();

    $paid = in_array($trx->transaction_status, ['settlement', 'capture'])
        && ($trx->fraud_status ?? 'accept') === 'accept'
        && (int) $trx->gross_amount === (int) ($order->harga + $order->admin_fee);

    DB::transaction(function () use ($order, $paid, $trx) {
        if ($paid && in_array($order->status, ['process_full', 'process_dp'])) {
            $order->update(['status' => $order->status === 'process_full' ? 'paid_full' : 'paid_dp']);
            // Pemakaian promo baru dihitung saat lunas (lihat C2)
            $order->promoCode?->incrementUsage();
            $order->referralCode?->incrementUsage();
        } elseif (in_array($trx->transaction_status, ['expire', 'cancel', 'deny'])) {
            $order->update(['status' => 'canceled']);
        }
    });
}
```
Lalu **hapus** route `pay.success` dan panggilan `fetch()` ke route itu di 3 view. Set *Payment Notification URL* di dashboard Midtrans ke `https://domain/api/payments/midtrans/notification`.

---

#### C2. Kode promo bisa dipakai lintas program dan ditebak berdasarkan ID

- **File:** `app/Http/Controllers/PageController.php:376-397` (`pesanProgramStore`)

**Masalah:**
- Server menerima `promo_code_id` / `referral_code_id` (ID integer) dari form dan hanya memanggil `isValid()`, **bukan** `isValidForProgram($programId)`. Promo khusus program A (mis. diskon 100% untuk mitra) bisa dipakai di program B.
- Karena yang dikirim ID, penyerang tidak perlu tahu kodenya: cukup coba `promo_code_id=1..N`.
- `incrementUsage()` dipanggil **sebelum bayar**. Penyerang bisa menghabiskan kuota promo dengan submit form berulang (endpoint tanpa throttle). Pengecekan kuota juga *check-then-act*, jadi ada race condition.

**Before:**
```php
if ($request->filled('promo_code_id')) {
    $promo = \App\Models\PromoCode::find($request->input('promo_code_id'));
    if ($promo && $promo->isValid()) {
        ...
        $promo->incrementUsage();
    }
}
```

**After:** terima **kode** (string), validasi per program, dan hitung pemakaian saat lunas (di webhook, lihat C1).
```php
// FormRequest: 'promo_code' => 'nullable|string|max:50'
if ($status === 'process_full' && $request->filled('promo_code')) {
    $code  = strtoupper(trim($request->input('promo_code')));
    $promo = PromoCode::where('code', $code)->first();

    if ($promo && $promo->isValidForProgram($program->id)) {
        $promoCodeId    = $promo->id;
        $discountAmount = (int) ceil($promo->calculateDiscount($harga));
        $harga          = max(0, $harga - $discountAmount);
        // JANGAN increment di sini
    } else {
        $referral = ReferralCode::where('code', $code)->first();
        if ($referral && $referral->isValidForProgram($program->id)) {
            $referralCodeId = $referral->id;
            $cashbackAmount = (int) ceil($referral->calculateDiscount($harga));
        }
    }
}

// Increment atomik (di PaymentService saat lunas) supaya kuota tidak bocor:
PromoCode::whereKey($id)
    ->where(fn ($q) => $q->whereNull('max_usage')->orWhereColumn('used_count', '<', 'max_usage'))
    ->increment('used_count');
```

---

#### C3. IDOR — user bisa menimpa data pribadi user lain

- **File:** `routes/web.php:125`, `app/Http/Controllers/GuestController.php:78-112` (`formAppupdate`)

**Masalah:** `PATCH /form-app/{userData}` memakai route model binding **tanpa cek kepemilikan**. User mana pun yang login bisa mengirim `PATCH /form-app/5` dan menimpa NIK, alamat, dan tanggal lahir milik user ID 5. Data ini dipakai untuk APL-01/sertifikasi BNSP, jadi dampaknya ke validitas sertifikat.

**Before:**
```php
public function formAppupdate(UserData $userData, Request $request)
{
    ...
    $userData->update($validate);
}
```

**After:** buat Policy dan pakai `authorize()`. Lebih aman lagi: jangan terima ID dari URL, ambil dari user yang login.
```php
// app/Policies/UserDataPolicy.php
class UserDataPolicy
{
    public function update(User $user, UserData $data): bool
    {
        return $data->user_id === $user->id || $user->hasRole(['admin', 'super-admin']);
    }
}

// Controller
public function formAppUpdate(UpdateFormAppRequest $request, UserData $userData)
{
    $this->authorize('update', $userData);
    $userData->update($request->validated());
    ...
}

// Alternatif paling aman (tanpa ID di URL):
// Route::patch('/form-app', ...);
$userData = UserData::where('user_id', $request->user()->id)->firstOrFail();
```

---

#### C4. Secret default di-hardcode untuk API key dan webhook

- **File:** `config/app.php:29`, `app/Http/Controllers/API/LmsWebhookController.php:24-31`, `app/Http/Middleware/ValidateApiKey.php:20`

**Masalah:**
- `PESERTA_API_KEY` default `'apl_secret_key_default'` dan `LMS_WEBHOOK_SECRET` default `'default-webhook-secret'`. Kalau env lupa diisi (sering terjadi di shared hosting), siapa pun bisa membuat peserta/sertifikat lewat `/api/peserta/from-apl`, `/api/lms/certificates`, dan membuat/menghapus program lewat webhook LMS.
- Perbandingan memakai `!==`, jadi rentan *timing attack*. Ganti dengan `hash_equals`.
- Secret yang salah **ditulis ke log** (`'received' => $secret`).
- `env()` dipanggil di controller. Setelah `php artisan config:cache`, nilainya `null` dan fallback ke default yang sudah dikenal publik.

**Before:**
```php
// config/app.php
'peserta_api_key' => env('PESERTA_API_KEY', 'apl_secret_key_default'),

// LmsWebhookController
$expectedSecret = env('LMS_WEBHOOK_SECRET', 'default-webhook-secret');
if ($secret !== $expectedSecret) {
    Log::warning('LMS Webhook: Invalid signature', ['received' => $secret, ...]);
```

**After:**
```php
// config/services.php
'apl' => ['api_key' => env('PESERTA_API_KEY')],
'lms' => [
    'url'            => env('LMS_API_URL'),
    'api_key'        => env('LMS_API_KEY'),
    'webhook_secret' => env('LMS_WEBHOOK_SECRET'),
],

// ValidateApiKey
$valid = (string) config('services.apl.api_key');
$given = (string) $request->header('X-API-Key');
if ($valid === '' || ! hash_equals($valid, $given)) {
    return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
}

// LmsWebhookController: verifikasi HMAC dari body, bukan shared string
$secret    = (string) config('services.lms.webhook_secret');
$signature = (string) $request->header('X-LMS-Signature');
$expected  = hash_hmac('sha256', $request->getContent(), $secret);
if ($secret === '' || ! hash_equals($expected, $signature)) {
    Log::warning('LMS webhook rejected', ['ip' => $request->ip()]); // tanpa secret
    abort(401);
}
```
Tambahkan juga pengecekan saat boot (`AppServiceProvider`) agar aplikasi gagal start di production jika secret kosong.

---

#### C5. Upload gambar: ekstensi dari klien dan file disimpan di folder publik

- **File:** `app/Http/Controllers/ProgramImageController.php:43-58` (upload), `:76-88` (delete)

**Masalah:** MIME dicek, tetapi nama file memakai `getClientOriginalExtension()`. File polyglot (header GIF + kode PHP) dengan nama `x.php` lolos cek MIME `image/gif` dan tersimpan sebagai `storage/app/public/program-content/....php`, yang bisa diakses lewat `/storage/...`. Di shared hosting yang mengeksekusi `.php` di folder publik, ini berarti **RCE**. Memang hanya admin yang bisa upload, tapi satu akun admin yang bocor cukup untuk mengambil alih server. Endpoint `delete` juga menerima path bebas dari body, jadi admin bisa menghapus file apa pun di disk `public`.

**Before:**
```php
$filename = date('YmdHis') . '_' . Str::random(8) . '.' . $file->getClientOriginalExtension();
$path = $file->storeAs('program-content', $filename, 'public');
...
$path = $request->getContent();
Storage::disk('public')->delete($path);
```

**After:**
```php
$request->validate([
    'content_images'   => 'required',
    'content_images.*' => 'image|mimes:jpg,jpeg,png,webp,gif|max:5120|dimensions:max_width=4000,max_height=4000',
]);
$file = Arr::wrap($request->file('content_images'))[0];
$path = $file->store('program-content', 'public'); // hashName() + ekstensi dari MIME

// delete: batasi ke folder program-content saja
$path = ltrim((string) $request->getContent(), '/');
abort_unless(Str::startsWith($path, 'program-content/') && ! Str::contains($path, '..'), 422);
Storage::disk('public')->delete($path);
```
Tambahkan juga `public/storage/.htaccess` untuk mematikan eksekusi PHP:
```apache
<FilesMatch "\.(php|phtml|phar)$">
    Require all denied
</FilesMatch>
```

---

### 🟠 WARNING

#### W1. Stored XSS dari konten WYSIWYG yang dirender mentah

- **File:** `resources/views/guest/show_program.blade.php:426`, `guest/article-show.blade.php:45`, `show_article.blade.php:151`, `show_portofolio.blade.php:148`, `show_program.blade.php:264`, `surat/show.blade.php:120`, `surat/pdf.blade.php:314`, `surat/pdf_v2.blade.php:325`

**Masalah:** `{!! $program->content !!}` dan sejenisnya merender HTML dari Summernote/Quill tanpa sanitasi. Konten ini diinput admin, tetapi kalau akun admin bocor atau ada staf yang jahat, `<script>` bisa mencuri session super-admin dan mengubah halaman publik (termasuk halaman yang memuat script pembayaran Midtrans).

**Before:**
```blade
{!! $program->content !!}
```
**After:** sanitasi **saat simpan** (lebih murah daripada saat render) memakai `mews/purifier`.
```php
// composer require mews/purifier
// Model Program / Article / Portofolio / Surat
protected function content(): Attribute
{
    return Attribute::make(set: fn ($v) => clean($v)); // whitelist tag aman
}
```
```blade
{!! $program->content !!} {{-- aman, sudah dibersihkan saat simpan --}}
```
Jalankan juga satu kali command untuk membersihkan data yang sudah ada.

#### W2. Endpoint publik tanpa rate limit (spam pesanan, brute-force kode promo, spam lead)

- **File:** `routes/web.php:81` (`meta/sukses`), `:89` (`pesan-program/store`), `:95` (`api/promo-code/validate`)

**Masalah:** Bot bisa membuat ribuan pesanan (dan Snap token Midtrans), menebak kode promo/referral (endpoint menjawab beda untuk "tidak ditemukan" dan "tidak berlaku"), dan mengisi tabel lead FB dengan spam.

**After:**
```php
// RouteServiceProvider::configureRateLimiting()
RateLimiter::for('public-form', fn (Request $r) => [
    Limit::perMinute(5)->by($r->ip()),
    Limit::perHour(30)->by($r->ip()),
]);
RateLimiter::for('promo-check', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));

// routes/web.php
Route::middleware('throttle:public-form')->group(function () {
    Route::post('/pesan-program/store', ...);
    Route::post('/meta/sukses', ...);
});
Route::post('/api/promo-code/validate', ...)->middleware('throttle:promo-check');
```
Samakan juga pesan error ("Kode tidak valid") supaya kode tidak bisa dienumerasi. Untuk form publik, pertimbangkan Cloudflare Turnstile.

#### W3. Otorisasi hanya di route, belum ada Policy; beberapa route bocor ke user biasa

- **File:**
  - `routes/web.php:134`: `GET /programs/{program}/edit` (form edit admin + memanggil LMS API dengan API key) hanya diproteksi `auth`, jadi **user guest bisa membuka**.
  - `routes/web.php:317`: grup `alumni` hanya `auth`, tanpa `role:alumni`.
  - `app/Http/Controllers/UserController.php:172-176`: `destroy()` tanpa cek. Admin biasa bisa **menghapus super-admin** atau dirinya sendiri.
  - `routes/web.php:286`: `/cek-imagick` publik (bocoran info server).

**Before:**
```php
Route::middleware('auth')->group(function () {
    Route::get('/programs/{program}/edit', [ProgramController::class, 'edit'])->name('program.edit');
});
Route::prefix('alumni')->middleware(['auth'])->...
public function destroy(User $user) { $user->delete(); ... }
```
**After:**
```php
// Hapus route /programs/{program}/edit (sudah ada admin.program.edit)
Route::prefix('alumni')->middleware(['auth', 'role:alumni'])->...

// app/Policies/UserPolicy.php
public function delete(User $actor, User $target): bool
{
    if ($actor->is($target)) return false;
    if ($target->hasRole('super-admin')) return $actor->hasRole('super-admin');
    return $actor->hasAnyRole(['admin', 'super-admin']);
}

// UserController
public function destroy(User $user)
{
    $this->authorize('delete', $user);
    $user->delete();
    ...
}
```

#### W4. Pencarian sertifikat publik membuka data draft dan memungkinkan scraping nama peserta

- **File:** `app/Services/SertifikatService.php:493-526`, `SertifikatPublicController::search`

**Masalah:** `?search=1` tanpa parameter mengembalikan **semua** e-sertifikat, termasuk status `draft` yang belum di-ACC super-admin. Pencarian `nama_peserta` memakai `LIKE %x%`, jadi seluruh nama peserta bisa di-scrape (data pribadi, relevan dengan UU PDP).

**After:**
```php
public function searchSertifikat(array $params)
{
    // Wajib minimal satu kriteria spesifik
    if (empty($params['no_sertifikat']) && empty($params['nik'])) {
        return collect();
    }

    return ESertif::with(['peserta:id,nama', 'program:id,title'])
        ->where('status', 'published')
        ->when($params['no_sertifikat'] ?? null, fn ($q, $v) => $q->where('no_sertifikat', $v)) // exact match
        ->when($params['nik'] ?? null, fn ($q, $v) => $q->whereHas('peserta', fn ($p) => $p->where('nik', $v)))
        ->orderByDesc('tanggal_terbit')
        ->paginate(10);
}
```
Tambahkan `throttle:30,1` di route search.

#### W5. Upload berkas persyaratan: nama file dan folder dari input user

- **File:** `app/Http/Controllers/GuestController.php:162-235`

**Masalah:** `type.*` hanya divalidasi `string`, lalu dipakai sebagai nama folder (`'bukti_persyaratan/' . $type`). Nama file memakai `getClientOriginalName()`. Logika update memakai indeks `$buktiPersyaratan[$key]` yang bisa tidak sinkron dengan `type`, sehingga file yang salah ikut terhapus. Di update, `putFileAs` dipanggil dua kali.

**After:**
```php
$request->validate([
    'type'   => 'required|array',
    'type.*' => 'required|in:ijazah,sk_kerja,ktp,foto,cv',
    'file'   => 'required|array',
    'file.*' => 'file|mimes:pdf,jpg,png|max:1024',
]);

foreach ($request->type as $i => $type) {
    $file = $request->file("file.$i");
    if (! $file) continue;

    $record = BuktiPersyaratan::firstOrNew(['user_id' => $request->user()->id, 'type' => $type]);
    if ($record->path) Storage::disk('private')->delete($record->path);

    $record->path = $file->store("bukti_persyaratan/{$type}", 'private'); // nama acak
    $record->save();
}
```

#### W6. DataTables memuat seluruh tabel ke memori (mode collection)

- **File:** `PesanProgramController.php:100-102`, `FbMessageController.php:20-21`, `UserController.php:20,213-216`, `ProgramController.php:39`, `ArticleController.php:22`, `PortofolioController.php:22`, `SchemaController.php:106`, `DataSertifikasiController.php:96-99`, `TestimonialController.php:16`

**Masalah:** `$query->get()` lalu `datatables()->of($collection)` membuat **semua baris** dihidrasi jadi model di setiap request. Paging dan pencarian terjadi di PHP. Pada `pesan_programs` (tabel yang paling cepat tumbuh), ini akan memakan memori dan waktu secara linear. Dengan 10x data, halaman admin bisa timeout.

**Before:**
```php
$query->orderBy('created_at', 'desc');
$data = $query->get();
return datatables()->of($data)
```
**After:**
```php
$query->select('pesan_programs.*')->latest();
return datatables()->eloquent($query)   // LIMIT/OFFSET & search di SQL
    ->addIndexColumn()
    ...
    ->make(true);
```

#### W7. `env()` dipanggil di luar folder `config/`

- **File:** `PageController.php:364-367`, `PesanProgramController.php:31-34`, `ProgramController.php:316-317`, `Services/LmsService.php:16-18`, `API/LmsWebhookController.php:24`, `views/pay_program.blade.php:408`, `guest/payment.blade.php:234`, `guest/form_daftar_program.blade.php:586`, `layouts/front/header.blade.php:7`, `enrollment/index.blade.php:66`

**Masalah:** Setelah `php artisan config:cache` (wajib di production untuk performa), `env()` mengembalikan `null`. Akibatnya Midtrans server key kosong (pembayaran gagal), `isProduction` jadi `null` (mengarah ke sandbox), dan LMS jatuh ke `127.0.0.1`. Sudah ada `config/midtrans.php`, tapi tidak dipakai.

**Before:**
```php
MidtransConfig::$serverKey = env('MIDTRANS_SERVER_KEY');
MidtransConfig::$isProduction = env('MIDTRANS_IS_PRODUCTION');
```
```blade
<script src="{{ env('MIDTRANS_URI') }}" data-client-key="{{ env('MIDTRANS_CLIENT_KEY') }}"></script>
```
**After:** konfigurasi satu kali di Service Provider.
```php
// config/midtrans.php
return [
    'server_key'    => env('MIDTRANS_SERVER_KEY'),
    'client_key'    => env('MIDTRANS_CLIENT_KEY'),
    'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
    'is_sanitized'  => (bool) env('MIDTRANS_IS_SANITIZED', true),
    'is_3ds'        => (bool) env('MIDTRANS_IS_3DS', true),
    'snap_url'      => env('MIDTRANS_URI'),
];

// AppServiceProvider::boot()
\Midtrans\Config::$serverKey    = config('midtrans.server_key');
\Midtrans\Config::$isProduction = config('midtrans.is_production');
\Midtrans\Config::$isSanitized  = config('midtrans.is_sanitized');
\Midtrans\Config::$is3ds        = config('midtrans.is_3ds');
```
```blade
<script src="{{ config('midtrans.snap_url') }}" data-client-key="{{ config('midtrans.client_key') }}"></script>
<title>{{ config('app.name') }}</title>
```

#### W8. Socialite: provider tidak di-whitelist, akun di-link otomatis berdasarkan email, pesan error bocor

- **File:** `app/Http/Controllers/Auth/SocialiteController.php`

**Masalah:** `{provider}` bebas, jadi provider yang tidak dikonfigurasi memicu error 500. `stateless()` mematikan proteksi `state` (CSRF OAuth). Akun lama di-link otomatis hanya berdasarkan email, dan `assignRole('guest')` ikut ditempelkan ke akun admin. `$e->getMessage()` dikirim ke user.

**After:**
```php
// routes
Route::get('auth/{provider}', ...)->whereIn('provider', ['google']);

public function handleProvideCallback(string $provider)
{
    try {
        $social = Socialite::driver($provider)->user(); // stateful
    } catch (\Throwable $e) {
        report($e);
        return redirect()->route('login')->with('error', 'Login gagal, silakan coba lagi.');
    }
    ...
    if ($user->wasRecentlyCreated) $user->assignRole('guest');
}
```

#### W9. Bug fatal kecil yang menyebabkan error 500 atau data salah

| File | Baris | Bug | Perbaikan |
|---|---|---|---|
| `PageController.php` | 264-279 | `articleSlug`: `$article->created_at` diakses **sebelum** cek `null`, jadi slug salah memicu 500 (bukan 404) | Pakai `firstOrFail()` di baris 264 |
| `GuestController.php` | 268 | `Schema::findOrFail($id)->first()` selalu mengembalikan schema **pertama** di tabel, dan `schema_id` tidak divalidasi | `$schema = Schema::findOrFail($request->validate(['schema_id'=>'required|exists:schemas,id'])['schema_id']);` |
| `GuestController.php` | 81, 110 | `$dataPekerjaan` bisa `null`, jadi `update()` di null memicu 500 | `DataPekerjaan::updateOrCreate(['user_id'=>...], $validate2)` |
| `FbMessageController.php` | 75-77 | `dd($data)` di method `show` produksi (dump seluruh tabel lead) | Hapus / `abort(404)` |
| `PageController.php` | 614-642 | Method `edit`/`update` mati (tidak ada route), menulis kolom yang tidak ada | Hapus |
| `PesanProgramController.php` | 276 | `destroy` redirect ke `route('home')` yang tidak terdefinisi | `route('pesan-program.index')` |
| `PesanProgramController.php` | 233-251 | `update` menerima `status` apa saja (`required` saja) | `'status' => 'required|in:process_dp,process_full,paid_dp,paid_full,canceled'` |
| `PesanProgramController.php` | 279-295 | `export` tanpa validasi tanggal (validasinya di-comment) | Aktifkan kembali `validate()` |

#### W10. Mass assignment dengan `$guarded = ['id']` di model sensitif

- **File:** `app/Models/PesanProgram.php:14`, `DataSertifikasi.php:12`, `FbMessage.php:13`, `Notification.php:12`, `SocialAccount.php:12` (`$guarded = []`)

**Masalah:** Saat ini controller sudah mengirim array eksplisit (aman), tapi `PesanProgram` punya kolom kritis (`status`, `harga`, `discount_amount`, `cashback_amount`, `is_alumni`, `cashback_transferred`). Satu developer yang menulis `PesanProgram::create($request->validated())` dengan rule longgar akan membuka celah manipulasi harga/status. Tidak ditemukan `$request->all()` di `create()`/`update()`, dan ini sudah bagus.

**After:**
```php
// PesanProgram
protected $fillable = [
    'nama','email','no_hp','tempat_lahir','tgl_lahir','jenis_kelamin','profesi','instansi',
    'alamat_ktp','alamat_domisili','pendidikan','nama_sekolah','id_program','program_schedule_id',
    'payment_method',
];
// status, harga, admin_fee, discount_amount, cashback_amount, is_alumni, dst.
// di-set eksplisit: $order->forceFill([...])->save();
```

---

### 🟡 SUGGESTION

#### S1. Fat controller: pindahkan logika bisnis ke Action/Service + Form Request

- `PageController` (697 baris) mencampur halaman statis, katalog, checkout, perhitungan harga, promo, Midtrans, dan lead FB.
- `PesanProgramController` mencampur DataTables HTML, export, sinkronisasi peserta, dan pembuatan akun alumni.
- `ReferralCodeController` (487 baris) mencampur CRUD, validasi publik, laporan cashback, dan reset password.

**Before (`PageController::pesanProgramStore`, ±170 baris):** validasi + harga + fee + promo + Midtrans + simpan + response, semua di satu method.

**After:**
```php
// app/Http/Requests/StoreRegistrationRequest.php  -> rules()
// app/Actions/Checkout/CreateRegistration.php
final class CreateRegistration
{
    public function __construct(
        private PricingService $pricing,      // harga, DP, admin fee, promo
        private MidtransGateway $gateway,     // wrapper Snap
    ) {}

    public function handle(array $data): PesanProgram
    {
        return DB::transaction(function () use ($data) {
            $quote = $this->pricing->quote($data);          // value object: harga, fee, diskon, cashback
            $order = PesanProgram::create($data);
            $order->forceFill($quote->toOrderAttributes())->save();
            $order->update(['snap_token' => $this->gateway->snapToken($order, $quote)]);
            return $order;
        });
    }
}

// Controller jadi tipis
public function store(StoreRegistrationRequest $request, CreateRegistration $action)
{
    $order = $action->handle($request->validated());
    return $request->wantsJson()
        ? response()->json(['snap_token' => $order->snap_token, 'order_id' => $order->uuid])
        : redirect()->route('pay.program', $order->uuid);
}
```
Pecah `PageController` menjadi `CatalogController`, `ArticlePageController`, `StaticPageController` (atau `Route::view()` untuk halaman statis), dan `CheckoutController`.

#### S2. Raw PHP di Blade, pindahkan ke model/accessor

- **File:** `resources/views/guest/show_program.blade.php:2-20` (data Meta Pixel), `:360-368` (label tipe pelaksanaan), `:485-487` (`json_decode` kurikulum), `:539-550` (query jadwal terdekat + `use Carbon\Carbon` di view), `layouts/admin/sidebar.blade.php` (12 blok `@php`)

**Before:**
```blade
@php
    $kurikulum = json_decode($program->kurikulum, true);
    $nearestSchedule = $program->activeSchedules->filter(...)->sortBy('start_time')->first();
@endphp
```
**After:**
```php
// Program model
protected $casts = ['kurikulum' => 'array'];

public function nearestSchedule(): Attribute
{
    return Attribute::get(fn () => $this->activeSchedules
        ->filter(fn ($s) => $s->end_time && now()->lte($s->end_time))
        ->sortBy('start_time')->first());
}

public function tipePelaksanaanInfo(): Attribute { /* return ['icon'=>..., 'label'=>...] */ }
```
```blade
@foreach ($program->kurikulum ?? [] as $section) ... @endforeach
{{ $program->nearest_schedule?->start_time?->translatedFormat('d M Y') }}
<x-meta-pixel event="ViewContent" :program="$program" />
```
Untuk sidebar: gunakan View Composer (`View::composer('layouts.admin.sidebar', SidebarComposer::class)`).

#### S3. Accessor `Program::getStartDateAttribute` memicu lazy-load (potensi N+1)

- **File:** `app/Models/Program.php:79-87`

Setiap akses `$program->start_date` saat kolom kosong akan memuat **semua** schedule program tersebut. Di listing, ini jadi N+1.
```php
public function getStartDateAttribute($value)
{
    if ($value) return $value;
    return $this->relationLoaded('schedules')
        ? $this->schedules->min('start_time')
        : null; // paksa caller eager-load: Program::with('schedules')
}
```
Aktifkan `Model::preventLazyLoading(! app()->isProduction());` di `AppServiceProvider` supaya N+1 ketahuan sejak development.

#### S4. Kerapian `routes/web.php`

- Resource `pesan-program` **didaftarkan dua kali** (baris 170 dan 196), plus `GET /admin/pesan-program` manual (195). Sebaiknya hanya satu.
- Prefix `/admin` ditulis berulang di setiap route. Gunakan `Route::prefix('admin')->name('admin.')->middleware([...])`.
- Nama route tidak konsisten (`admin.program.*`, `pesan.program.*`, `pesan-program.*`, `getdataSertifikasi`, `getUsers`).
- `use App\Models\FbMessage; use App\Models\Partner;` tidak terpakai, dan ada banyak blok route yang di-comment.
- Route `/meta/sukses` (POST) dan `/meta/{link}` (GET) aman, tapi rawan bentrok.

**After (kerangka):**
```php
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin|super-admin'])->group(function () {
    Route::resource('program', ProgramController::class);
    Route::prefix('program/{program}')->name('program.')->group(function () {
        Route::resource('schedules', ProgramScheduleController::class)->shallow();
    });
    Route::get('pesan-webinar', [PesanProgramController::class, 'webinarIndex'])->name('pesan-webinar.index');
    Route::resource('pesan-program', PesanProgramController::class)->except(['create', 'store']);
    // ...
    Route::middleware('role:super-admin')->group(function () {
        Route::post('esertif/{esertif}/publish', [ESertifController::class, 'publish'])->name('esertif.publish');
        // ...
    });
});
```
Setelah dirapikan, jalankan `php artisan route:cache` di production.

#### S5. Kebersihan repository

- Hapus `check_roles.php`, `htaccess` (duplikat, sintaksnya juga salah: `mod_rewrite,c` / `</IdModule>`), `database/seeders/list_tables.php`, dan `public/mazer/.../layout-rtl-backup.css`.
- Ganti `README.md` bawaan Laravel dengan dokumentasi setup proyek: env yang wajib diisi, cara deploy, dan URL webhook Midtrans.
- Tambahkan `.env.example` berisi semua key yang dipakai (`MIDTRANS_*`, `LMS_*`, `PESERTA_API_KEY`) tanpa nilai.
- Set `SESSION_SECURE_COOKIE=true` di production.

#### S6. Test untuk alur bisnis kritis

Minimal Feature test untuk:
1. Webhook Midtrans dengan signature valid/invalid → status berubah/tidak berubah.
2. Promo program A tidak bisa dipakai di program B.
3. User A tidak bisa `PATCH /form-app/{id-user-B}` (harus dapat 403).
4. Admin tidak bisa menghapus super-admin.

```php
it('menolak update data user lain', function () {
    [$a, $b] = User::factory()->count(2)->create();
    $data = UserData::factory()->for($b)->create();

    $this->actingAs($a)->patch(route('form.app.update', $data), [...])
        ->assertForbidden();
});
```
Jalankan lewat GitHub Actions (`composer test` + `./vendor/bin/pint --test`) di setiap PR.

---

## 3. Rekomendasi Perbaikan — Urutan Eksekusi

| Prioritas | Item | Estimasi | Dampak |
|---|---|---|---|
| **Minggu ini** | C1 webhook Midtrans + hapus `pay-success` | 1–2 hari | Menutup kebocoran revenue langsung |
| **Minggu ini** | C2 validasi promo per program + increment saat lunas | 0,5 hari | Menutup penyalahgunaan diskon |
| **Minggu ini** | C3 Policy UserData, W3 route & UserPolicy | 0,5 hari | Integritas data APL/BNSP |
| **Minggu ini** | C4 secret wajib + `hash_equals` + W7 `env()` → `config()` | 0,5 hari | Menutup API terbuka; aman untuk `config:cache` |
| **Minggu ini** | C5 upload aman + `.htaccess` storage | 2 jam | Menutup potensi RCE |
| Sprint berikut | W1 purifier, W2 throttle, W4 search sertifikat, W5, W9, W10 | 2–3 hari | Hardening dan kepatuhan UU PDP |
| Sprint berikut | W6 DataTables `eloquent()` | 1 hari | Admin tetap cepat saat data bertambah |
| Backlog | S1–S6 refactor, routes, test, CI | 1–2 minggu | Maintainability, onboarding developer baru |

**Setelah C1 dan C2 di-deploy:** rekonsiliasi semua `pesan_programs` berstatus `paid_*` terhadap data settlement Midtrans (`Transaction::status`) untuk mendeteksi pesanan yang pernah dipalsukan.

---

## 4. Saran Arsitektur & Skalabilitas (Trafik/Data 10x)

**1. Pembayaran yang idempoten dan berbasis event**
- Webhook Midtrans → simpan raw payload ke tabel `payment_events` (unique `order_id + transaction_status`) → proses lewat **queue job**. Retry dari Midtrans tidak akan memproses dua kali.
- Event `OrderPaid` → listener: kirim email/WA, enrol LMS, buat akun alumni, hitung cashback. Semua async, tidak memblokir request.

**2. Queue & worker**
- Saat ini semua berjalan sinkron: generate PDF sertifikat (DomPDF/mPDF/Snappy), panggilan HTTP ke LMS, export Excel, dan cek DNS email (`email:rfc,dns`).
- Pindahkan ke `QUEUE_CONNECTION=redis` + Supervisor/Horizon. Generate PDF sekali lalu simpan ke storage, jangan render ulang setiap download.
- Bulk e-sertifikat (`bulkStore`) wajib di-queue dengan `Bus::batch()`.

**3. Cache**
- Halaman publik (home, katalog, kategori, artikel, profil) bersifat read-heavy. Gunakan `Cache::remember()` dengan tag yang di-flush saat admin menyimpan (Observer), atau full-page cache/CDN (Cloudflare) untuk halaman statis.
- `CACHE_DRIVER=redis`, `SESSION_DRIVER=redis`. Session di file/DB tidak akan tahan ketika app di-scale ke lebih dari 1 server.
- Production wajib menjalankan `config:cache`, `route:cache`, `view:cache`, `event:cache` + OPcache. Ini butuh W7 dan S4 selesai lebih dulu.

**4. Database**
- Tambahkan index sesuai pola query yang ada:
  - `pesan_programs(status, created_at)`, `pesan_programs(referral_code_id, status)`, `pesan_programs(order_id)` unique, `pesan_programs(uuid)` unique, `pesan_programs(email)`
  - `programs(status, created_at)`, `programs(slug)` unique, `programs(link)` unique, `programs(category_id)`
  - `program_schedules(program_id, status, start_time)`
  - `e_sertifs(status, tanggal_terbit)`, `e_sertifs(no_sertifikat)`, `e_sertifs(uuid)` unique, `pesertas(nik)`, `pesertas(email)`
- Pencarian `LIKE '%q%'` di `title`/`content` (katalog dan artikel) akan melakukan full scan. Gunakan FULLTEXT index MySQL atau Laravel Scout + Meilisearch.
- Dashboard: angka agregat (count per status, pendaftaran per hari) dicache 5–10 menit atau disimpan di tabel ringkasan harian lewat scheduler.
- Pisahkan read replica bila laporan/export mulai mengganggu transaksi.

**5. Storage file**
- Pindahkan upload (gambar program, berkas persyaratan, PDF sertifikat) ke object storage (S3/R2/Wasabi) + CDN. Server aplikasi jadi stateless dan bisa di-scale horizontal.
- Berkas persyaratan (KTP, ijazah) diakses lewat `temporaryUrl()` (signed URL), bukan disk lokal.

**6. Infrastruktur**
- Dari shared hosting (terlihat dari `.htaccess` rewrite ke `public/`) → VPS/managed (Laravel Forge/Ploi, atau container) dengan document root `public/`, PHP-FPM, Redis, dan Supervisor.
- Observability: Sentry/Flare untuk error, Laravel Pulse/Telescope (non-prod) untuk query lambat, dan uptime monitor untuk endpoint webhook.

**7. Arsitektur kode**
- Modular per domain: `app/Domain/{Catalog,Checkout,Certification,Referral,Correspondence}` dengan Action, DTO, dan Policy masing-masing. Dengan begitu tim bisa paralel tanpa konflik di `PageController`.
- Integrasi eksternal (Midtrans, LMS, Meta CAPI) dibungkus interface (`PaymentGateway`, `LmsClient`) supaya bisa di-mock di test dan diganti vendor tanpa membongkar controller.

---

*Catatan metodologi: audit statis (membaca kode + pencarian pola). Belum dilakukan penetration test dinamis maupun `composer audit`/`npm audit` terhadap dependency. Keduanya disarankan dijalankan setelah perbaikan Critical.*
