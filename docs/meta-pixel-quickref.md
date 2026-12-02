# 🚀 Meta Pixel - Quick Reference

## ⚡ Quick Setup (3 Steps)

### 1️⃣ Dapatkan Pixel ID
```
https://business.facebook.com/events_manager2
→ Connect Data Sources → Web → Meta Pixel
→ Copy Pixel ID
```

### 2️⃣ Update .env
```env
META_PIXEL_ENABLED=true
META_PIXEL_ID=your_pixel_id_here
```

### 3️⃣ Clear Cache
```bash
php artisan config:clear
```

---

## 📊 Event Tracking Cheat Sheet

### Otomatis ✅
```
PageView → Semua halaman (sudah aktif!)
```

### Manual (Optional)

#### ViewContent (Detail Program)
```php
use App\Helpers\MetaPixelHelper;

$eventData = MetaPixelHelper::buildEventData('ViewContent', [
    'name' => $program->name,
    'value' => $program->price,
]);
```

#### Lead (Form Submit)
```php
$eventData = MetaPixelHelper::buildEventData('Lead', [
    'form_name' => 'Contact Form',
]);
session()->flash('metaPixelEvent', 'Lead');
session()->flash('metaPixelData', $eventData);
```

#### CompleteRegistration
```php
$eventData = MetaPixelHelper::buildEventData('CompleteRegistration', [
    'program_name' => $program->name,
    'value' => $program->price,
]);
session()->flash('metaPixelEvent', 'CompleteRegistration');
session()->flash('metaPixelData', $eventData);
```

#### Purchase
```php
$eventData = MetaPixelHelper::buildEventData('Purchase', [
    'order_id' => $order->id,
    'value' => $order->total,
]);
session()->flash('metaPixelEvent', 'Purchase');
session()->flash('metaPixelData', $eventData);
```

### Display di View
```blade
@if(session('metaPixelEvent'))
<script>
fbq('track', '{{ session("metaPixelEvent") }}', @json(session('metaPixelData')));
</script>
@endif
```

---

## ✅ Verification Checklist

```
[ ] Install Meta Pixel Helper extension
[ ] Buka website, check icon hijau ✅
[ ] Meta Events Manager → Test Events
[ ] PageView muncul real-time
[ ] Browser console: typeof fbq === 'function'
```

---

## 🔧 Troubleshooting

**Pixel tidak terdeteksi?**
```bash
# Check .env
META_PIXEL_ENABLED=true  # ← Must be true
META_PIXEL_ID=123...     # ← Must be filled

# Clear cache
php artisan config:clear
php artisan cache:clear
```

**Event tidak muncul?**
- Disable AdBlock sementara
- Check Network tab: request ke facebook.com/tr
- Verify Pixel ID benar

---

## 📁 File Locations

```
config/tracking.php                              # Config
resources/views/components/tracking/meta-pixel.blade.php  # Component
app/Helpers/MetaPixelHelper.php                  # Helper
resources/views/layouts/front/header.blade.php   # Integration
docs/meta-pixel-guide.md                         # Full docs
```

---

## 🎯 Supported Events

| Event | Use Case |
|-------|----------|
| `ViewContent` | View program detail |
| `Lead` | Submit form |
| `CompleteRegistration` | Registration success |
| `InitiateCheckout` | Start payment |
| `Purchase` | Payment success |
| `Search` | Search action |
| `AddToCart` | Add to cart |

---

## 📞 Resources

- [Meta Events Manager](https://business.facebook.com/events_manager2)
- [Pixel Helper Extension](https://chrome.google.com/webstore/detail/meta-pixel-helper/fdgfkebogiimcoedlicjlajpkdmockpc)
- [Meta Pixel Docs](https://developers.facebook.com/docs/meta-pixel)

---

**Full Guide:** `docs/meta-pixel-guide.md`
