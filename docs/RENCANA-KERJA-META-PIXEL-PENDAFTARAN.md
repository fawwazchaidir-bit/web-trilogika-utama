# Rencana Kerja: Integrasi Meta Pixel untuk Alur Pendaftaran

Disusun 4 Des 2026 dari audit kode `main` (sampai PR #35, 1.106 test hijau), pembacaan read-only akun Meta Ads, dan verifikasi silang oleh dua pemeriksa independen (klaim kode vs repo, kebenaran teknis Meta/CAPI).

Tujuan bisnis: iklan Meta dioptimasi ke **pendaftaran dan pembayaran lunas yang nyata**, bukan ke kunjungan halaman, dan sistemnya berjalan tanpa dijaga orang setiap hari.

Penanda: **[kode]** sudah dibaca di repo; **[akun Meta]** dari pembacaan read-only akun (7 Nov-3 Des 2026); **[dugaan]** perlu diuji; **[Meta-docs]** dari ringkasan dokumentasi resmi Meta lewat pencarian (halaman developers.facebook.com tidak bisa dibuka langsung dari sesi ini, jadi cek ulang saat implementasi).

---

## 0. Hasil Fase 0 (4 Des 2026) dan keputusan yang sudah diambil

**Temuan server dan akun**

- **Server produksi**: `/home/trij1168/public_html`, remote `git@github.com:susant096/trilogikaedutama.id.git` (repo mantan developer), branch `redesign`, commit `0259b6d`. Isi 11 file kunci **identik** dengan snapshot repo kita (md5 cocok), tetapi `main` (PR #3-#35) **belum di-deploy**. Dua file zip sisa (`app/Console.zip`, `resources/views/surat.zip`) masih di dalam folder web.
- **`.env` produksi**: `META_PIXEL_ENABLED=true`, `META_PIXEL_ID=1234567890123456` (ID **contoh**, bukan pixel nyata), `QUEUE_CONNECTION=sync`. Database `trij1168_laravel2026`.
- **Pixel per program**: hanya program 145 yang punya `meta_pixel_id` (758391903238163), dan semua program yang ada sudah lewat tanggalnya. **Landing `/meta/{link}` tidak dipakai** (3 baris `fb_ads`, tidak ada iklan aktif yang mengarah ke sana). Akibatnya PR-B (MP-1.7) turun prioritas dan **bukan syarat G2**.
- **Iklan**: ada **tiga** ad set (bukan dua) dan semuanya sedang dijeda.
- **Pengirim event server tidak diselidiki lebih lanjut** (keputusan di bawah). Yang sudah gugur: plugin WordPress (tidak ada WordPress di hosting), aplikasi TE One (dibuat pemilik, tidak mengirim event ke Meta). **Kandidat kuat: aplikasi pihak ketiga HALO AI** (disebut pemilik; belum terverifikasi; pola umum chatbot WhatsApp/Click-to-WhatsApp yang mengirim `Lead` lewat Conversions API untuk Business Messaging). Tidak ada kode CAPI di repo kita.

**Keputusan**

1. **Dataset lama ditinggalkan, tidak dipakai lagi** untuk sistem baru. Riwayat event dataset tidak bisa dihapus; penghapusan/pengarsipan dataset lama ditunda sampai sistem baru terbukti (G3) karena tidak bisa dibatalkan.
2. **Dataset produksi baru: "Trilogika Web - Produksi", ID `1652718209966035`** (dibuat 4 Des 2026, bersih dari kiriman pihak lain). HALO AI **tidak** disambungkan ke dataset ini kecuali disengaja dan dicatat di D5.
3. **Dataset staging tidak dibuat** (pembuatan ditolak Meta). Pengganti MP-0.5: staging dan lokal **mematikan seluruh pengiriman Meta** (`META_PIXEL_ENABLED=false`); logika diuji lewat test otomatis; verifikasi nyata dilakukan **sekali di produksi** dengan Test Events + Meta Pixel Helper sebelum iklan dinyalakan.
4. **Domain `trilogikaedutama.id` terverifikasi** di Meta lewat DNS TXT (4 Des 2026). Aggregated Event Measurement baru bisa diatur setelah event masuk, jadi dijadwalkan setelah uji di produksi.
5. **D1 dibuka kembali**: karena dataset baru bersih, nama event `Lead` boleh dipakai situs (lihat D1, D5 di bawah).

**Risiko akses yang dicatat**: akses mantan developer (repo susant096, kunci/kredensial server) dan aplikasi pihak ketiga yang memegang token ke akun Meta (HALO AI) perlu diinventarisasi dan dicabut/dibatasi. Ini bagian langkah deploy.

---

## 1. Kondisi sekarang

*(Bagian 1 menggambarkan kode `main` dan akun Meta sebelum Fase 0; angka dataset di butir 5 dan 6 berasal dari dataset lama 758391903238163 yang kini ditinggalkan.)*

### 1.1 Event yang terkirim

| Langkah | Event sekarang | Masalah |
|---|---|---|
| Buka halaman program | `ViewContent` saat dimuat, value = harga list [kode: `app/Http/Controllers/CatalogController.php:93-96`] | Baik. Program non-aktif ikut terkirim. Payload dikunci `ProgramViewTest`. |
| Klik "Daftar" | tidak ada | Bisa dibaca dari URL. |
| Buka form `/daftar/{link}` | `Lead` saat **halaman dimuat**, value = harga list [kode: `resources/views/guest/form_daftar_program.blade.php:4-11`] | Salah makna; terkirim ulang tiap reload dan untuk program tutup. |
| Kirim form berhasil | **tidak ada** [kode: `form_daftar_program.blade.php:667-693`] | Momen terpenting funnel buta. |
| Popup Midtrans sukses (di form) | `Purchase`, value = **harga list penuh** [kode: `form_daftar_program.blade.php:694-705`] | Nilai salah bila DP/promo. |
| Halaman bayar `/pay-program/{uuid}` | `InitiateCheckout` saat dimuat, value = harga order [kode: `resources/views/guest/payment.blade.php:11-19`] | Terkirim ulang tiap reload, termasuk order lunas/batal. |
| Popup sukses (di halaman bayar) | `Purchase`, value = harga order tanpa biaya layanan [kode: `payment.blade.php:305-319`] | Nilainya beda dari jalur form. |
| Pembayaran pending (VA) | tidak ada | Kemungkinan undercount besar. |
| Pendaftaran gratis | hanya `Lead` saat form dibuka, lalu `PageView` [kode: `CheckoutController.php:39-46`, `payment.blade.php:6-12`] | Tidak ada konversi untuk program gratis. |
| Landing iklan `/meta/{link}` | `PageView` lalu `CompleteRegistration` tanpa parameter [kode: `resources/views/layouts/meta/fb_ads.blade.php:191`] | Salah makna; bisa terkirim walau validasi gagal. |

Tidak ada `eventID`, tidak ada Conversions API (CAPI), tidak ada banner persetujuan [kode]. Tipe `value` tidak seragam: ViewContent `(float)`, Lead/InitiateCheckout string desimal (`'1250000.00'`), Purchase angka literal JS [kode].

### 1.2 Temuan utama

1. **Purchase hanya dari browser, hanya saat popup memanggil `onSuccess`** [kode]. Kanal bayar hanya transfer bank (VA) dan QRIS. Untuk VA, Snap umumnya memanggil `onPending` dan pembayar menyelesaikan di aplikasi bank, jadi Purchase tak terkirim **[dugaan: uji sandbox, MP-0.4]**. Akun Meta mengonfirmasi: **0 Purchase dalam 27 hari**.
2. **Nilai konversi tidak seragam**: harga list (Lead, Purchase form), `pesan_programs.harga` (InitiateCheckout, Purchase halaman bayar), sedangkan Midtrans menagih harga + biaya layanan [kode].
3. **Pendaftaran gratis tidak punya event konversi** [kode].
4. **`/meta/{link}`**: fetch di `fb_ads.blade.php:175-181` tak mengirim header JSON, sehingga validasi gagal berujung redirect 302 yang diikuti fetch menjadi 200; modal "Berhasil" tampil dan `CompleteRegistration` terkirim walau lead tak tersimpan [kode; belum diuji di browser]. Tombol baru dinonaktifkan setelah sukses, jadi klik ganda = lead ganda.
5. **Akun Meta**: dari 13 dataset hanya **"Trilogika Edutama Web" (758391903238163)** yang menembak. 299 event dalam 26 hari: `Lead` 157, `ViewContent` 106, `PageView` 36; tidak ada `InitiateCheckout`/`Purchase`/`CompleteRegistration`. `Lead`: **semua dari server, 0 dari browser**; EMQ 2,5/10 (hanya `external_id` dan `country`). `ViewContent`: 49 browser + 57 **server**. PageView/ViewContent EMQ 6,1. Automatic Advanced Matching mati. Dua event dari `http://127.0.0.1/` mencemari dataset produksi. Dua ad set aktif dioptimasi ke ViewContent; tidak ada yang ke Lead. Lead 7-16 Nov: 118 event, lalu 0-8 per hari. Dataset lain bernama per program/kampanye (mis. ASKOM DESWIS, bootcamp) konsisten dengan fitur `programs.meta_pixel_id`.
6. **Ketidakcocokan kode vs akun yang harus dijelaskan dulu**: repo **tidak punya kode CAPI** (dibuktikan lewat grep dan riwayat git), padahal Lead dan sebagian ViewContent datang dari server. Sebaliknya, kode `main` mengirim Lead dari **browser** tiap `/daftar` dibuka, tetapi akun mencatat 0 Lead browser. Penjelasan yang mungkin: (a) produksi menjalankan commit lain, (b) `/daftar` memakai pixel program ke dataset lain, (c) pendaftar dominan datang lewat WhatsApp/jalur lain, (d) ad-blocker, (e) ada otomasi/CRM/server-side tagging yang mengirim event. Ini menentukan apakah menambah CAPI sendiri akan menggandakan event. **Tugas MP-0.1 dan MP-0.2, dikerjakan sebelum menulis kode CAPI.**
7. **Konfigurasi**: `META_PIXEL_ENABLED=false` hanya mematikan pixel global; pixel per program tetap menembak [kode: `app/Helpers/MetaPixelHelper.php:183-185`]. Layout `/meta` (`resources/views/layouts/meta.blade.php:20-34`) memuat pixel tanpa cek config sama sekali. Satu halaman hanya memuat satu pixel. `PageView` tidak dikirim di halaman yang punya event kustom: `/program`, `/daftar`, `/pay-program` berbayar, halaman kategori/artikel-list/galeri (Search), kontak (Contact), artikel (ViewContent) [kode: `components/tracking/meta-pixel.blade.php:41-46`]; enam halaman lain (home dll.) sudah menyetel PageView manual, jadi perbaikan global akan menggandakan PageView di sana.
8. **Pembayaran lunas**: ada 6 jalur (webhook, `/pay-success`, cron `payments:sync-pending`, buka detail admin, jalur gratis di `CreateRegistration`, edit manual admin) dan semuanya lewat Eloquent `save()`, sehingga hanya `PesanProgramObserver::saved` yang menangkap semuanya [kode, terverifikasi]. Observer berjalan **di dalam transaksi DB pada 5 dari 6 jalur**; edit manual admin di luar transaksi. `saved` terpanggil pada **setiap** save (termasuk `payment_synced_at`, `promoteToAlumni`, toggle cashback), bukan hanya saat status berubah.
9. **Server**: `QUEUE_CONNECTION=sync`, tak ada tabel `jobs`, hanya cron `schedule:run`; `TRUSTED_PROXIES` kosong secara bawaan (di balik proxy/CDN `$request->ip()` bisa IP proxy) [kode].
10. **Privasi**: tidak ada banner/persetujuan; kebijakan privasi (`resources/views/guest/privacy-policy.blade.php`, satu-satunya yang terhubung ke route) menyebut Meta **hanya sebagai penyedia WhatsApp**, cookie "yang diperlukan", dan tidak mengungkap Pixel/CAPI/pelacakan iklan; checkbox persetujuan form sudah tercentang sejak awal dan tak menyebut pelacakan [kode]. Tag Google Ads juga menembakkan konversi dengan `order_id` [kode: `header.blade.php:48-56`]. Ada berkas `resources/views/privacy-policy.blade.php` kedua tanpa route.
11. `docs/meta-pixel-guide.md` dan `quickref` banyak yang usang (pola `session()->flash` tak dibaca komponen; helper `buildEventData`, `trackCustomEvent` tak terpakai) [kode].

### 1.3 Fakta Meta yang dipakai [Meta-docs]
- Deduplikasi browser vs server: `event_name` persis sama dan `event_id` sama, dalam 48 jam. **Dua event browser dengan `eventID` sama tidak didedup oleh Meta.** `event_id` ada di level atas event server, bukan di `custom_data`. Sintaks browser: `fbq('track', 'Purchase', {...}, {eventID: '...'})`.
- `Purchase` wajib `value` + `currency`; `Lead`, `CompleteRegistration`, `InitiateCheckout` tidak wajib `value`. `content_type`/`content_ids` hanya wajib untuk katalog.
- CAPI website: `action_source: 'website'` dan `event_source_url` wajib; `event_time` paling lama 7 hari ke belakang, dan satu event basi dalam satu request bisa menolak seluruh request; semua parameter pelanggan di-hash SHA-256 **kecuali** `client_ip_address`, `client_user_agent`, `fbp`, `fbc`.
- `fbc` = `fb.1.<timestamp ms>.<fbclid>`; `test_event_code` hanya menandai event agar tampil di tab Test Events, **event tetap masuk dataset dan dipakai iklan**, jadi bukan alat memisahkan staging dari produksi.
- Consent: pola resmi `fbq('consent','revoke')` **sebelum** `fbq('init')`, lalu `fbq('consent','grant')` setelah setuju; `revoke` tidak memengaruhi CAPI. Alternatifnya tidak memuat `fbevents.js` sampai setuju.

---

## 2. Keputusan yang dibutuhkan (rekomendasi saya sebagai default)

| # | Keputusan | Rekomendasi | Yang memutuskan |
|---|---|---|---|
| D1 | Peta event konversi **[DISETUJUI 4 Des 2026]** | **Lead untuk semua pendaftaran yang berhasil dikirim (tanpa value)**; **Purchase** untuk berbayar saat lunas; **CompleteRegistration** (tanpa value) untuk gratis sebagai tahap akhir; **InitiateCheckout** saat popup/halaman bayar dibuka (berbayar saja). Alasan: volume nyata kecil (Lead ~5/hari, Purchase 0 sekarang), jadi iklan perlu satu event konversi seragam lintas program gratis/berbayar. Risiko yang diterima: optimasi ke Lead memberi hadiah ke yang tak membayar, jadi Purchase dibaca terpisah sebagai ukuran kualitas. | Manajemen + tim iklan |
| D2 | `value` Purchase **[DISETUJUI 4 Des 2026]** | `pesan_programs.harga` (setelah promo, tanpa biaya layanan Midtrans). DP = nominal DP yang diterima; pelunasan manual admin **tidak** memicu Purchase kedua. | Manajemen + keuangan |
| D3 | Kebijakan pixel | Satu dataset utama untuk semua kampanye baru, tetapi **jangan** kosongkan `programs.meta_pixel_id` sebelum inventarisasi dataset (audiens, custom conversion, ad set yang terikat). `META_PIXEL_ENABLED=false` harus mematikan semuanya, termasuk `/meta`. | Manajemen + tim iklan |
| D4 | Persetujuan dan data pribadi **[DITUNDA oleh pemilik, 4 Des 2026; tetap menjadi syarat G1: CAPI dan data ter-hash tidak boleh aktif sebelum diputuskan. Fase 1 berjalan dengan opsi (b) sebagai default sementara: pemberitahuan di kebijakan privasi + checkbox tidak pra-centang, tanpa banner]** | Keputusan tertulis atas **tiga kategori**: (1) pengenal browser (cookie, event Pixel yang sudah jalan), (2) IP/user agent di server, (3) data ter-hash (email/telepon). Minimal: kebijakan privasi diperbarui, checkbox tidak pra-centang dan menyebut pelacakan iklan, keputusan banner (opt-in atau pemberitahuan), batas retensi. **Keputusan manajemen/hukum, bukan teknis.** | Manajemen + penasihat hukum |
| D5 | Sumber event server yang sudah ada | **[DISEDERHANAKAN]** Dataset baru bersih; pihak ketiga (HALO AI) **tidak** disambungkan ke dataset ini. Bila kelak ingin menyambungkan (mis. `Lead` dari chat WhatsApp), putuskan lebih dulu nama event dan `eventID` agar tak bertabrakan dengan event situs, dan catat pemilik token. | Tim iklan + CS/CRM |
| D6 | Cara kirim server-side | Tabel antrean sendiri (outbox) + command terjadwal tiap menit, bukan queue worker (hosting cPanel). | Developer |
| D7 | Refund/batal setelah Purchase | Purchase tidak ditarik (Meta tak menyediakan penghapusan); dokumentasikan bahwa ROAS sedikit overstated; refund bisa dicatat sebagai custom event dan dikeluarkan dari audiens pembeli. | Manajemen + keuangan |

---

## 3. Fase dan tugas

Estimasi dalam hari kerja developer (kasar); waktu menunggu keputusan, uji sandbox, dan review dihitung terpisah di bagian 6.

### Fase 0: Baseline dan keputusan (1-2 hari kerja + menunggu)

| ID | Tugas | Selesai bila |
|---|---|---|
| MP-0.1 | **[SELESAI 4 Des 2026, lihat bagian 0]** **Verifikasi produksi**: (a) commit yang ter-deploy vs `origin/main`; (b) `.env` produksi (`META_PIXEL_ENABLED`, `META_PIXEL_ID`); (c) `SELECT id, title, meta_pixel_id FROM programs WHERE meta_pixel_id IS NOT NULL AND meta_pixel_id <> '';` dan `SELECT id, link, pixels FROM fb_ads;`; (d) buka `/daftar/{link}` produksi dengan Meta Pixel Helper: dataset mana yang ditembak, apakah Lead browser terkirim; (e) inventarisasi 13 dataset: audiens, custom conversion, ad set yang memakainya | Semua ID dan perilaku produksi tercatat; ID target dipastikan 758391903238163, bukan 1419055293683215 |
| MP-0.2 | **[DIBATALKAN: dataset lama ditinggalkan; kandidat pengirim = HALO AI, tak diverifikasi]** **Cari pengirim event server**: Events Manager > dataset > Overview > klik Lead > Event details (connection method/integration, `action_source`, `event_source_url`) dan Diagnostics; Business Settings > Integrations/Data sources/Partner integrations, Connected apps, System users; Activity history sekitar 21 Okt dan 7 Nov (dataset kedua menerima event server pada 21 Okt; Lead melonjak 7 Nov); cek CRM/WhatsApp/Click-to-WhatsApp, Zapier/Make/n8n, server-side tagging; cocokkan Lead harian dengan `fb_messages` dan `pesan_programs` per hari | Pengirim diketahui atau dinyatakan tidak ditemukan; D5 diputuskan (mencakup Lead **dan** ViewContent/PageView server) |
| MP-0.3 | Putuskan D1-D7 | Tabel keputusan terisi |
| MP-0.4 | Uji sandbox Midtrans: VA/QRIS memanggil `onSuccess` atau `onPending`; apakah `onSuccess` bisa terpanggil dua kali pada token yang sama | Hasil uji tertulis |
| MP-0.5 | **[DIUBAH]** Pisahkan lingkungan: dataset staging **tidak bisa dibuat**, jadi lokal dan staging **mematikan semua pengiriman Meta** (`META_PIXEL_ENABLED=false`, `META_CAPI_ENABLED=false`); verifikasi nyata sekali di produksi (Test Events + Pixel Helper) sebelum iklan menyala | Tak ada lagi event `127.0.0.1` di dataset produksi |
| MP-0.6 | **[a SELESAI 4 Des 2026: domain terverifikasi via DNS TXT; b menunggu event masuk]** Verifikasi domain `trilogikaedutama.id`; atur Aggregated Event Measurement di Events Manager setelah event pertama masuk (aturan prioritas event berubah-ubah; cek langsung) | Status domain dan AEM tercatat |

### Fase 1: Fondasi sisi browser (5-6 hari kerja; bisa rilis tanpa CAPI)

| ID | Tugas | Selesai bila |
|---|---|---|
| MP-1.1 | **[SELESAI di kode, menunggu review dan merge]** **Satu pembangun payload di server** (`MetaPixelHelper`): satu method per event menerima `Program`/`PesanProgram` dan mengeluarkan `content_ids`, `content_type`, `content_name`, `value` **di-cast `(float)`**, `currency`, `eventID`. `eventID` = `{event}:{ID numerik pesanan}` (bukan uuid, karena uuid adalah kunci akses halaman bayar publik). Respons JSON `CheckoutController::store` (cabang berbayar **dan** gratis) membawa objek `meta` `{eventName, eventID, data}` dari pembangun itu, sehingga JS tak menulis ulang nilai. Ganti semua interpolasi `'{{ ... }}'` di dalam `<script>` dengan `@json`. Payload ViewContent tetap persis (dikunci `ProgramViewTest`). | Satu definisi payload di semua jalur; judul ber-`'`, `&`, `\`, newline tak merusak skrip; test memeriksa tipe JSON number |
| MP-1.2 | **[SELESAI di kode]** **Lead** pindah dari "form dimuat" ke "form berhasil dikirim" untuk **semua** program, tanpa value. Form dimuat = `PageView`. Komponen mengirim `PageView` otomatis **hanya bila event bukan PageView** (agar 6 halaman yang sudah menyetel PageView tak ganda). | `/daftar` tanpa submit = 0 Lead; submit sukses = tepat 1 Lead (berbayar maupun gratis) |
| MP-1.3 | **[SELESAI di kode]** **Gratis**: setelah Lead, kirim `CompleteRegistration` (tanpa value) dari objek `meta` respons; tidak ada `Purchase`/`InitiateCheckout` bernilai 0. "Gratis" = `payment_type === 'free'`, bukan harga 0. | Pendaftar gratis menghasilkan 1 Lead + 1 CompleteRegistration |
| MP-1.4 | **[SELESAI di kode]** **Purchase browser**: value = `harga` order, `eventID`, hanya dari `onSuccess`; penjaga sekali-kirim per order di `localStorage`; tombol bayar dinonaktifkan setelah sukses. Catatan: dedup dua event browser **hanya dijaga aplikasi**, bukan Meta. | Satu order = paling banyak satu Purchase browser per perangkat |
| MP-1.5 | **[SELESAI di kode, definisi kedaluwarsa disederhanakan: lihat catatan Fase 1]** **InitiateCheckout**: hanya order `process_*` dan belum kedaluwarsa; sekali per order; dikirim juga saat popup bayar dibuka dari form. **Tetapkan satu definisi kedaluwarsa** (sekarang halaman bayar menghitung mundur 2 jam, sedangkan Snap tak punya `expiry` kustom sehingga berlaku default Midtrans, umumnya 24 jam): rekomendasi set `expiry` eksplisit di Snap dan pakai konstanta yang sama untuk hitung mundur dan penjaga event. | Order lunas/batal/kedaluwarsa tak memicu event |
| MP-1.6 | **[SELESAI di kode]** **Kill-switch dan guard lingkungan**: `META_PIXEL_ENABLED=false` mematikan pixel global, pixel program, **dan layout `/meta`** (satukan layout `/meta` ke komponen pixel atau panggil helper yang sama), termasuk `<noscript>`; `tracking.php` memakai `filter_var`; `APP_ENV` bukan production = pixel/CAPI mati kecuali dataset uji eksplisit. Tulis ulang test `test_pixel_valid_program_dicetak_sebagai_json_string` yang kini mengunci perilaku lama. Selaraskan batas `fb_ads.pixels` (`max:16`) dengan 5-20 digit. | Tes kill-switch hijau di `/daftar`, `/pay-program`, `/meta` |
| MP-1.7 | **[DITURUNKAN: `/meta` tidak dipakai; hanya kill-switch + penjaga `fbq` yang dikerjakan di PR-A]** **Landing `/meta/{link}`**: fetch mengirim `Accept: application/json`; `fbq` hanya bila `response.ok && body.success && !response.redirected`; tombol dinonaktifkan sejak submit dimulai; `CompleteRegistration` -> `Lead` dengan `content_name`; validasi `fb_ads.pixels` (5-20 digit, fallback pixel global); `fbads_id` divalidasi `exists`; slug `sukses` dicadangkan; teks modal "Terima kasih, tim kami akan menghubungi Anda"; dedup lead (unique `fbads_id`+`no_tlp` dalam jendela waktu). `eventID`: tentukan setelah MP-0.2 (browser-only tanpa eventID, atau tambah `event_id`/`fbp`/`fbc` di `fb_messages` dan outbox generik). | Submit tak valid = 0 event + pesan error; klik ganda = 1 lead + 1 event |
| MP-1.8 | **[SELESAI: `tests/Feature/Tracking/MetaPixelPendaftaranTest.php`, 24 test]** Tes: payload tiap event dan tipenya, Lead sekali di dua cabang, PageView tak ganda, kill-switch, pixel global tak valid, halaman kategori, `noscript`, `/meta` non-JSON, judul berkarakter khusus | Suite hijau |
| MP-1.9 | Satukan `docs/meta-pixel-guide.md` + `quickref` menjadi satu sumber yang sesuai kode (peta event, env, cara uji); hapus helper mati atau jadikan satu-satunya pembangun payload | Dokumen sesuai kode |

**Catatan implementasi PR-A (4 Des 2026)**

- **Kontrak respons `store`**: objek `meta` berbentuk `{events: [...], purchase: {...}|null}` (bukan satu objek `{eventName,eventID,data}` seperti tertulis di MP-1.1), karena pendaftaran berbayar butuh Lead + InitiateCheckout (+ payload Purchase) dan yang gratis butuh Lead + CompleteRegistration. `meta` bernilai `null` bila pixel tidak aktif untuk program itu. Halaman bayar menerima `$metaCheckout` dan `$metaPurchase` dari `CheckoutController::pay`.
- **Event dikirim dari JS lewat `window.metaTrack`** (dicetak komponen pixel, selalu ada walau pixel mati, tidak pernah melempar error) dengan penjaga sekali-kirim per `eventID` di localStorage. Dedup dua event browser **hanya dijaga aplikasi** (Meta tidak mendedup sesama event browser).
- **`order_id` (uuid) dihapus dari payload Purchase Meta**; `eventID` memakai ID numerik pesanan.
- **Kedaluwarsa (MP-1.5)**: InitiateCheckout memakai masa berlaku pembayaran yang sama dengan reservasi kuota promo (`config('payment.promo_reservation_hours')`, default 24 jam). **Tidak diubah**: hitung mundur 2 jam di halaman bayar (hanya teks; token Snap tetap berlaku sesuai default Midtrans) dan parameter `expiry` Snap. Ketidaksesuaian ini sudah ada sebelumnya dan perlu keputusan pemilik (2 jam atau 24 jam) sebagai pekerjaan terpisah. Format waktu hitung mundur diperbaiki ke ISO 8601 + zona waktu.
- **Guard lingkungan**: pixel hanya menyala bila `APP_ENV=production` (atau `META_PIXEL_ALLOW_NON_PRODUCTION=true`); `phpunit.xml` mengaktifkannya untuk suite. **Server produksi wajib `APP_ENV=production`** (nilai lain mematikan pixel diam-diam; sebuah peringatan dicatat di log).
- **Layout `/meta`** kini memakai komponen pixel yang sama (kill-switch, validasi, noscript) dan `fbq('track','CompleteRegistration')` dibungkus penjaga `typeof fbq`. Validasi `fb_ads.pixels` menjadi 5-20 digit.
- **Helper mati dihapus**: `buildEventData`, `trackCustomEvent`, `getPixelId`, `isEnabledForProgram`. `docs/meta-pixel-guide.md` dan `quickref` masih menyebutnya dan diperbarui di MP-1.9 (PR-C).
- **Di luar cakupan, dicatat**: (1) nilai konversi tag Google Ads masih memakai harga list di form dan `transaction_id` memakai uuid; (2) Meta Pixel otomatis mengirim URL halaman, sehingga URL `/pay-program/{uuid}` ikut terkirim (uuid = kunci akses publik) terlepas dari payload event, perlu ditimbang di D4/MP-3.1; (3) elemen `#persetujuan-wrapper` tidak ada di form sehingga JS-nya akan error begitu checkbox tidak lagi pra-centang (wajib dibereskan bersama D4 di PR-C); (4) klik ganda cepat pada tombol "Lanjutkan Pembayaran" bisa membuat dua pesanan (sudah ada sebelumnya).

### Fase 2: Conversions API sisi server (7-10 hari kerja; setelah Fase 1 dan D2, D4 (kategori 2), D5)

| ID | Tugas | Selesai bila |
|---|---|---|
| MP-2.1 | Konfigurasi `tracking.meta_pixel.capi`: `META_CAPI_ENABLED` (default `false`), `META_CAPI_ACCESS_TOKEN` (rahasia), `META_CAPI_TEST_EVENT_CODE`, versi API, `META_CAPI_MAX_EVENT_AGE` (default 6 hari). Perbarui `.env.example` (EnvExampleTest hijau). | Fitur mati secara bawaan |
| MP-2.2 | Migrasi: tabel `meta_conversion_events` (`pesan_program_id`, `event_name`, `event_id`, `payload`, `status` termasuk `skipped_consent`, `attempts`, `next_attempt_at`, `sent_at`, `last_error`) dengan **UNIQUE(`pesan_program_id`, `event_name`)**; kolom di `pesan_programs`: `fbp`, `fbc`, `client_ip_address`, `client_user_agent`, `event_source_url` (varchar 512) dan **`ad_consent` + `consented_at`**. Tanpa backfill. | Migrasi jalan di MySQL; tak ada baris untuk pesanan lama |
| MP-2.3 | **Tangkap konteks saat submit** (di PR yang sama dengan pengirim): `_fbp`/`_fbc` masuk `EncryptCookies::$except`; `fbc` dari cookie `_fbc`, bila kosong dibentuk dari `fbclid` yang disimpan di session pada landing pertama (fbclid ada di URL landing, bukan di `/daftar`); aturan form opsional untuk `fbp`/`fbc`; validasi regex, potong UA/URL 512, **tak pernah menggagalkan checkout** (try/catch, simpan null); `event_source_url` kanonik **tanpa uuid**; verifikasi IP asli dan atur `TRUSTED_PROXIES`; simpan `ad_consent` dari pilihan pengguna. | `fbp`/`fbc`/IP/UA tersimpan pada order baru; checkout tak pernah gagal karena konteks |
| MP-2.4 | **Pemicu**: `PesanProgramObserver::saved` -> insert outbox bila: CAPI aktif, pixel valid, dan status **berubah** ke `PAID_STATUSES` (`wasChanged('status')`) atau pesanan baru lunas. Gratis -> `CompleteRegistration`, berbayar -> `Purchase` (value `harga`). Bungkus try/catch + log tanpa PII: **observer tak boleh melempar** (observer berjalan di dalam transaksi pembayaran; exception membatalkan status lunas dan membuat webhook 500). Insert biasa dalam savepoint yang menangkap `UniqueConstraintViolationException`, **bukan** `INSERT IGNORE`. Pelunasan manual DP tak membuat Purchase kedua. Seeder: lewati lewat flag/config (bukan `withoutEvents`, karena itu mematikan event `creating` yang mengisi `uuid`). | Webhook x2 + sync + toggle admin paid/process/paid = tepat 1 event; tabel belum termigrasi tak menggagalkan pembayaran |
| MP-2.5 | **Pengirim**: command `meta:send-pending` (cron tiap menit, `withoutOverlapping(5)`, maks 50 event per run dan ~40 detik), **satu event per request** (event basi tak menolak yang lain), token lewat **header** (bukan query), retry hanya untuk 5xx/429/koneksi, HTTP 400 = gagal permanen, umur event dicek tepat sebelum kirim, `event_time = paid_at ?? updated_at`, `last_error` hanya status HTTP + kode Meta + `fbtrace_id`. Webhook tak pernah 500 karena Meta. | Tes: pesan error tak memuat `access_token` |
| MP-2.6 | **`user_data` ter-hash** (setelah G1): `em` (lowercase+trim), `ph` (digit saja, `08xx` -> `62xx`), `fn`/`ln`, `external_id` (konvensi tertulis, samakan dengan pengirim lama bila dipertahankan), `country=id`. Jangan kirim tanggal lahir, jenis kelamin, alamat. | EMQ Lead/Purchase >= 6 di Test Events |
| MP-2.7 | **Lead server-side**: pemicu terpisah di `store` (bukan observer lunas), `eventID` sama dengan browser. Hanya bila D5 mengizinkan. | Lead tak ganda di Events Manager |
| MP-2.8 | Tes `Http::fake`: idempotensi, DP, gratis, promo 100%, pixel tak valid = `skipped`, kill-switch, consent menolak = `skipped_consent`, event lama dilewati, log tanpa token. **Uji di MySQL staging** (migrasi, UNIQUE komposit, dua webhook paralel; pola ada di `docs/CHECKLIST-TIM.md:177`), karena tes otomatis memakai SQLite. | Suite hijau + checklist MySQL lulus |
| MP-2.9 | Observabilitas: log ringkas hasil kirim, command/halaman admin kecil untuk melihat antrean, **purge outbox 30-90 hari** (payload berisi data ter-hash). | Kegagalan terlihat tanpa membuka database |
| MP-2.10 | Tata kelola token: System User non-kedaluwarsa, pemilik dan jadwal rotasi tertulis | Dicatat di checklist tim |

### Fase 3: Privasi dan persetujuan (2-3 hari kerja + waktu hukum; mulai paralel dengan Fase 1)

| ID | Tugas | Pemilik |
|---|---|---|
| MP-3.1 | Perbarui `resources/views/guest/privacy-policy.blade.php` (yang live): Meta Pixel dan CAPI, **tag Google Ads**, data yang dikirim, retensi, dasar pemrosesan, cara menarik persetujuan; selaraskan bagian 2, 4, 5 yang kini menjanjikan "cookie yang diperlukan" dan tak ada pembagian ke pihak ketiga; tentukan nasib berkas privacy-policy yatim | Manajemen/hukum, dev memasang |
| MP-3.2 | Checkbox persetujuan tidak pra-centang, tautan ke kebijakan, menyebut pelacakan iklan; simpan hasilnya ke `ad_consent` | Dev setelah teks disetujui |
| MP-3.3 | Bila D4 = opt-in: banner; pola `fbq('consent','revoke')` sebelum `init` di **semua** layout (komponen dan `/meta`), `grant` dari callback banner, pilihan disimpan di cookie; `<noscript>` dihapus selama belum ada persetujuan; CAPI melewati event bila `ad_consent = false` | Dev |
| MP-3.4 | Setelah D4 beres: nyalakan Automatic Advanced Matching di Events Manager (langkah manual di akun) | Tim iklan |

### Fase 4: Verifikasi dan go-live (2 hari kerja + minimal 7 hari kalender)

| ID | Tugas | Selesai bila |
|---|---|---|
| MP-4.1 | Staging dengan dataset uji + Meta Pixel Helper + Test Events. Skenario: gratis, QRIS, VA, DP, promo 100%, reload, klik ganda, ad-blocker, `/meta` dengan telepon pendek, **IP klien yang tercatat benar** | Tiap skenario menghasilkan event yang diharapkan, tanpa ganda |
| MP-4.2 | Checklist deploy: **`php artisan migrate` sebelum kode baru naik**, env `META_CAPI_*`, `config:clear` lalu `config:cache`, cron tiap menit hidup, `TRUSTED_PROXIES` | Dokumen checklist diperbarui |
| MP-4.3 | Ukur ulang baseline akun Meta pada 24 jam dan 7 hari: nama event, sumber browser/server, dedup, EMQ. URL lengkap dibaca di Events Manager (API statistik hanya mengembalikan origin) | Dibandingkan dengan bagian 1.2 butir 5 |

### Fase 5: Iklan (setelah G2)

| ID | Tugas | Pemilik |
|---|---|---|
| MP-5.1 | Pindahkan ad set dari optimasi ViewContent ke **Lead**; Purchase dibaca sebagai ukuran kualitas sampai volumenya cukup | Tim iklan |
| MP-5.2 | **Konsolidasi**: sedikit campaign/ad set, targeting luas, agar tiap ad set mendekati pedoman ~50 konversi/minggu **[Meta-docs, umum]**; volume sekarang (Lead 157 dalam 27 hari, 0-8/hari sejak 17 Nov, Purchase 0) tak akan memenuhinya bila anggaran dipecah | Tim iklan |
| MP-5.3 | Audiens: pendaftar, pembeli, lookalike; kecualikan pembeli dari iklan akuisisi | Tim iklan |
| MP-5.4 | Arsipkan dataset tanpa dependensi (hasil MP-0.1e) dan beri nama jelas | Pemilik akun |
| MP-5.5 | Laporan mingguan: pendaftar, pembeli, biaya per pendaftar, ROAS | Tim iklan |

---

## 4. Urutan PR (masing-masing bisa di-merge sendiri)

1. **PR-A**: MP-1.1 sampai MP-1.6 + MP-1.8 (browser, form, pembayaran, gratis, kill-switch)
2. **PR-B**: MP-1.7 (landing `/meta`)
3. **PR-C**: Fase 3 (kebijakan privasi, checkbox, banner) + MP-1.9
4. **PR-D**: MP-2.1 sampai MP-2.5 + MP-2.8 (outbox + **konteks iklan** + Purchase/CompleteRegistration server-side, default mati). Konteks (MP-2.3) ikut PR ini agar event server tidak terkirim tanpa pencocokan.
5. **PR-E**: MP-2.6 + MP-2.7 (data ter-hash dan Lead server) setelah G1 dan D5
6. **PR-F**: MP-2.9 + MP-2.10

## 5. Gerbang

- **G1** (sebelum MP-2.3 aktif di produksi dan sebelum MP-2.6): D4 diputuskan dan kebijakan privasi baru tayang. Catatan: Pixel sudah mengirim data tanpa pemberitahuan **hari ini**, jadi MP-3.1 sebaiknya jalan secepatnya, tidak menunggu Fase 2.
- **G2** (sebelum mengoptimasi iklan ke Lead/Purchase): PR-A dan PR-D live, server event membawa `user_data` valid dan dedup terbukti di Test Events, minimal 7 hari data bersih. Bila ad set mendarat di `/meta`, PR-B juga wajib.
- **G3** (sebelum menaikkan anggaran): Purchase browser+server terdedup di Events Manager dan EMQ Lead >= 6.

## 6. Estimasi

- Inti pekerjaan developer: **14-19 hari kerja** (Fase 0 1-2, Fase 1 5-6, Fase 2 7-10, Fase 3 2-3, Fase 4 2; sebagian paralel).
- Dengan review, uji sandbox Midtrans, uji MySQL staging, dan menunggu keputusan manajemen/hukum: **sekitar 20-25 hari kerja**, ditambah **minimal 7 hari kalender** data bersih sebelum G2.
- JS callback Snap tidak teruji Pest; uji manual di Fase 4 memakan waktu nyata.

## 7. Risiko

| Risiko | Penanganan |
|---|---|
| Event ganda (browser+server, atau dengan pengirim lama) | `eventID` sama (MP-1.1), UNIQUE outbox (MP-2.2), MP-0.2/D5 sebelum CAPI |
| Insert outbox gagal membatalkan pembayaran lunas | Observer tak melempar, early-return bila CAPI mati, migrate sebelum kode (MP-2.4, MP-4.2) |
| Webhook Midtrans 500 karena Meta | Tak ada HTTP di observer/webhook; kirim via command (MP-2.5) |
| Konteks iklan mematahkan checkout (kolom terlalu pendek, strict MySQL) | Validasi + potong + try/catch (MP-2.3), uji MySQL (MP-2.8) |
| Event lama/seeder membanjiri Meta | Tanpa backfill, default mati, umur maksimal 6 hari, flag seeder |
| Salah pilih dataset / memutus audiens lama | MP-0.1, D3, MP-5.4 |
| Token bocor | Header bukan query, log disaring, tes, MP-2.10 |
| IP klien salah (proxy) | `TRUSTED_PROXIES`, MP-4.1 |
| Privasi/persetujuan | G1, Fase 3 |
| Perubahan helper merusak optimasi tanpa terdeteksi | MP-1.8 |
| Refund setelah Purchase | D7 |

## 8. Pertanyaan terbuka

Terjawab di Fase 0 (bagian 0): (1) pixel/commit produksi, (3) `/meta` tak dipakai. Pertanyaan 2 ditutup tanpa jawaban pasti (dataset lama ditinggalkan; kandidat HALO AI). Sisanya:

4. Berapa persen transaksi VA vs QRIS, dan apa kata uji sandbox soal `onSuccess`/`onPending`?
5. Apakah cron tiap menit tersedia di hosting dan `TRUSTED_PROXIES` sudah benar?
6. Apa penyebab lonjakan Lead 7-16 Nov (118) lalu turun: kampanye nyata, uji internal, atau impor?
