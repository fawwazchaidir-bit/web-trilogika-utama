# Tugas Developer — Selisih Biaya Layanan QRIS

Tanggal: 3 Desember 2026
Prioritas: **Tinggi**. Setiap transaksi QRIS saat ini merugikan lembaga beberapa ratus hingga belasan ribu rupiah.
Estimasi: ½–1 hari kerja + uji sandbox.
Prasyarat: PR #2 sudah di-merge. Kerjakan dari `main` terbaru, dalam **satu branch & satu PR** berjudul `[QRIS] Biaya layanan sesuai potongan Midtrans`.

---

## Masalah

Biaya layanan QRIS yang ditagih ke konsumen **lebih kecil** daripada potongan Midtrans ke rekening kita. Akibatnya laporan keuangan selalu selisih.

Penyebab yang ditemukan di kode:

| # | Penyebab | Lokasi |
|---|---|---|
| 1 | Biaya QRIS dihitung 0,7% **tanpa PPN**, padahal potongan Midtrans dikenai PPN 11%. Biaya Transfer Bank (Rp4.440 = Rp4.000 + PPN 11%) sudah memasukkan PPN, QRIS belum. | `config/payment.php` → `channels.qris.fee` |
| 2 | Persen dihitung dari **harga program**, padahal Midtrans memotong dari **total bayar** (harga + biaya layanan). | `PageController::pesanProgramStore` (`ceil($harga * fee)`), dan `calculateFee()` di `resources/views/guest/form_daftar_program.blade.php` |
| 3 | Pilihan "QRIS" membuka **GoPay & ShopeePay** (`enabled_payments => ['gopay','shopeepay']`), bukan QRIS murni. Konsumen yang bayar lewat aplikasi GoPay/ShopeePay kena tarif e-wallet yang jauh lebih mahal dari 0,7%. | `config/payment.php` → `channels.qris.enabled_payments` |
| 4 | **Bug promo:** biaya layanan di server dihitung dari harga **sebelum** diskon, sedangkan form menampilkan biaya dari harga **setelah** diskon. Angka di form ≠ angka di popup Midtrans. | `PageController::pesanProgramStore` (fee dihitung sebelum blok promo) |

Contoh program Rp1.000.000 (MDR 0,7% + PPN 11%): konsumen ditagih Rp7.000, Midtrans memotong ±Rp7.830, rugi ±Rp830 per transaksi. Kalau konsumen bayar via aplikasi GoPay, kerugian bisa belasan ribu.

---

## Langkah 0 — Konfirmasi sebelum coding (bersama tim keuangan)

1. Pastikan **QRIS murni (`other_qris`) aktif** di akun Midtrans produksi (Dashboard → Settings → Payment / tanya account manager Midtrans). Kalau belum aktif, minta diaktifkan dulu. Tugas ini bergantung pada itu.
2. Ambil dari kontrak atau laporan settlement: **tarif MDR QRIS** dan **apakah dikenai PPN**. Nilai itu yang diisi ke env di Langkah 1. Default di kode: MDR 0,7%, PPN 11%.

---

## Langkah 1 — Konfigurasi tarif (`config/payment.php`)

Ganti konfigurasi QRIS menjadi:

```php
'qris' => [
    'label' => 'QRIS',
    'type' => 'percent_gross',            // persen dari TOTAL bayar, biaya ikut kena potongan
    'mdr' => (float) env('PAYMENT_QRIS_MDR', 0.007),   // tarif Midtrans, sesuai kontrak
    'vat' => (float) env('PAYMENT_VAT_RATE', 0.11),    // PPN atas MDR; isi 0 bila tidak dikenai
    'enabled_payments' => ['other_qris'], // QRIS murni: satu tarif untuk semua aplikasi
],
```

- `bank_transfer` biarkan apa adanya (flat Rp4.440).
- Tambahkan `PAYMENT_QRIS_MDR` dan `PAYMENT_VAT_RATE` ke `.env.example` dan README (tugas S5).
- Jangan memanggil `env()` di luar folder `config/`.

---

## Langkah 2 — Satu fungsi perhitungan biaya (sumber kebenaran tunggal)

Buat `app/Services/Payment/AdminFeeCalculator.php`. **Semua** perhitungan biaya layanan wajib lewat sini (controller, test, dan nilai yang dikirim ke form).

```php
final class AdminFeeCalculator
{
    /** Biaya layanan untuk harga (SETELAH diskon) dan channel tertentu. */
    public function calculate(int $harga, string $channel): int
    {
        $cfg = config("payment.channels.{$channel}");

        return match ($cfg['type']) {
            'flat' => (int) $cfg['fee'],
            // biaya = ceil(harga × r / (1 − r)), r = MDR × (1 + PPN)
            // supaya: biaya ≥ r × (harga + biaya) = potongan Midtrans
            'percent_gross' => (int) ceil($harga * $this->rate($cfg) / (1 - $this->rate($cfg))),
            default => throw new \InvalidArgumentException("Tipe fee tidak dikenal: {$cfg['type']}"),
        };
    }

    public function rate(array $cfg): float
    {
        return $cfg['mdr'] * (1 + $cfg['vat']);
    }
}
```

Contoh hasil (MDR 0,7%, PPN 11%, r = 0,777%):

| Harga | Biaya lama | Biaya baru | Potongan Midtrans |
|---|---|---|---|
| Rp1.000.000 | Rp7.000 | **Rp7.831** | ±Rp7.830 |
| Rp2.500.000 | Rp17.500 | **Rp19.577** | ±Rp19.576 |
| Rp150.000 | Rp1.050 | **Rp1.175** | ±Rp1.174 |

---

## Langkah 3 — Perbaiki alur pendaftaran (`PageController::pesanProgramStore`)

1. **Pindahkan perhitungan biaya ke SETELAH diskon promo diterapkan** (di dalam `DB::transaction`, setelah `$harga` dikurangi diskon):
   ```php
   $adminFee = app(AdminFeeCalculator::class)->calculate((int) $harga, $paymentMethod);
   ```
   `$adminFee` harus dikembalikan dari closure transaksi (atau di-pass by reference seperti `$harga`), karena dipakai lagi untuk `gross_amount` dan `item_details` Snap.
2. **Jangan ubah** logika kunci kuota promo (`lockForUpdate`, `$needsLock` di luar transaksi). Cukup pindahkan baris perhitungan biaya.
3. Pastikan `gross_amount` = `harga` (setelah diskon) + `admin_fee`, dan sama persis dengan jumlah `item_details`. Midtrans menolak transaksi bila tidak sama.
4. Nilai `admin_fee` yang tersimpan di `pesan_programs` adalah nilai baru. `MidtransPaymentService::markPaid` sudah membandingkan `harga + admin_fee` dengan `gross_amount`, jadi tidak perlu diubah.

---

## Langkah 4 — Samakan tampilan di form (`form_daftar_program.blade.php`)

Angka biaya yang tampil di form **harus sama persis** dengan yang ditagih Midtrans.

1. Di radio button metode bayar, kirim parameter dari config (bukan angka hardcode):
   `data-type="percent_gross" data-rate="{{ app(AdminFeeCalculator::class)->rate($cfg) }}"` untuk QRIS; `data-type="flat" data-fee="4440"` untuk transfer bank.
2. Ubah `calculateFee(harga)` dengan rumus yang sama:
   ```js
   if (feeType === 'percent_gross') {
       const r = parseFloat(selectedMethod.dataset.rate);
       return Math.ceil(harga * r / (1 - r));
   }
   ```
   Pastikan yang dikirim ke `calculateFee` adalah harga **setelah** diskon (sudah begitu sekarang).
3. Ubah label menjadi **"Biaya layanan QRIS (termasuk PPN)"** agar konsumen paham.
4. Waspadai pembulatan floating point di JS. Wajib ada test yang membandingkan hasil JS dan PHP untuk daftar harga di Langkah 6.

---

## Langkah 5 — Simpan jenis pembayaran aktual (untuk rekonsiliasi)

Keuangan perlu tahu konsumen benar-benar membayar lewat apa.

1. Migrasi baru: tambah kolom `payment_type` (string, nullable, setelah `midtrans_status`) di `pesan_programs`.
2. Di `MidtransPaymentService::apply`, simpan `$transaction->payment_type` (mis. `qris`, `gopay`, `bank_transfer`, `echannel`) ke `payment_type` setiap kali sinkron.
3. Tambahkan kolom **Jenis Pembayaran**, **Harga**, **Biaya Layanan**, **Total Bayar**, **Tanggal Lunas (`paid_at`)**, dan **Order ID** ke export Excel pesanan (`PesanProgramExport`), supaya keuangan bisa mencocokkan langsung dengan laporan settlement Midtrans.

---

## Langkah 6 — Test (wajib)

Tambahkan `tests/Feature/Payment/AdminFeeTest.php` (atau Unit) yang mencakup:

- [ ] QRIS Rp1.000.000 → biaya Rp7.831 (dengan MDR 0,7%, PPN 11%).
- [ ] Untuk daftar harga [150.000, 500.000, 1.000.000, 2.500.000, 7.500.000]: `biaya ≥ r × (harga + biaya)` (tidak pernah rugi) dan `biaya − r × (harga + biaya) < 2` (tidak menagih berlebihan).
- [ ] Transfer bank tetap Rp4.440.
- [ ] Ubah `PAYMENT_VAT_RATE=0` → hasil mengikuti (rumus membaca config).
- [ ] **Promo + QRIS:** biaya dihitung dari harga setelah diskon; `gross_amount` yang dikirim ke Snap = harga setelah diskon + biaya.
- [ ] Parameter Snap untuk QRIS memakai `enabled_payments = ['other_qris']`.
- [ ] Setelah sinkron Midtrans, `payment_type` tersimpan.
- [ ] Seluruh test lama (`MidtransPaymentSyncTest`, `PesanProgramStoreQuotaTest`, dll.) tetap hijau.

---

## Langkah 7 — Uji Sandbox Midtrans (sebelum produksi)

| # | Skenario | Hasil yang diharapkan |
|---|---|---|
| a | Daftar program, pilih QRIS | Popup Snap hanya menampilkan QRIS. Total di popup = total di form. |
| b | Bayar QRIS (simulator sandbox) | Status otomatis lunas, `payment_type` = `qris` (atau nilai yang dikirim Midtrans). |
| c | Daftar dengan kode promo + QRIS | Biaya di form = biaya di popup = biaya di database. |
| d | Daftar pakai Transfer Bank | Tidak ada perubahan dari sebelumnya (Rp4.440). |
| e | Bayar DP pakai QRIS | Biaya dihitung dari nominal DP, total di popup = total di form. |

Lampirkan screenshot a–e di deskripsi PR.

---

## Langkah 8 — Setelah rilis (verifikasi bersama keuangan)

1. Isi `.env` produksi: `PAYMENT_QRIS_MDR` dan `PAYMENT_VAT_RATE` sesuai kontrak (Langkah 0), lalu `php artisan config:cache`.
2. Setelah 1–2 minggu, ambil laporan settlement Midtrans dan bandingkan dengan export pesanan:
   - selisih per transaksi QRIS harus ≤ Rp2 (pembulatan);
   - tidak ada lagi transaksi `gopay`/`shopeepay` dari pilihan QRIS.
3. Laporkan hasilnya di PR atau ke manajemen.

---

## Batasan (jangan dikerjakan di tugas ini)

- Jangan ubah tarif atau logika Transfer Bank.
- Jangan ubah alur verifikasi pembayaran otomatis (`MidtransPaymentService::markPaid/markFailed`) selain menambah penyimpanan `payment_type`.
- Jangan mengubah `admin_fee` pesanan lama yang sudah dibuat. Pesanan lama tetap dengan nilai lamanya.
- Jangan menyimpan tarif di kode; selalu lewat `config/payment.php` + env.

## Kriteria Selesai

- [ ] Semua checklist test (Langkah 6) dan sandbox (Langkah 7) terpenuhi, CI hijau.
- [ ] Angka biaya di form, popup Midtrans, database, dan export Excel sama persis.
- [ ] `.env.example` dan README memuat `PAYMENT_QRIS_MDR` dan `PAYMENT_VAT_RATE`.
- [ ] Verifikasi pasca-rilis (Langkah 8) menunjukkan selisih ≤ Rp2 per transaksi.
