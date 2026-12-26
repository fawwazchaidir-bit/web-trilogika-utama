# Notification URL Midtrans dipakai bersama LMS

Dokumen ini untuk developer dan operator website utama. Bagian 1 sampai 3 menjelaskan perilaku endpoint notifikasi sekarang (kode di PR yang memuat berkas ini). Bagian 4 sampai 6 adalah langkah **cek yang dijalankan di server produksi dan dashboard Midtrans**: agen kode tidak punya akses ke database produksi maupun dashboard Midtrans, jadi bagian itu **belum dijalankan** dan tidak ada hasilnya di sini.

## 1. Latar

*Payment notification URL* di dashboard Midtrans **Production** kini berisi dua alamat dipisah koma:

```
https://trilogikaedutama.id/api/payments/midtrans/notification,https://lms.trilogikaedutama.id/api/midtrans/callback
```

Akibatnya setiap notifikasi pembayaran LMS juga dikirim ke website utama (dan sebaliknya: notifikasi pesanan website juga dikirim ke LMS). Kode pesanan LMS selalu berawalan `TRX-` atau `BDL-`. Kode pesanan website adalah UUID (`CreateRegistration`: `order_id = uuid`), jadi tidak mungkin berawalan itu (T, R, X, L bukan karakter heksadesimal).

**Jangan menimpa kolom itu.** Di Production kolom *Payment notification URL* berisi dua alamat dipisah koma; menambah atau mengubah alamat website berarti mengedit bagiannya saja tanpa menghapus alamat LMS (atau sebaliknya).

**Belum terverifikasi:** dukungan beberapa alamat dipisah koma pada isian dashboard belum dipastikan (menurut catatan di `docs/LOG-DEPLOY-PRODUKSI.md`, entri 26 Des 2026 pagi, cara resmi untuk banyak alamat adalah header per transaksi `X-Append-Notification` atau `X-Override-Notification`). Hasil *View notification history* (bagian 6) sekaligus verifikasinya: bila alamat website tidak muncul di riwayat sebuah transaksi, dashboard tidak mengirim ke alamat itu dan langkah di log deploy (satu alamat di dashboard plus header dari LMS) yang berlaku. Riwayat sapuan pesanan menunggu di produksi (26 Des 2026) ada di log yang sama.

Sebelum ini kolom notifikasi di dashboard kosong, jadi website utama **tidak pernah menerima notifikasi otomatis**: status lunas hanya datang dari (a) panggilan browser peserta setelah popup Midtrans selesai (`CheckoutController::success`), (b) admin yang membuka detail pesanan yang masih menunggu (`PesanProgramController`), dan (c) cron `payments:sync-pending` tiap 10 menit. Cron web utama baru terpasang pada **24 Des 2026** (lihat `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md`, A-0.3), jadi sebelum itu jalur (c) tidak ada sama sekali. Bagian 4 memeriksa apakah ada pesanan yang tertinggal karena itu.

## 2. Perilaku endpoint `POST /api/payments/midtrans/notification`

Urutan keputusan (`MidtransNotificationController`):

| # | Kondisi | Jawaban | Menyentuh database? | Memanggil API Midtrans? |
|---|---|---|---|---|
| 1 | Tanda tangan salah, kosong, atau server key belum diisi | **403** `Invalid signature` | tidak | tidak |
| 2 | Tanda tangan sah dan kode berawalan `TRX-` atau `BDL-` (kode LMS) | **200** `{"message":"ignored: not a web order"}` | **tidak** (tanpa kueri ke `pesan_programs`) | **tidak** |
| 3 | Tanda tangan sah, kode lain yang tidak ada di `pesan_programs` | **200** `{"message":"Order not found, ignored"}` | hanya pencarian | tidak |
| 4 | Tanda tangan sah, pesanan website | status diambil ulang dari API Midtrans (`sync`): `200` `{"message":"OK","result":"..."}`, atau `503` bila Midtrans error (agar dicoba ulang) | ya | ya |

Tanda tangan = `SHA512(order_id + status_code + gross_amount + server key)`. Pemeriksaannya **mendahului** semua cabang, jadi notifikasi berkode LMS yang tanda tangannya salah tetap 403. Awalan dicocokkan **persis dan peka huruf besar-kecil** (`TRX-`, `BDL-`).

Catatan penting:

- **Kode di `main` sebelum perubahan ini sudah membalas 200** untuk kode LMS (cabang nomor 3, tanpa memanggil API Midtrans); yang berubah adalah pesannya, bahwa pencarian pesanan dilewati, dan bahwa kontraknya kini eksplisit dan bertes. Jadi menyalakan alamat bersama itu tidak membuat Midtrans mengirim ulang notifikasi LMS ke website, juga pada kode yang belum ter-deploy.
- **Server key harus sama dengan LMS.** Tanda tangan dihitung dengan server key akun Midtrans yang sama (satu dashboard berarti satu akun). Bila suatu saat LMS memakai server key lain, notifikasinya akan dijawab 403 di website dan Midtrans akan mengirim ulang. Gejalanya: lonjakan peringatan `Midtrans notification: signature tidak valid` di `storage/logs/laravel-*.log` (level warning, tersimpan di produksi).
- **Timbal balik di sisi LMS (di luar repo ini):** notifikasi pesanan website (kode UUID) juga masuk ke `lms.../api/midtrans/callback`. Endpoint LMS wajib menjawab 200 untuk kode yang bukan miliknya, dengan alasan yang sama (non-2xx membuat Midtrans mengirim ulang). Pastikan dengan tim LMS.
- **Throttle:** rute ini dibatasi `throttle:600,1` (600 permintaan per menit per IP; kuncinya IP asal, jadi semua notifikasi Midtrans berbagi satu jatah, termasuk notifikasi LMS dan yang berujung 403). Itu longgar untuk volume sekarang; bila terlampaui jawabannya 429 dan Midtrans mengirim ulang. Pantau 429 di riwayat notifikasi (bagian 6).
- Log `Midtrans notification: bukan pesanan website ...` bertingkat **info**; dengan `LOG_LEVEL=warning` (bawaan `.env.example`) tidak tersimpan di produksi. Bukti jawaban 200 ada di dashboard Midtrans (bagian 6), bukan di log.
- **Batasan lama, tidak diubah di sini:** `order_id` (atau `signature_key`, `gross_amount`, `status_code`) bertipe array pada body JSON menghasilkan galat 500 di `MidtransPaymentService::isValidSignature` sebelum cabang apa pun tercapai. Notifikasi Midtrans yang sah tidak pernah berbentuk itu, dan berkas itu bagian jalur uang yang tidak disentuh PR ini.

## 3. Yang diuji di kode

`tests/Feature/Payment/MidtransNotificationBersamaLmsTest.php`: kode LMS bertanda tangan sah dijawab 200 dengan pesan di atas, **nol kueri database**, data pesanan, pembayaran, dan log aktivitas tidak berubah, API Midtrans (`fetchStatus`, `sync`, `apply`) tidak dipanggil; tanda tangan salah, kosong, milik kode lain, nominal diubah, atau server key kosong tetap 403; pesanan website tetap diproses; kode non-LMS dan huruf kecil (`trx-...`) tetap `Order not found, ignored`; awalan LMS tidak bisa bentrok dengan UUID.

## 4. Cek pesanan yang menunggu pembayaran (dijalankan di server produksi)

Tujuannya: memastikan tidak ada pesanan yang **sudah lunas di Midtrans tetapi masih menunggu pembayaran di website**.

**Mengapa mungkin ada.** `payments:sync-pending` hanya memeriksa pesanan yang dibuat dalam `MIDTRANS_RECONCILE_LOOKBACK_HOURS` terakhir (bawaan **72 jam**), paling banyak 200 per putaran, anggaran 240 detik per putaran, dan hanya sejak cron terpasang (24 Des 2026). Pesanan yang lebih tua dari jendela itu dan masih menunggu tidak pernah diperiksa. Dikecualikan juga pesanan gratis dan manual, yang sudah dihapus-lunak, dan yang sudah punya baris pembayaran Midtrans (lihat tabel "Seleksi" di A-0.3).

Prosedur baku dan kueri hanya-baca yang **sudah divalidasi di MariaDB terhadap `SyncPendingPayments`** ada di `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` bagian **A-0.3**; langkah berikut memakainya dan tidak menduplikasi SQL.

1. **Pastikan cron berjalan:** `php artisan app:cek-jadwal --periksa` (kode keluar 1 bila `payments:sync-pending` belum pernah berjalan atau sudah lebih dari 15 menit). Perbaiki cron dulu bila gagal; sapuan di bawah tidak menggantikannya.
2. **Pemeriksaan data kode LMS (sekali):** `SELECT COUNT(*) FROM pesan_programs WHERE order_id LIKE 'TRX-%' OR order_id LIKE 'BDL-%';` harus **0**. Bila tidak 0, ada pesanan website berkode LMS yang kini diabaikan oleh endpoint ini: hentikan dan laporkan ke developer sebelum melanjutkan.
3. **Catat dulu sebelum menyapu (A-0.3 langkah (a)).** Jalankan kueri (a) di A-0.3 dengan `@jendela_jam` diubah ke jangkauan sapuan (mis. `2160` untuk 90 hari) dan simpan angka serta daftar `order_id`. Untuk sapuan besar, pastikan ada cadangan database terbaru: status `canceled` hasil sapuan tidak menyimpan status sebelumnya.
4. **Sapu** (menulis data, sama dengan yang dilakukan cron; **tidak ada `--dry-run`**), dengan `--hours` mencakup pesanan tertua dari langkah 3:

   ```bash
   php artisan payments:sync-pending --hours=2160 --limit=200
   ```

   Ulangi **perintah yang sama** sampai sapuan lengkap, yaitu keluarannya tidak memuat baris `Anggaran waktu ... habis`, `DIHENTIKAN LEBIH AWAL`, atau `SEMUA ... gagal`, `Dicek: N` kurang dari `--limit`, dan exit code 0 (aturan yang sama dengan butir "Sapu pesanan pending lama" di `docs/CHECKLIST-TIM.md`). Pesanan yang sudah dicek pindah ke belakang antrean, jadi tiap putaran maju. Sapuan dengan `--hours` **tidak dilanjutkan cron**. Salin keluaran tiap putaran ke catatan: keluaran tidak disimpan di tempat lain.

   **Pesanan yang gagal dicek (`error`) ikut ditandai `payment_synced_at = sekarang`** supaya pindah ke belakang antrean. Jadi kueri "belum disinkronkan" saja tidak membuktikan semua pesanan dijawab Midtrans: jumlahkan kunci `error` dari **semua** putaran; harus 0 (atau ulangi sampai tidak ada `error`).
5. **Baca keluaran** (satu baris: `Dicek: N pesanan. {"paid":x,"pending":y,...}`):

   | Kunci | Arti | Tindakan |
   |---|---|---|
   | `paid` | Midtrans lunas, web **baru** ditandai lunas. **Ini pesanan yang tertinggal.** | catat, informasikan Finance (daftar lewat langkah 6) |
   | `already_paid` | sudah lunas di web | tidak ada |
   | `pending` | Midtrans belum final: belum dibayar, `capture` dengan fraud `challenge`, `authorize`, atau status lain yang bukan lunas dan bukan gagal | tidak ada; `challenge` jangan dicatat manual (lihat A-0.3 (d3)) |
   | `canceled` | Midtrans `expire`, `cancel`, `deny`, atau `failure`: pesanan web **ikut menjadi `canceled`** | wajar untuk pesanan lama yang tidak pernah dibayar |
   | `not_found` | Midtrans belum punya transaksi (peserta belum memilih metode bayar) | tidak ada |
   | `amount_mismatch` | lunas di Midtrans tetapi nominal berbeda dari tagihan; **status tidak diubah**, ada `Log::error` | Finance meninjau manual |
   | `needs_review` | uang masuk tetapi pesanan tidak bisa otomatis lunas (sudah lunas lewat jalur lain, di-void, di-refund penuh, atau dibatalkan) | Finance meninjau di panel Riwayat Pembayaran |
   | `error` | jaringan, kunci, atau respons Midtrans bermasalah | ulangi; exit code 1 bila semua gagal atau 5 gagal beruntun |
6. **Daftar apa yang diubah sapuan dan cocokkan dengan dashboard (A-0.3 langkah (d)).** Jalankan kueri (d1) sampai (d4) di A-0.3 dengan `@mulai` diisi waktu sapuan dimulai (WIB; jangan memakai `NOW()`, zona sesi database tidak sama dengan yang disimpan Laravel). (d1) mendaftar pembayaran yang baru dibukukan dari konsol, (d2) pesanan yang dibatalkan, (d3) pesanan yang **masih menunggu padahal Midtrans terakhir menjawab `settlement` atau `capture`**. Cocokkan dengan dashboard Midtrans (Transactions, rentang tanggal yang sama; untuk `capture` lihat kolom Fraud status: `challenge` bukan temuan). Order id lunas di Midtrans yang masih menunggu di web **setelah** sapuan lengkap adalah temuan yang harus dilaporkan (kemungkinan `amount_mismatch` atau `needs_review`; cek log `Midtrans: nominal pembayaran tidak sesuai tagihan`).

**Efek samping saat pesanan ditandai lunas** (dari penelusuran kode): satu baris di `pembayaran_pesanan` (buku, idempoten per order id Midtrans); pemakaian kode promo/referral dihitung tepat satu kali (`PesanProgramObserver`). Jalur sinkron sendiri **tidak mengirim email atau notifikasi** ke peserta. Satu pengecualian tidak langsung: bila FMS dan email FMS menyala (bawaan keduanya **mati**), pembayaran yang dibukukan sapuan dan dibayar **sesudah go-live** diantrekan ke FMS dan dapat memicu email invoice yang terlambat ke peserta lewat `fms:kirim-email`. Karena itu jalankan sapuan **sebelum** menyalakan FMS, atau setelah memastikan tidak ada pembayaran lama di jendela yang bertanggal sesudah go-live. Sapuan atas pesanan yang menjadi `canceled` karena kedaluwarsa tidak mengirim apa pun ke peserta.

## 5. Setelah notifikasi website aktif

Pesanan website baru kini diperbarui seketika oleh webhook; cron `payments:sync-pending` tetap menjadi jaring pengaman (tidak perlu diubah). Endpoint ini baru pertama kali menerima notifikasi nyata dari Midtrans di produksi: pantau `storage/logs/laravel-*.log` untuk `signature tidak valid` (403) dan `Midtrans sync gagal menghubungi API` (balasan 503 ke Midtrans) beberapa hari pertama, serta 429 di riwayat notifikasi.

## 6. Verifikasi di dashboard Midtrans

Setelah alamat bersama aktif (dan, untuk jawaban `ignored: not a web order`, setelah kode di dokumen ini ter-deploy), buka **View notification history** di dashboard Midtrans pada transaksi yang relevan:

- **Pesanan website (kode UUID):** entri untuk alamat website utama berstatus **200** (isi JSON `{"message":"OK","result":"..."}`). Entri untuk alamat LMS juga harus 200 (tanggung jawab LMS).
- **Pesanan LMS (`TRX-`/`BDL-`):** entri untuk alamat website utama berstatus **200** dengan isi `ignored: not a web order`. Sebelum kode ini ter-deploy isinya `Order not found, ignored` (juga 200); isi itu berarti kode baru belum aktif, bukan galat. Non-200 berarti tanda tangan ditolak (403, server key berbeda), throttle (429), atau 5xx; cek log warning di atas.
- Tidak boleh ada transaksi dengan entri website utama berstatus 403, 404, 429, atau 5xx yang terus berulang.

Tombol *Test notification URL* mengirim order uji yang tidak ada di database: balasan yang benar tetap `200` dengan `"Order not found, ignored"` (kode uji bukan berawalan LMS).
