# Meta Pixel Global Tracking - Panduan Penggunaan

## 📋 Apa yang Sudah Dibuat

Sistem tracking Meta Pixel global sudah berhasil diimplementasikan dengan komponen berikut:

### File yang Dibuat:
1. **`config/tracking.php`** - Konfigurasi tracking services
2. **`resources/views/components/tracking/meta-pixel.blade.php`** - Komponen Meta Pixel
3. **`app/Helpers/MetaPixelHelper.php`** - Helper class untuk event tracking
4. **`.env.tracking.example`** - Template konfigurasi environment

### File yang Dimodifikasi:
1. **`resources/views/layouts/front/header.blade.php`** - Ditambahkan Meta Pixel component

---

## 🚀 Cara Setup

### Step 1: Dapatkan Meta Pixel ID

1. Buka [Meta Events Manager](https://business.facebook.com/events_manager2)
2. Login dengan akun Facebook Business Anda
3. Klik **"Connect Data Sources"** → **"Web"** → **"Meta Pixel"**
4. Beri nama Pixel (contoh: "Trilogika Edutama Website")
5. Masukkan URL website Anda: `https://trilogikaedutama.id`
6. Klik **"Create"**
7. **Copy Pixel ID** Anda (format angka panjang seperti: `1234567890123456`)

### Step 2: Konfigurasi File .env

Tambahkan konfigurasi ini ke file `.env` Anda:

```env
# Meta Pixel Configuration
META_PIXEL_ENABLED=true
META_PIXEL_ID=1234567890123456
```

Ganti `1234567890123456` dengan Pixel ID yang Anda dapatkan dari Step 1.

### Step 3: Clear Config Cache

Setelah update `.env`, jalankan command ini:

```bash
php artisan config:clear
php artisan cache:clear
```

### Step 4: DONE! ✅

Meta Pixel sudah aktif dan akan tracking **semua halaman** di website Anda secara otomatis!

---

## 📊 Event Tracking Otomatis

### PageView (Otomatis)
Setiap kali user membuka halaman apapun, Meta Pixel akan otomatis track event **PageView**.

Tidak perlu coding tambahan! ✅

---

## 🎯 Event Tracking Kustom (Optional)

Jika Anda ingin tracking event spesifik seperti **Lead**, **Registration**, atau **Purchase**, berikut cara penggunaannya:

### Contoh 1: Track ViewContent (Lihat Program)

Di controller `ProgramController.php`:

```php
use App\Helpers\MetaPixelHelper;

public function show($slug)
{
    $program = Program::where('slug', $slug)->firstOrFail();
    
    // Build event data untuk ViewContent
    $eventData = MetaPixelHelper::buildEventData('ViewContent', [
        'name' => $program->name,
        'category' => $program->category->name ?? 'program',
        'ids' => [$program->id],
        'value' => $program->price ?? 0,
    ]);
    
    return view('program.show', [
        'program' => $program,
        'metaPixelEvent' => 'ViewContent',
        'metaPixelData' => $eventData
    ]);
}
```

### Contoh 2: Track Lead (Submit Form Kontak)

Di controller `ContactController.php`:

```php
use App\Helpers\MetaPixelHelper;

public function store(Request $request)
{
    // ... validasi dan simpan data ...
    
    // Build event data untuk Lead
    $eventData = MetaPixelHelper::buildEventData('Lead', [
        'form_name' => 'Contact Form',
        'category' => 'contact',
    ]);
    
    // Simpan ke session untuk ditampilkan di halaman sukses
    session()->flash('metaPixelEvent', 'Lead');
    session()->flash('metaPixelData', $eventData);
    
    return redirect()->route('contact.success');
}
```

### Contoh 3: Track CompleteRegistration (Registrasi Program)

Di controller `PesanProgramController.php`:

```php
use App\Helpers\MetaPixelHelper;

public function store(Request $request)
{
    // ... validasi dan simpan data ...
    
    $program = Program::find($request->program_id);
    
    // Build event data untuk CompleteRegistration
    $eventData = MetaPixelHelper::buildEventData('CompleteRegistration', [
        'program_name' => $program->name,
        'value' => $program->price ?? 0,
        'status' => 'completed',
    ]);
    
    session()->flash('metaPixelEvent', 'CompleteRegistration');
    session()->flash('metaPixelData', $eventData);
    
    return redirect()->route('pesan-program.success');
}
```

### Contoh 4: Track Purchase (Pembayaran Berhasil)

Di controller untuk payment callback (Midtrans):

```php
use App\Helpers\MetaPixelHelper;

public function handlePaymentCallback(Request $request)
{
    // ... proses payment ...
    
    if ($paymentStatus == 'success') {
        $eventData = MetaPixelHelper::buildEventData('Purchase', [
            'program_ids' => [$order->program_id],
            'program_name' => $order->program->name,
            'value' => $order->total_amount,
            'order_id' => $order->order_number,
        ]);
        
        session()->flash('metaPixelEvent', 'Purchase');
        session()->flash('metaPixelData', $eventData);
        
        return redirect()->route('payment.success');
    }
}
```

### Tampilkan Event di View

Di halaman sukses (misal `success.blade.php`), tambahkan di bagian bawah sebelum `@endsection`:

```blade
@if(session('metaPixelEvent'))
<script>
fbq('track', '{{ session("metaPixelEvent") }}', @json(session('metaPixelData', [])));
</script>
@endif
```

---

## 🔧 Event Types yang Tersedia

Helper class `MetaPixelHelper` mendukung event-event berikut:

| Event Type | Kapan Digunakan | Data yang Dikirim |
|------------|----------------|-------------------|
| **ViewContent** | User melihat detail program/produk | name, category, ids, value |
| **Lead** | User submit form (kontak, newsletter) | form_name, category |
| **CompleteRegistration** | User berhasil registrasi program | program_name, value, status |
| **InitiateCheckout** | User mulai proses pembayaran | program_ids, value, num_items |
| **Purchase** | Pembayaran berhasil | program_ids, value, order_id |
| **Search** | User melakukan pencarian | search_query, category |
| **AddToCart** | User menambahkan ke keranjang | name, ids, value |

---

## ✅ Verifikasi & Testing

### 1. Install Meta Pixel Helper (Chrome Extension)

1. Install extension: [Meta Pixel Helper](https://chrome.google.com/webstore/detail/meta-pixel-helper/fdgfkebogiimcoedlicjlajpkdmockpc)
2. Buka website Anda
3. Klik icon extension di browser
4. Lihat apakah Pixel terdeteksi ✅

### 2. Cek di Meta Events Manager

1. Buka [Meta Events Manager](https://business.facebook.com/events_manager2)
2. Pilih Pixel ID Anda
3. Klik tab **"Test Events"**
4. Buka website Anda di browser
5. Lihat apakah event **PageView** muncul secara real-time

### 3. Browser Console Check

Buka browser console (F12) dan ketik:

```javascript
// Check apakah fbq sudah loaded
console.log(typeof fbq); // Should return: 'function'

// Manual test tracking
fbq('track', 'PageView');
```

---

## 🎨 Custom Events (Advanced)

Jika Anda ingin tracking event yang sangat spesifik, gunakan custom events:

```php
use App\Helpers\MetaPixelHelper;

// Di controller
$customEventScript = MetaPixelHelper::trackCustomEvent('VideoWatched', [
    'video_name' => 'Program Introduction',
    'duration' => 120, // seconds
    'completed' => true
]);

return view('some.view')->with('customTrackingScript', $customEventScript);
```

Di view:
```blade
{!! $customTrackingScript ?? '' !!}
```

---

## 🔒 Privacy & Keamanan

1. **Cookie Consent**: Pertimbangkan untuk menambahkan cookie consent banner sesuai regulasi GDPR/privacy
2. **Data Privacy**: Meta Pixel hanya tracking behavioral data, tidak ada PII (Personally Identifiable Information)
3. **Disable Tracking**: User bisa disable dengan set `META_PIXEL_ENABLED=false` di `.env`

---

## 🐛 Troubleshooting

### Pixel tidak terdeteksi?

**Cek:**
1. Apakah `META_PIXEL_ENABLED=true` di `.env`?
2. Apakah `META_PIXEL_ID` sudah diisi dengan benar?
3. Sudah run `php artisan config:clear`?
4. View source halaman, apakah ada script `fbevents.js`?

### Event tidak muncul di Events Manager?

**Cek:**
1. Apakah browser ada AdBlock yang block tracking?
2. Coba disable browser extension sementara
3. Cek Network tab di browser console, apakah ada request ke `facebook.com/tr`?
4. Pixel ID sudah benar?

---

## 📱 Next Steps (Optional)

Setelah Meta Pixel setup, Anda bisa:

1. **Buat Custom Audiences** di Meta Ads Manager
   - Retarget visitor yang lihat program tertentu
   - Target user yang belum complete registration

2. **Setup Conversion API** (Server-side tracking)
   - Lebih akurat dari browser-side
   - Bypass AdBlockers

3. **Create Lookalike Audiences**
   - Target user yang mirip dengan converter

4. **Optimize Ads berdasarkan Event**
   - Optimize untuk Lead
   - Optimize untuk Purchase

---

## 📞 Support

Jika ada pertanyaan atau masalah, dokumentasi lengkap Meta Pixel:
- [Meta Pixel Documentation](https://developers.facebook.com/docs/meta-pixel)
- [Meta Pixel Events Reference](https://developers.facebook.com/docs/meta-pixel/reference)

---

**Status:** ✅ Meta Pixel Global Tracking sudah aktif!

**Update terakhir:** 22 Desember 2025
