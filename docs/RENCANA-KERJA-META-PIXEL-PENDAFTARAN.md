# Rencana Kerja: Integrasi Meta Pixel untuk Alur Pendaftaran

Disusun 4 Des 2026 berdasarkan audit kode `main` (sampai PR #35, 1.106 test hijau) dan pembacaan read-only akun Meta Ads.
Tujuan bisnis: iklan Meta bisa dioptimasi ke **pendaftaran nyata dan pembayaran lunas**, bukan ke kunjungan halaman, dan prosesnya jalan tanpa orang menjaga setiap hari.

Status tiap klaim: **[kode]** = sudah dibaca di repo (file:baris), **[akun Meta]** = dari pembacaan read-only akun, **[dugaan]** = perlu diuji sebelum dipegang.

---

## 1. Kondisi sekarang (ringkas)

### 1.1 Event yang terkirim saat ini

| Langkah pengguna | Event sekarang | Masalah |
|---|---|---|
| Buka halaman program | `ViewContent` saat halaman dimuat, value = harga list [kode: `CatalogController.php:93-96`] | Baik. Program non-aktif ikut terkirim. |
| Klik "Daftar" | tidak ada | Tidak terukur, tapi bisa dibaca dari URL. |
| Buka form `/daftar/{link}` | `Lead` saat **halaman dimuat**, value = harga list [kode: `form_daftar_program.blade.php:4-11`] | Salah makna: Lead dihitung dari pembuka form, bukan dari yang mengirim data. Terkirim ulang tiap reload, juga untuk program tutup. |
| Kirim form berhasil (pesanan terbuat) | **tidak ada** [kode: `form_daftar_program.blade.php:667-693`] | Momen terpenting funnel buta. |
| Popup Midtrans sukses | `Purchase`, value = **harga list penuh** [kode: `form_daftar_program.blade.php:694-705`] | Ikut mencatat harga penuh walau pembeli DP/pakai promo. |
| Halaman bayar `/pay-program/{uuid}` | `InitiateCheckout` saat dimuat, value = harga order [kode: `payment.blade.php:11-19`] | Terkirim lagi tiap reload, termasuk order yang sudah lunas/batal. |
| Popup di halaman bayar sukses | `Purchase`, value = harga order (tanpa biaya layanan) [kode: `payment.blade.php:305-319`] | Nilainya beda dari jalur form. |
| Pembayaran pending (VA/transfer) | **tidak ada** | Kemungkinan besar undercount (lihat 1.2). |
| Pendaftaran gratis (Rp0) | hanya `Lead` saat form dibuka, lalu `PageView` [kode: `CheckoutController.php:39-46`, `payment.blade.php:6-12`] | Tidak ada konversi yang bisa dioptimasi untuk program gratis. |
| Landing iklan `/meta/{link}` | `PageView` lalu `CompleteRegistration` tanpa parameter [kode: `fb_ads.blade.php:191`] | Salah makna (data yang disimpan hanyalah lead), dan bisa terkirim walau validasi server gagal (lihat 1.2). |

Tidak ada `eventID` di satu pun panggilan `fbq`, tidak ada Conversions API, tidak ada banner persetujuan [kode].

### 1.2 Temuan terpenting

1. **Purchase hanya dari browser, hanya saat popup Midtrans memanggil `onSuccess`** [kode]. Channel yang dibuka hanya transfer bank (VA) dan QRIS. Untuk VA, pembayaran biasanya selesai di aplikasi bank setelah popup ditutup, sehingga Purchase tidak pernah terkirim **[dugaan: perlu uji sandbox Midtrans]**. Server baru tahu "lunas" lewat webhook/sync. Jadi yang terhitung hanya sebagian pembeli.
2. **Nilai konversi tidak seragam**: Lead/ViewContent memakai harga list, Purchase form memakai harga list, Purchase halaman bayar memakai `pesan_programs.harga` (setelah promo/DP, tanpa biaya layanan), sedangkan Midtrans menagih harga + biaya layanan [kode].
3. **Pendaftaran gratis tidak punya event konversi sama sekali** [kode].
4. **`/meta/{link}`: `CompleteRegistration` bisa terkirim padahal lead tidak tersimpan**. Fetch di `fb_ads.blade.php:175-181` tidak mengirim header JSON, sehingga validasi gagal membalas redirect 302 yang diikuti fetch menjadi 200, lalu modal "Berhasil" tampil dan event terkirim [kode, terbukti dari perilaku framework, belum diuji di browser]. Tombol baru dinonaktifkan setelah sukses, jadi klik ganda = lead ganda + event ganda.
5. **Akun Meta [akun Meta, 7 Nov–3 Des 2026]**: pixel hidup hanya satu, **"Trilogika Edutama Web" (ID 758391903238163)**, 299 event dalam 26 hari: `Lead` 157, `ViewContent` 106, `PageView` 36. Tidak ada `InitiateCheckout`, `Purchase`, `CompleteRegistration`. `Lead` **100% dari server (Conversions API), 0 dari browser**, kualitas pencocokan (EMQ) 2,5 dari 10 (hanya `external_id` dan `country`). PageView/ViewContent EMQ 6,1. Automatic Advanced Matching mati. Ada pixel kedua bernama mirip, "Trilogika Edutama" (1419055293683215), mati sejak 21 Okt. Dua event dari `127.0.0.1` ikut masuk ke pixel produksi. Belum ada ad set yang dioptimasi ke Lead.
6. **Kejanggalan yang harus dijawab dulu**: repo ini **tidak punya kode Conversions API**, tapi Lead di akun Meta datang dari server. Artinya ada sumber lain yang mengirim (kemungkinan CRM/WhatsApp tool/integrasi lain). Kalau kita menambah Lead server-side tanpa tahu ini, Lead bisa terhitung ganda. Ini tugas MP-0.2.
7. **Konfigurasi**: `META_PIXEL_ENABLED=false` hanya mematikan pixel global; pixel per program (`programs.meta_pixel_id`) tetap menembak [kode: `MetaPixelHelper.php:183-185`]. Satu halaman hanya memuat satu pixel (program ATAU global). `PageView` tidak dikirim di halaman yang punya event kustom (`/program`, `/daftar`, `/pay-program`).
8. **Server/antrean**: `QUEUE_CONNECTION=sync`, tidak ada tabel jobs/worker; hanya cron `schedule:run` [kode: `.env.example:63`, `Kernel.php:17`]. Status "lunas" bisa terjadi lewat 6 jalur (webhook, `/pay-success`, cron `payments:sync-pending`, buka detail admin, jalur gratis di `CreateRegistration`, edit manual admin) dan hanya `PesanProgramObserver::saved` yang menangkap semuanya, tapi observer itu berjalan **di dalam transaksi DB** [kode].
9. **Privasi**: tidak ada banner persetujuan; kebijakan privasi tidak menyebut Meta Pixel/iklan; checkbox persetujuan form pendaftaran sudah tercentang sejak awal dan tidak menyebut pelacakan [kode].
10. Dokumen `docs/meta-pixel-guide.md` dan `quickref` banyak yang usang (pola `session()->flash` tidak dibaca komponen, helper `buildEventData` tidak terpakai) [kode].

---

## 2. Keputusan yang dibutuhkan (rekomendasi saya sebagai default)

| # | Keputusan | Rekomendasi | Yang memutuskan |
|---|---|---|---|
| D1 | Event konversi utama | **Berbayar: `Lead` (form berhasil dikirim) lalu `Purchase` (lunas). Gratis: `CompleteRegistration` (tanpa value).** Optimasi iklan program berbayar ke `Purchase` bila volumenya cukup, kalau belum ke `Lead`. | Manajemen + tim iklan |
| D2 | `value` pada Purchase | `pesan_programs.harga` (setelah promo, tanpa biaya layanan Midtrans). Untuk DP = nominal DP yang diterima, dan pelunasan manual admin **tidak** memicu Purchase kedua. Alasan: biaya layanan hanya pass-through dan menggelembungkan ROAS; hanya kolom ini yang cocok dengan uang masuk. | Manajemen + keuangan |
| D3 | Kebijakan pixel | **Satu dataset: "Trilogika Edutama Web" (758391903238163) untuk semua program.** `programs.meta_pixel_id` dikosongkan kecuali ada alasan tertulis. `META_PIXEL_ENABLED=false` harus mematikan semuanya. | Manajemen + tim iklan |
| D4 | Persetujuan dan data pribadi | Minimal sebelum data pribadi ter-hash dikirim ke Meta: kebijakan privasi diperbarui, checkbox persetujuan tidak pra-centang dan menyebut pelacakan iklan, dan keputusan banner (opt-in atau pemberitahuan). **Ini keputusan manajemen/hukum, bukan teknis.** | Manajemen + penasihat hukum |
| D5 | Sumber event server yang ada sekarang | Cari tahu siapa pengirimnya (MP-0.2), lalu putuskan: diganti oleh kode kita, atau dibiarkan dan kita tidak mengirim Lead server-side. | Tim iklan + CS/CRM |
| D6 | Pengiriman server-side | Tabel antrean sendiri ("outbox") + command terjadwal tiap menit (cron sudah wajib per README), bukan queue worker. | Developer |

---

## 3. Fase dan tugas

Estimasi dalam hari kerja developer, perkiraan kasar.

### Fase 0: Baseline dan keputusan (tanpa kode, 1-2 hari)

| ID | Tugas | Selesai bila | Pemilik |
|---|---|---|---|
| MP-0.1 | Pastikan Pixel ID target dan isi produksi: `META_PIXEL_ID` di `.env`, lalu jalankan `SELECT id, title, meta_pixel_id FROM programs WHERE meta_pixel_id IS NOT NULL AND meta_pixel_id <> '';` dan `SELECT id, link, pixels FROM fb_ads;` | Semua mengarah ke 758391903238163, bukan 1419055293683215. Hasil dicatat. | Dev + iklan |
| MP-0.2 | Cari sumber `Lead` server-side di pixel (157 event) | Pengirimnya diketahui dan D5 diputuskan | Iklan + CS |
| MP-0.3 | Putuskan D1-D5 | Tabel keputusan di atas terisi | Manajemen |
| MP-0.4 | Uji sandbox Midtrans: apakah VA/QRIS memanggil `onSuccess` atau `onPending`, dan apakah `onSuccess` bisa terpanggil dua kali | Hasil uji tertulis (menentukan seberapa besar undercount) | Dev |
| MP-0.5 | Pisahkan lingkungan: lokal/staging tidak boleh memakai pixel produksi (cukup kosongkan `META_PIXEL_ID` di lokal; pakai Test Event Code di staging) | Tidak ada lagi event `127.0.0.1` di pixel | Dev |

### Fase 1: Fondasi sisi browser (3-4 hari, PR kecil, bisa rilis tanpa Conversions API)

Hasilnya sudah langsung memperbaiki data iklan.

| ID | Tugas | Selesai bila |
|---|---|---|
| MP-1.1 | **Satu pembangun payload di server** (`MetaPixelHelper`): satu method per event (`Lead`, `InitiateCheckout`, `Purchase`, `CompleteRegistration`) menerima `Program`/`PesanProgram`, mengeluarkan `content_ids`, `content_type`, `content_name`, `value` (float), `currency`, dan `eventID`. Format `eventID`: `{event}:{uuid order}` (untuk `/meta`: UUID dari klien). Hapus nilai yang ditulis tangan di dua blade; ganti interpolasi `'{{ $program->title }}'` di `<script>` dengan `@json`. | Payload sama di semua jalur; judul ber-`'`, `&`, `\`, atau newline tidak merusak skrip; test mengunci payload |
| MP-1.2 | Pindahkan `Lead` dari "halaman form dimuat" ke "form berhasil dikirim" (di cabang sukses respons `store`). Halaman form cukup mengirim `PageView`. Perbaiki `PageView` agar tetap terkirim di halaman yang punya event kustom. | `/daftar` tanpa submit = 0 Lead; submit sukses = tepat 1 Lead |
| MP-1.3 | Pendaftaran gratis: respons JSON `store` (cabang `free`) membawa `order_id`; kirim `CompleteRegistration` (tanpa value) sebelum redirect. Tidak ada `Purchase`/`InitiateCheckout` bernilai 0. | Pendaftar gratis terhitung sekali |
| MP-1.4 | `Purchase` browser: satu definisi (`value = harga order`, `eventID`), hanya dari `onSuccess`, dengan penjaga sekali-kirim per uuid (`sessionStorage`), tombol bayar dinonaktifkan setelah sukses | Satu order = paling banyak satu Purchase browser |
| MP-1.5 | `InitiateCheckout`: hanya untuk order status `process_*` dan belum kedaluwarsa, sekali per order (tidak terkirim ulang saat reload), dikirim juga saat popup bayar dibuka dari form | Order lunas/batal tidak memicu event |
| MP-1.6 | Kill-switch: `META_PIXEL_ENABLED=false` mematikan pixel global **dan** per program (sesuai D3); `tracking.php` memakai `filter_var` untuk boolean | Tes kill-switch hijau |
| MP-1.7 | Landing `/meta/{link}`: fetch mengirim `Accept: application/json`; `fbq` hanya bila `response.ok && body.success`; tombol dinonaktifkan sejak submit dimulai; ganti `CompleteRegistration` jadi `Lead` dengan `content_name`, `eventID`; validasi `fb_ads.pixels` (5-20 digit, fallback pixel global); `fbads_id` divalidasi `exists`; slug `sukses` dicadangkan; teks modal jadi "Terima kasih, tim kami akan menghubungi Anda" | Submit tidak valid = 0 event + pesan error; klik ganda = 1 lead + 1 event |
| MP-1.8 | Tes: payload tiap event, kill-switch, pixel global tidak valid, halaman kategori, `noscript`, jalur `/meta` non-JSON, judul berkarakter khusus | Suite hijau |
| MP-1.9 | Rapikan `docs/meta-pixel-*.md` jadi satu sumber kebenaran yang sesuai kode (peta event, env, cara uji); hapus helper mati atau jadikan satu-satunya pembangun payload | Dokumen sesuai kode |

### Fase 2: Conversions API di sisi server (5-7 hari, setelah Fase 1 dan keputusan D2/D4/D5)

Ini yang menutup undercount VA/transfer dan menaikkan kualitas pencocokan.

| ID | Tugas | Selesai bila |
|---|---|---|
| MP-2.1 | Konfigurasi `tracking.meta_pixel.capi`: `META_CAPI_ENABLED` (default `false`), `META_CAPI_ACCESS_TOKEN` (rahasia, tidak boleh masuk log), `META_CAPI_TEST_EVENT_CODE`, versi API, batas umur event. Perbarui `.env.example` (EnvExampleTest tetap hijau). | Fitur mati secara bawaan |
| MP-2.2 | Migrasi: tabel `meta_conversion_events` (`pesan_program_id`, `event_name`, `event_id`, `payload`, `status`, `attempts`, `next_attempt_at`, `sent_at`, `last_error`) dengan **UNIQUE(pesan_program_id, event_name)**; kolom konteks di `pesan_programs` (`fbp`, `fbc`, `client_ip_address`, `client_user_agent`, `event_source_url`). Tidak ada backfill pesanan lama. | Migrasi jalan di MySQL, tidak membuat event untuk pesanan lama |
| MP-2.3 | Tangkap konteks saat submit: `CheckoutController::store` -> DTO baru -> `CreateRegistration`. Tambahkan `_fbp`, `_fbc` ke `EncryptCookies::$except`. Hidden field `fbclid` di form. | `fbp`/`fbc` tersimpan pada order baru |
| MP-2.4 | **Pemicu tunggal**: `PesanProgramObserver::saved` memasukkan baris outbox (hanya `insertOrIgnore`, tanpa HTTP) bila status ada di `PAID_STATUSES`: gratis -> `CompleteRegistration`, berbayar -> `Purchase` (value = `harga`). Pelunasan manual DP -> tidak ada Purchase kedua. Seeder memakai `withoutEvents`. | Webhook x2 + sync + admin toggle paid/process/paid = tepat 1 event |
| MP-2.5 | Command `meta:send-pending` (cron tiap menit, `withoutOverlapping`, `Http::timeout()->retry()`, backoff), pilih dataset dari `MetaPixelHelper`, lewati bila pixel tidak valid, `event_time = paid_at ?? updated_at`, lewati event terlalu tua, catat error tanpa PII/token. Tidak pernah melempar exception ke webhook. | Webhook Midtrans tidak pernah 500 karena Meta |
| MP-2.6 | Pembangun `user_data` ter-hash: email (lowercase+trim), telepon (digit saja, `08xx` -> `62xx`), nama (pecah), `external_id`, plus `fbp`/`fbc`/IP/user agent apa adanya. Hanya aktif setelah D4 selesai. | EMQ `Lead`/`Purchase` naik (target >= 6) |
| MP-2.7 | `Lead` server-side di submit sukses dengan `eventID` yang sama dengan browser, **hanya bila D5 memutuskan begitu** | Lead tidak terhitung ganda di Events Manager |
| MP-2.8 | Tes (`Http::fake`): idempotensi, DP, gratis, promo 100%, pixel tidak valid = skipped, kill-switch, token tidak muncul di log, event lama dilewati | Suite hijau |
| MP-2.9 | Observabilitas: log ringkas hasil kirim (jumlah terkirim/gagal, `fbtrace_id`) dan command/halaman admin kecil untuk melihat antrean | Kegagalan terlihat tanpa membuka database |

### Fase 3: Privasi dan persetujuan (2-3 hari, paralel dengan Fase 1; wajib selesai sebelum MP-2.6)

| ID | Tugas | Pemilik |
|---|---|---|
| MP-3.1 | Teks kebijakan privasi baru (Meta Pixel, Conversions API, data yang dikirim, dasar pemrosesan, cara menarik persetujuan) dan tanggal pembaruan | Manajemen/hukum, dev memasang |
| MP-3.2 | Checkbox persetujuan form: tidak pra-centang, tautan ke kebijakan privasi, menyebut pelacakan iklan | Dev setelah teks disetujui |
| MP-3.3 | Bila D4 = opt-in: banner persetujuan; pixel dimuat dan `fbq('consent','grant')` hanya setelah setuju; CAPI menahan event untuk pengguna yang menolak | Dev |
| MP-3.4 | Setelah D4 beres: nyalakan Automatic Advanced Matching di Events Manager (langkah manual di akun) | Tim iklan |

### Fase 4: Verifikasi dan go-live (2 hari)

| ID | Tugas | Selesai bila |
|---|---|---|
| MP-4.1 | Staging + Test Event Code + Meta Pixel Helper. Skenario: gratis, QRIS, VA, DP, promo 100%, reload, klik ganda, ad-blocker aktif, `/meta` dengan nomor telepon pendek | Setiap skenario menghasilkan event yang diharapkan, tanpa ganda |
| MP-4.2 | Checklist deploy: env (`META_CAPI_*`), `php artisan config:clear` lalu `config:cache`, `migrate`, pastikan cron tiap menit jalan | Dokumen checklist diperbarui |
| MP-4.3 | Ukur ulang baseline akun Meta pada 24 jam dan 7 hari: nama event, sumber browser/server, deduplikasi, EMQ, URL, tidak ada event lokal | Hasil dibandingkan dengan angka di bagian 1.2 |

### Fase 5: Iklan (setelah gerbang G2)

| ID | Tugas | Pemilik |
|---|---|---|
| MP-5.1 | Pindahkan ad set dari optimasi `ViewContent` ke `Lead` (atau `Purchase` bila volume cukup) | Tim iklan |
| MP-5.2 | Audiens: pendaftar, pembeli, lookalike; pengecualian pembeli dari iklan akuisisi | Tim iklan |
| MP-5.3 | Arsipkan pixel tidak terpakai dan beri nama jelas supaya tidak salah pilih ID | Pemilik akun |
| MP-5.4 | Laporan mingguan: pendaftar, pembeli, biaya per pendaftar, ROAS | Tim iklan |

---

## 4. Urutan PR yang disarankan (masing-masing bisa di-merge sendiri)

1. **PR-A**: Fase 1 MP-1.1 sampai MP-1.6 + MP-1.8 (browser, form, pembayaran, gratis, kill-switch)
2. **PR-B**: MP-1.7 (landing `/meta`)
3. **PR-C**: Fase 3 (kebijakan privasi, checkbox, banner) dan MP-1.9 (dokumen)
4. **PR-D**: MP-2.1 sampai MP-2.5 + MP-2.8 (infrastruktur outbox + Purchase/CompleteRegistration server-side, default mati)
5. **PR-E**: MP-2.3 + MP-2.6 + MP-2.7 (konteks iklan, data ter-hash, Lead server) setelah D4/D5
6. **PR-F**: MP-2.9 (observabilitas)

## 5. Gerbang (jangan dilewati)

- **G1**: sebelum data pribadi ter-hash dikirim (MP-2.6): D4 diputuskan dan kebijakan privasi baru sudah tayang.
- **G2**: sebelum mengoptimasi iklan ke Lead/Purchase: PR-A dan PR-D live, Test Events lulus, minimal 7 hari data bersih.
- **G3**: sebelum menaikkan anggaran: Purchase browser+server terdeduplikasi di Events Manager dan EMQ Lead >= 6. Pedoman umum Meta: sekitar 50 konversi per ad set per minggu agar fase belajar stabil **[dugaan, cek dokumentasi Meta terkini]**.

## 6. Risiko utama

| Risiko | Penanganan |
|---|---|
| Purchase terhitung ganda (browser + server) | `eventID` sama di kedua sisi (MP-1.1), UNIQUE di outbox (MP-2.2), penjaga `sessionStorage` (MP-1.4) |
| Webhook Midtrans gagal karena Meta lambat/error | Tidak ada HTTP di observer atau webhook; kirim lewat command terpisah (MP-2.4/2.5) |
| Event dari data lama/seeder membanjiri Meta | Tanpa backfill, `META_CAPI_ENABLED=false` default, seeder `withoutEvents`, batas umur event |
| Lead terhitung ganda dengan sumber server yang tidak dikenal | MP-0.2 sebelum MP-2.7 |
| Salah pilih pixel ID | MP-0.1, MP-5.3 |
| Persetujuan/privasi | G1, Fase 3 |
| Perubahan helper merusak optimasi tanpa terdeteksi | Tes payload per event (MP-1.8) |

## 7. Pertanyaan yang masih terbuka

1. Berapa nilai `META_PIXEL_ID` produksi dan isi `programs.meta_pixel_id` / `fb_ads.pixels`?
2. Siapa pengirim `Lead` server-side di pixel sekarang, dan dari mana?
3. Apakah iklan `/meta/{link}` masih dipakai, dan apakah pixel-nya sama dengan pixel utama? (CompleteRegistration dari `/meta` tidak muncul di akun Meta.)
4. Di data produksi, berapa persen transaksi VA vs QRIS?
5. Apakah hosting cPanel mengizinkan cron tiap menit (README mewajibkannya)?
6. Lonjakan Lead 7-16 Nov (118 event) lalu turun: kampanye nyata, uji internal, atau impor?
