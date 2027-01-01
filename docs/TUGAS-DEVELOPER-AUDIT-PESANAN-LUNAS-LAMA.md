# Tugas Developer: Command audit pesanan "lunas" lama (Tugas 0.4)

**Tanggal:** 13 Des 2026
**Base:** `main` terbaru (≥ `1e4351d`). Satu PR kecil, tanpa migrasi.
**Judul PR:** `Pembayaran: command payments:audit-paid (laporan pesanan lunas tanpa bukti Midtrans)`
**Estimasi:** ±0,5 hari kerja.
**Asal:** `docs/TUGAS-DEVELOPER.md` Tugas 0.4 dan `docs/CHECKLIST-TIM.md:132`. Belum pernah dibuat.

## 0. Kenapa perlu

Sebelum Fase 0 (PR #1, merge 3 Des 2026, deploy ke produksi sesudahnya), route `pay-success` menandai pesanan lunas **berdasarkan panggilan dari browser**, tanpa mengecek ke Midtrans. Siapa pun yang tahu caranya bisa membuat pesanan berstatus lunas tanpa membayar. Celah sudah ditutup, tetapi **pesanan yang terlanjur lunas palsu masih berstatus lunas** di database: masuk omzet, bisa ikut kelas, dapat sertifikat, dan menambah kuota promo/cashback referral.

Command ini **hanya membuat laporan**. Keputusan per pesanan diambil Finance/CEO setelah dicocokkan dengan mutasi bank/kas.

## 1. Aturan wajib

1. **Read-only total.** Tidak boleh `save()`, `update()`, `forceFill()`, `PembayaranService::catat()`, `MidtransPaymentService::sync()` atau `apply()` (keduanya mengubah data). Satu-satunya panggilan ke Midtrans: `MidtransPaymentService::fetchStatus($orderId)`.
2. Jalan dengan **server key produksi** di server produksi. Jangan dijalankan di lokal dengan key produksi.
3. File hasil disimpan di `storage/app/audit/` (bukan `public/`), karena memuat nama, email, dan telepon.
4. Ramah rate limit Midtrans: jeda `--jeda` milidetik antarpanggilan (bawaan 250), dan **bisa dilanjutkan** bila terputus (`--mulai-id`).
5. Error jaringan atau respons tak terbaca **bukan** berarti "tidak dibayar". Kategorikan `GAGAL_CEK` dan ulangi nanti.

## 2. Spesifikasi command

**File:** `app/Console/Commands/AuditPaidOrders.php`

```
php artisan payments:audit-paid
    {--sampai=      : Hanya pesanan yang dibuat sampai tanggal ini (YYYY-MM-DD). Kosong = semua.}
    {--dari=        : Hanya pesanan yang dibuat sejak tanggal ini (YYYY-MM-DD).}
    {--mulai-id=0   : Lanjutkan dari id pesanan ini (untuk resume).}
    {--limit=       : Maksimal pesanan yang dicek (uji coba).}
    {--jeda=250     : Jeda antarpanggilan Midtrans (ms).}
    {--tanpa-midtrans : Klasifikasi tanpa memanggil Midtrans (cepat, untuk ringkasan awal).}
```

**Pesanan yang dicek:** `PesanProgram::withTrashed()` dengan `status` di `MidtransPaymentService::PAID_STATUSES` (`paid_full`, `paid_dp`, `dp`, `full`), urut `id`, `chunkById(100)`. Soft-deleted ikut dicek, karena pesanan palsu bisa saja sudah dihapus admin tanpa diselidiki.

**Lewati (dihitung di ringkasan saja):** `payment_type = 'free'` dengan `harga + admin_fee = 0`.

## 3. Kategori (satu per pesanan)

Ambil `fetchStatus($order->order_id)` bila `order_id` terisi. Tagihan yang diharapkan = `(int) round(harga + admin_fee)`, persis rumus `$expected` di `MidtransPaymentService::markPaid` (baris ±242). Ekstrak rumus itu ke method publik kecil (mis. `tagihanMidtrans(PesanProgram $order): int`) dan pakai di kedua tempat, jangan menyalin. Untuk `paid_dp`, cek di `CreateRegistration`/`PricingService` apakah `harga` pesanan DP menyimpan nominal DP yang ditagihkan ke Midtrans; bila tidak, turunkan nominal DP dengan fungsi yang sama yang dipakai saat checkout, dan tulis temuannya di laporan PR.

| Kode | Kondisi | Arti untuk Finance |
|---|---|---|
| `OK` | Midtrans `settlement` atau `capture` (fraud `accept`), `gross_amount` = tagihan | Sah. Tidak perlu tindakan. |
| `NOMINAL_BEDA` | Midtrans settlement/capture, tetapi `gross_amount` ≠ tagihan | Uang masuk tapi nominal tidak cocok. Cek DP vs lunas, promo, atau manipulasi harga. |
| `BELUM_DIBAYAR_DI_MIDTRANS` | Midtrans `pending`, `expire`, `cancel`, `deny`, atau `failure` | **Paling mencurigakan.** Transaksi dibuat tapi tidak dibayar lewat Midtrans. Sah hanya bila ada bukti bayar tunai/transfer langsung. |
| `TIDAK_ADA_DI_MIDTRANS` | `order_id` terisi, `fetchStatus` = `null` (404) | Snap token pernah dibuat tapi tidak ada transaksi. Manual atau palsu: cocokkan dengan bank/kas. |
| `TANPA_ORDER_ID` | `order_id` kosong | Kemungkinan besar ditandai lunas manual oleh admin. Cocokkan dengan bank/kas. |
| `REFUND` | Midtrans `refund`, `partial_refund`, atau `chargeback` | Uang sudah dikembalikan tapi status masih lunas. |
| `GAGAL_CEK` | `fetchStatus` melempar exception | Jalankan ulang untuk id ini. Jangan disimpulkan. |

**Info pendukung per baris** (tidak mengubah kategori, membantu Finance):
- Ringkasan riwayat pembayaran dari `pembayaran_pesanan` (#51): jumlah baris per `sumber` (`midtrans`/`manual`/`migrasi`), `metode`, dan total nominal aktif. Baris `manual` dengan `metode` dan catatan menandakan admin pernah mencatat pembayaran tunai/transfer.
- Entri log aktivitas `pembayaran_*` atau perubahan status oleh admin (`audit_logs`, `activity_log`), bila ada. Log aktivitas baru ada sejak 8 Des 2026, jadi kosong untuk pesanan lama bukan bukti apa pun.
- Pemakaian kode promo/referral (relasi `promoCode`/`referralCode` lewat `promo_code_id`/`referral_code_id`) dan `code_usage_counted_at`: pesanan palsu bisa menghasilkan cashback alumni.
- Apakah peserta sudah di-enroll LMS (`lms_enrolled_at`) dan apakah ada sertifikat terbit untuk email yang sama.

## 4. Output

1. **Ringkasan di layar**, contoh:
   ```
   Dicek: 812 pesanan lunas (dari 2023-01-04 s.d. 2026-12-03)
   OK                          743   Rp 1.234.500.000
   NOMINAL_BEDA                  4   Rp     6.200.000
   BELUM_DIBAYAR_DI_MIDTRANS     9   Rp    18.900.000
   TIDAK_ADA_DI_MIDTRANS        11   Rp    21.000.000
   TANPA_ORDER_ID               40   Rp    96.000.000
   REFUND                        1   Rp     2.100.000
   GAGAL_CEK                     4   (ulangi: --mulai-id=...)
   Gratis dilewati              37
   File: storage/app/audit/audit-paid-20261213-1530.csv
   ```
2. **CSV** `storage/app/audit/audit-paid-{YmdHi}.csv` (UTF-8 dengan BOM supaya rapi di Excel; pemisah `;`). Isinya semua kategori **kecuali `OK`**. Kolom:
   `id; uuid; dibuat; paid_at; dihapus; nama; email; telepon; program; status; harga; admin_fee; tagihan; order_id; kategori; midtrans_status; midtrans_gross; midtrans_tipe; midtrans_waktu; ledger_ringkas; kode_promo; kode_referral; cashback_dihitung; lms_enrolled; sertifikat_terbit; catatan`
3. Baris `OK` ditulis ke file terpisah `audit-paid-{YmdHi}-ok.csv` (opsional, `--sertakan-ok`) untuk arsip.
4. Command **tidak** mencatat apa pun ke `laravel.log` selain ringkasan dan error (tanpa data pribadi).

## 5. Test wajib (Feature, SQLite, Midtrans dipalsukan)

Pakai pola mock `MidtransPaymentService::fetchStatus` yang sudah ada di `tests/Feature/Admin/TandaiBatalMenggantungMidtransTest.php`. Tidak boleh ada jaringan nyata.

1. Setiap kategori di tabel 3 dihasilkan dari skenario yang sesuai (7 test atau satu dataset).
2. `paid_dp`: `gross_amount` = nominal DP → `OK`; = harga penuh → `NOMINAL_BEDA`.
3. **Read-only:** setelah command jalan, `PesanProgram` (semua kolom, termasuk `updated_at`), `pembayaran_pesanan`, `promo_codes.used_count`, dan `audit_logs` identik dengan sebelum. Bandingkan snapshot.
4. `fetchStatus` melempar exception → `GAGAL_CEK`, command tetap selesai dan exit code 0. Ringkasan menyebut `--mulai-id`.
5. Pesanan gratis dilewati tanpa memanggil `fetchStatus` (mock `shouldNotReceive`).
6. Soft-deleted ikut dicek dan kolom `dihapus` terisi.
7. `--mulai-id`, `--dari`, `--sampai`, dan `--limit` membatasi pesanan yang dicek.
8. `--tanpa-midtrans`: tidak ada panggilan `fetchStatus`; pesanan ber-`order_id` dikategorikan `BELUM_DICEK`.
9. File CSV dibuat di `storage/app/audit/` (pakai `Storage::fake('local')`), header kolom sesuai, baris `OK` tidak ikut.
10. Status pending (`process_full`/`process_dp`) dan `canceled` tidak ikut dicek.

Full suite hijau, `vendor/bin/pint --test` bersih untuk file baru, CI hijau.

## 6. Cara menjalankan di produksi (masukkan ke checklist PR)

```bash
cd ~/public_html
php artisan payments:audit-paid --tanpa-midtrans          # 1. ringkasan cepat, tanpa API
php artisan payments:audit-paid --limit=20                # 2. uji 20 pesanan pertama
php artisan payments:audit-paid                           # 3. semua (bisa belasan menit)
php artisan payments:audit-paid --mulai-id=<id GAGAL_CEK>  # 4. ulangi yang gagal
```
- Jalankan di luar jam ramai (malam). Midtrans production API dipanggil sekali per pesanan.
- Unduh CSV lewat File Manager cPanel ke laptop Finance, lalu **hapus dari server** setelah diterima.

## 7. Tindak lanjut (non-developer, setelah laporan keluar)

| Kategori | Langkah Finance/CEO |
|---|---|
| `TANPA_ORDER_ID`, `TIDAK_ADA_DI_MIDTRANS` | Cocokkan dengan mutasi rekening dan kas. Ada bukti → catat lewat tombol status (riwayat pembayaran, `metode` tunai/transfer). Tidak ada bukti → hubungi peserta atau tandai Canceled. |
| `BELUM_DIBAYAR_DI_MIDTRANS` | Prioritas pertama. Tanpa bukti bayar lain → besar kemungkinan palsu. |
| `NOMINAL_BEDA` | Cek apakah DP yang belum dilunasi, atau promo yang tidak tercatat. |
| `REFUND` | Ubah status sesuai kebijakan refund. |
| Semua palsu yang terkonfirmasi | Cabut cashback referral terkait, nonaktifkan akses LMS, tahan sertifikat. |

Perubahan status **dilakukan manual oleh admin** lewat halaman edit pesanan, bukan oleh command ini.

## 8. Di luar cakupan

- Mengubah status otomatis: sengaja tidak, risiko salah tandai pembayaran tunai yang sah.
- Audit transaksi Midtrans yang **tidak** punya pesanan di website (uang masuk tanpa pesanan): bisa jadi tugas lanjutan lewat ekspor Midtrans Dashboard.

## 9. Format laporan PR

- Ringkasan + file yang diubah.
- Daftar test dan hasil full suite + pint.
- Contoh output `--tanpa-midtrans` dari data seeder/lokal (tanpa data pribadi asli).

## Prompt siap tempel untuk developer

```
Kerjakan docs/TUGAS-DEVELOPER-AUDIT-PESANAN-LUNAS-LAMA.md di repo web-trilogika-utama, base main terbaru, satu PR.
Buat command payments:audit-paid yang READ-ONLY: hanya memanggil MidtransPaymentService::fetchStatus, tidak pernah
sync/apply/save. Kategorikan pesanan lunas sesuai tabel bagian 3, pakai rumus tagihan yang sudah ada di
MidtransPaymentService, tulis ringkasan + CSV ke storage/app/audit/. Tulis 10 test di bagian 5 (Midtrans dipalsukan,
termasuk test snapshot bahwa tidak ada data yang berubah). Jalankan full suite dan pint, laporkan dengan format bagian 9.
```
