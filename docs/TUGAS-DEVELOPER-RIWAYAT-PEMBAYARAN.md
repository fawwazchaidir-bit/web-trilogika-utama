# Instruksi Developer: Riwayat Pembayaran (DP + Pelunasan Tercatat Terpisah)

**Keputusan CEO (8 Des 2026):** opsi 1. Setiap pembayaran (DP, pelunasan, pembayaran penuh) dicatat sebagai baris tersendiri, dan omzet dihitung dari uang yang benar-benar diterima.

**Basis:** `main` terbaru, **setelah #50 (dashboard) merge**.
**Branch:** `claude/riwayat-pembayaran`. **Satu PR terpisah.**
**Urutan kerja:** #50 → **PR ini** → PR Pendaftar Manual (`docs/TUGAS-DEVELOPER-PENDAFTAR-MANUAL.md`). PR Pendaftar Manual nanti memakai service dari PR ini.

---

## 0. Masalah yang diperbaiki

| Kondisi sekarang | Akibat |
|---|---|
| Kolom `pesan_programs.harga` untuk pesanan DP berisi **nominal DP saja** | Saat admin mengubah status ke Paid Full setelah peserta melunasi, `harga` tetap nominal DP. **Uang pelunasan tidak pernah masuk omzet.** |
| Tidak ada jalur pelunasan online. Halaman bayar untuk `paid_dp` hanya menulis "hubungi admin". | Semua pelunasan terjadi di luar sistem, tanpa nominal, tanggal, cara bayar, atau bukti |
| Sisa tagihan DP di dashboard (#50) hanya **estimasi** (`programs.harga - discount - harga`) | Angka piutang bisa salah bila harga program diubah setelah pesanan dibuat |
| `paid_at` hanya satu tanggal | Omzet bulanan tidak bisa membedakan DP bulan lalu dan pelunasan bulan ini |

---

## 1. Prinsip desain (sudah ditetapkan)

1. **Satu pembayaran = satu baris** di tabel baru `pembayaran_pesanan`. Baris tidak pernah dihapus. Bila salah input, baris di-**void** dengan alasan.
2. **Tagihan disimpan sekali** di pesanan (`total_tagihan`) saat pesanan dibuat, supaya sisa tagihan tidak berubah walau harga program diedit.
3. **Status pesanan diturunkan dari pembayaran**, bukan diketik bebas:
   - total dibayar ≥ total tagihan → `paid_full`;
   - ada pembayaran tapi kurang → `paid_dp`;
   - belum ada → `process_*`.
   - Kolom `status` tetap ada dengan nilai yang sama, jadi Enrollment LMS, ekspor, cashback, dan Meta Pixel tidak perlu diubah.
4. **Omzet = SUM(nominal pembayaran yang tidak di-void) menurut tanggal bayar** (basis kas). `admin_fee` tetap tidak masuk omzet.
5. **Satu pintu tulis:** semua pencatatan lewat `App\Services\Payment\PembayaranService`, termasuk webhook Midtrans, sinkron, tombol admin, pendaftar manual, dan backfill. Tidak ada `PesanProgram::update(['status' => ...])` untuk status lunas di luar service ini.
6. **Tombol Paid DP / Paid Full / Canceled di halaman edit tetap ada** (permintaan CEO), tetapi sekarang mencatat nominal (bagian 5).

---

## 2. Database

### 2.1 Tabel baru `pembayaran_pesanan`

| Kolom | Tipe | Keterangan |
|---|---|---|
| `id` | bigint PK | |
| `pesan_program_id` | FK `pesan_programs`, `restrictOnDelete` | Pesanan yang punya pembayaran tidak bisa dihapus keras. Soft delete pesanan tetap boleh. |
| `jenis` | string(20) | `dp`, `pelunasan`, `penuh`, `refund` |
| `nominal` | unsignedBigInteger | Rupiah **tanpa** biaya admin. Refund tetap positif; tanda dihitung dari `jenis`. |
| `admin_fee` | unsignedBigInteger default 0 | Biaya channel Midtrans bila ada. Tidak masuk omzet. |
| `sumber` | string(20) | `midtrans`, `manual`, `migrasi` |
| `metode` | string(30) nullable | Dari Midtrans: `qris`, `bank_transfer`, dst. Manual: `tunai`, `transfer_langsung`, `edc`, `lainnya`. |
| `midtrans_order_id` | string nullable, **unique** | Mencegah webhook/sinkron ganda mencatat dua kali |
| `dibayar_at` | datetime | Tanggal uang diterima. Dasar omzet. |
| `no_kwitansi` | string(100) nullable | |
| `bukti_bayar` | string nullable | Path di disk **private** |
| `catatan` | text nullable | |
| `dicatat_oleh` | FK `users` nullable, `nullOnDelete` | Null untuk Midtrans/migrasi |
| `perlu_rekonsiliasi` | boolean default false | Hasil backfill yang nominal/tanggalnya tidak pasti (bagian 3) |
| `dibatalkan_at`, `dibatalkan_oleh`, `alasan_batal` | nullable | Void, hanya super-admin |
| `timestamps` | | |

Index: `(pesan_program_id, dibatalkan_at)`, `(dibayar_at, dibatalkan_at)`, `jenis`.

### 2.2 Kolom baru di `pesan_programs`

| Kolom | Tipe | Keterangan |
|---|---|---|
| `total_tagihan` | unsignedBigInteger nullable | Harga program setelah diskon, **tanpa** biaya admin. Inilah yang harus dibayar penuh. |
| `total_dibayar` | unsignedBigInteger default 0 | Cache dari SUM pembayaran (dp + pelunasan + penuh − refund, tidak termasuk void). **Hanya** ditulis `PembayaranService`. |

Kolom `harga` **tidak diubah artinya**: tetap "nominal tagihan Midtrans untuk transaksi pertama" (DP atau penuh), karena `markPaid()` mencocokkan `gross_amount` dengan `harga + admin_fee`.

Kedua kolom baru **tidak** masuk `$fillable`. Tambahkan ke `auditAttributes()`.

### 2.3 Pengisian `total_tagihan` untuk pesanan baru
Di `CreateRegistration::saveOrder()`:
- **FULL:** `total_tagihan = quote->harga` (setelah promo).
- **DP:** `total_tagihan = program->harga` (harga penuh). Promo tidak berlaku untuk DP sesuai aturan sekarang; tulis komentar itu.
- **Gratis:** `total_tagihan = 0`.

---

## 3. Migrasi data lama (backfill), bagian paling sensitif

Buat **command** `php artisan pembayaran:backfill {--dry-run}`, bukan migrasi. Tujuannya supaya bisa dijalankan dengan dry-run dulu di produksi, lalu dijalankan ulang dengan aman (idempotent: lewati pesanan yang sudah punya baris pembayaran).

Aturan per pesanan, termasuk yang soft-deleted:

| Kondisi pesanan lama | `total_tagihan` | Baris pembayaran dibuat |
|---|---|---|
| `payment_type = free` | 0 | Tidak ada |
| `process_*` / `canceled` | FULL: `harga`. DP: `programs.harga` (withTrashed). | Tidak ada |
| `paid_full` / `full`, dan `harga` ≥ (`programs.harga` − `discount_amount`) | `harga` | 1 baris `penuh`, nominal = `harga`, `dibayar_at = paid_at ?? updated_at`, `sumber = migrasi` |
| `paid_dp` / `dp` | `programs.harga` | 1 baris `dp`, nominal = `harga`, `dibayar_at = paid_at ?? updated_at` |
| **`paid_full` tetapi `harga` < (`programs.harga` − `discount_amount`)** (dulu DP, lalu diubah admin ke Full) | `programs.harga` − `discount_amount` | 2 baris: `dp` (nominal = `harga`) + `pelunasan` (nominal = selisih). **Tanggal pelunasan tidak diketahui:** pakai `updated_at` dan set `perlu_rekonsiliasi = true` pada baris pelunasan. |
| Program terkait hilang / `programs.harga` null | `harga` | Seperti baris `penuh`/`dp` di atas, dengan `perlu_rekonsiliasi = true` |

Setelah backfill:
- `total_dibayar` dihitung ulang dari baris.
- **`status` tidak diubah oleh backfill** (hanya dibaca). Command mencetak daftar pesanan yang statusnya tidak cocok dengan hasil hitung pembayaran, tanpa mengubahnya.

Output `--dry-run`: tabel ringkas per kategori di atas (jumlah pesanan, total nominal) + daftar `id/order_id/nama` yang `perlu_rekonsiliasi`. **Hasil dry-run produksi dikirim ke CEO sebelum dijalankan sungguhan.**

**Dampak ke omzet historis:** omzet masa lalu dari backfill sama dengan sekarang, kecuali kasus "DP lalu diubah Full". Pada kasus itu omzet **bertambah** sebesar pelunasan yang selama ini tidak tercatat, di tanggal `updated_at`. Ini koreksi yang memang dimaksud. Admin bisa membetulkan tanggalnya lewat halaman rekonsiliasi (bagian 5.4).

---

## 4. Backend

### 4.1 Model `PembayaranPesanan`
- Relasi `pesanan()`, `pencatat()`.
- Scope `berlaku()` (`dibatalkan_at IS NULL`).
- Accessor `nilai_bersih` (`refund` → negatif).
- Pakai `AuditsChanges` dengan `recordEvents = ['created', 'updated']`. Pembayaran sedikit dan penting, jadi semuanya dicatat.

Di `PesanProgram`: `pembayaran()` (hasMany), `sisaTagihan(): int` = `max(0, total_tagihan - total_dibayar)`.

### 4.2 `App\Services\Payment\PembayaranService`
Semua method bekerja di dalam `DB::transaction` dengan `lockForUpdate` pada baris `pesan_programs`.

| Method | Fungsi |
|---|---|
| `catat(PesanProgram, array $data, ?User $oleh): PembayaranPesanan` | Validasi bisnis (lihat bawah), simpan baris, hitung ulang `total_dibayar`, turunkan `status` dan `paid_at`, lalu `AuditLog::record('pembayaran_dicatat', …)` |
| `catatDariMidtrans(PesanProgram, object $transaction): ?PembayaranPesanan` | Dipanggil dari `markPaid()`. Idempoten lewat `midtrans_order_id` unik: bila sudah ada, kembalikan baris yang ada. Jenis = `dp` bila status `process_dp`, selain itu `penuh`. Nominal = `harga`, admin_fee = `admin_fee`. |
| `batalkan(PembayaranPesanan, string $alasan, User $superAdmin)` | Void + hitung ulang + turunkan status. **Hanya super-admin.** |
| `hitungUlang(PesanProgram)` | Satu-satunya yang menulis `total_dibayar`, `status` (bila pesanan belum `canceled`), dan `paid_at` |

Aturan `catat()`:
- `nominal` > 0.
- `pelunasan`/`penuh` tidak boleh membuat `total_dibayar` melebihi `total_tagihan`. **Kelebihan ditolak** dengan pesan: "Nominal melebihi sisa tagihan (Rp X)."
- `dp` hanya bila belum ada pembayaran berlaku. `pelunasan` hanya bila sudah ada pembayaran berlaku.
- `refund` hanya super-admin, maksimal sebesar `total_dibayar`, alasan wajib.
- Pesanan `canceled`: pencatatan ditolak, kecuali `refund`.
- `dibayar_at` tidak boleh di masa depan.

Aturan `hitungUlang()` untuk `status`:
- `total_dibayar >= total_tagihan` dan `total_tagihan > 0` → `paid_full`.
- `0 < total_dibayar < total_tagihan` → `paid_dp`.
- `total_dibayar = 0`: **tidak** kembali ke `process_*` otomatis bila status sebelumnya lunas (void seluruh pembayaran). Set `process_full`/`process_dp` sesuai jenis awal, lalu catat di log.
- **`paid_at`** = `dibayar_at` pembayaran **pertama** yang berlaku. Laporan lama yang memakai `paid_at` tetap berarti "mulai bayar".
- **Kolom baru `lunas_at`** (datetime nullable di `pesan_programs`) = `dibayar_at` pembayaran yang membuat lunas. Tambahkan di migrasi 2.2.
- `PesanProgramObserver` (hitung kuota kode) tetap jalan karena status berubah lewat `save()`.

### 4.3 Integrasi Midtrans
`MidtransPaymentService::markPaid()`:
- Setelah status diset lunas, panggil `PembayaranService::catatDariMidtrans()` di **transaksi yang sama** (baris sudah terkunci di `apply()`; jangan kunci dua kali dengan cara yang menimbulkan deadlock).
- Status tetap diturunkan dari `hitungUlang()` supaya satu logika.
- **Pengecekan nominal yang ada (`expected` vs `gross_amount`) tidak boleh diubah.**

### 4.4 Tombol status di halaman edit (`PesanProgramController@update`)
Aksi lama "set status bebas" diganti. **Tombol tetap tiga, perilakunya:**

| Tombol | Kondisi | Yang terjadi |
|---|---|---|
| **Paid DP** | Pesanan belum ada pembayaran | Form catat pembayaran `dp`. Nominal default = `harga_dp` program (atau `harga` pesanan bila DP). Wajib: tanggal, metode. Opsional: kwitansi, bukti, catatan. |
| **Paid Full** | Belum ada pembayaran | Form `penuh`, nominal default = `total_tagihan` |
| **Paid Full** | Sudah DP | Form `pelunasan`, nominal default = **sisa tagihan** |
| **Canceled** | Kapan saja | Status `canceled`, pembayaran **tidak** dihapus. Bila `total_dibayar > 0`, tampilkan peringatan: "Pesanan ini sudah menerima Rp X. Bila uang dikembalikan, super-admin mencatat refund." |

- Nominal **boleh diubah** admin. Misalnya peserta melunasi dengan diskon kesepakatan: nominal lebih kecil, sisa tetap tercatat dan status tetap `paid_dp`.
- **Menutup sisa sebagai diskon** hanya untuk super-admin: checkbox "Anggap lunas (sisa Rp X dijadikan potongan)", wajib alasan. Efeknya `total_tagihan` turun sebesar sisa, `discount_amount` bertambah, dicatat di log.
- Validasi pakai Form Request. Pesan dalam bahasa Indonesia.

---

## 5. Tampilan

### 5.1 Detail pesanan (`pesan_program/show`)
Panel **"Pembayaran"** berisi:
- Ringkasan: Total tagihan, Total dibayar, **Sisa tagihan** (merah bila > 0).
- Tabel riwayat: tanggal, jenis, nominal, metode, sumber, kwitansi, dicatat oleh, link bukti. Baris void dicoret dan alasannya ditampilkan.
- Tombol: **Catat Pembayaran** (form yang sama dengan 4.4), **Batalkan pembayaran** (per baris, super-admin), **Catat Refund** (super-admin).

### 5.2 Daftar pendaftar (DataTable)
- Kolom baru **Dibayar / Tagihan**, mis. `Rp 1.500.000 / Rp 4.500.000`.
- Badge **"Sisa Rp X"** untuk `paid_dp`.
- Filter: **Ada sisa tagihan**.

### 5.3 Dashboard (`DashboardMetrics`, setelah #50)
- **Omzet:** ganti `SUM(pesan_programs.harga) by paid_at` dengan `SUM(pembayaran.nilai_bersih) by dibayar_at` (tidak termasuk void). Grafik omzet per bulan dan omzet per program memakai sumber yang sama.
- **Kartu baru "Piutang DP":** `SUM(total_tagihan - total_dibayar)` untuk pesanan `paid_dp` yang tidak canceled/dihapus, beserta jumlah pesanannya. Klik → daftar pendaftar filter "Ada sisa tagihan". Ganti estimasi sisa DP di #50 dengan angka ini.
- **"Lunas"** (jumlah pesanan) tetap berdasarkan status.
- Definisi di docblock `DashboardMetrics` diperbarui.

### 5.4 Halaman rekonsiliasi (super-admin)
Menu **Pembayaran → Perlu Rekonsiliasi** menampilkan baris `perlu_rekonsiliasi = true`. Per baris tersedia:
- **Konfirmasi:** tanggal dan nominal benar, tandai selesai.
- **Ubah tanggal bayar dan nominal** dengan alasan, dicatat di log.

Kosongnya daftar ini adalah tanda backfill tuntas.

### 5.5 Halaman bayar peserta (`guest/payment`) untuk `paid_dp`
Ganti teks "DP sudah diterima" dengan: "DP Rp X sudah diterima. Sisa pelunasan **Rp Y**. Silakan hubungi admin untuk pelunasan." Tambahkan tombol WhatsApp admin yang sudah dipakai di situs bila ada.

### 5.6 Ekspor
- Sheet pendaftar: tambah `total_tagihan`, `total_dibayar`, `sisa_tagihan`, `lunas_at`.
- **Sheet baru "Pembayaran":** satu baris per pembayaran (order_id, nama, program, jenis, nominal, admin_fee, metode, sumber, dibayar_at, kwitansi, dicatat_oleh, status void). Filter tanggal memakai `dibayar_at`. Ini untuk rekap keuangan bulanan.

---

## 6. Test wajib (Feature, SQLite)

1. **Pesanan baru:**
   - FULL: `total_tagihan` = harga setelah promo;
   - DP: `total_tagihan` = harga program;
   - gratis: 0.
2. **Webhook Midtrans settlement DP:** 1 baris `dp` sumber midtrans, `total_dibayar` = harga, status `paid_dp`, `paid_at` terisi, `lunas_at` null.
3. **Webhook dikirim dua kali** dan sinkron manual setelahnya: tetap 1 baris (unik `midtrans_order_id`).
4. **Nominal Midtrans tidak cocok:** tidak ada baris, hasil `amount_mismatch` (perilaku lama tetap).
5. **Admin klik Paid Full pada pesanan `paid_dp`:** form default = sisa. Setelah simpan: baris `pelunasan`, status `paid_full`, `lunas_at` = tanggal pelunasan, `paid_at` tidak berubah.
6. **Pelunasan sebagian:** status tetap `paid_dp`, sisa benar.
7. **Nominal melebihi sisa:** ditolak dengan pesan, tidak ada baris.
8. **Omzet dashboard:** DP bulan November + pelunasan bulan Desember → omzet November = DP, Desember = pelunasan. Void tidak terhitung. Refund mengurangi di bulan refund.
9. **Kartu Piutang DP:** jumlahnya benar, tidak termasuk canceled dan soft-deleted.
10. **Void (super-admin):** baris tetap ada dengan `dibatalkan_at`, `total_dibayar` dan status turun, ada log. Admin biasa → 403.
11. **Refund:** hanya super-admin, maksimal `total_dibayar`, alasan wajib.
12. **Canceled pada pesanan yang sudah bayar:** pembayaran tetap ada, peringatan tampil.
13. **"Anggap lunas"** (super-admin): `total_tagihan` dan `discount_amount` berubah, status `paid_full`, ada log. Admin → 403.
14. **Backfill:**
    - setiap kategori di tabel bagian 3 punya test;
    - dijalankan dua kali tidak menggandakan;
    - `--dry-run` tidak menulis apa pun;
    - kasus "DP lalu diubah Full" menghasilkan 2 baris dengan `perlu_rekonsiliasi`.
15. **Kuota kode promo:** tetap dihitung sekali saat lunas (cek `code_usage_counted_at`).
16. **Enrollment LMS** tetap menampilkan `paid_dp` dan `paid_full`.
17. **Pesanan yang punya pembayaran tidak bisa dihapus keras.** Soft delete super-admin tetap jalan.
18. **Regresi:** test checkout, webhook, `DashboardMetricsTest`, `TandaiBatalMenggantungMidtransTest` lulus. Perubahan pada test lama hanya karena definisi omzet, dan dijelaskan di laporan PR.

---

## 7. Checklist deploy (urutan wajib)

1. **Backup database** (cPanel → phpMyAdmin → Export, atau backup penuh).
2. `php artisan migrate` (tabel + kolom baru, aditif).
3. `php artisan pembayaran:backfill --dry-run` → kirim output ke CEO → tunggu persetujuan.
4. `php artisan pembayaran:backfill`.
5. `php artisan config:clear && php artisan route:clear && php artisan view:clear`, lalu bersihkan cache dashboard (`php artisan cache:clear`, atau tunggu TTL).
6. **Cek:**
   - omzet bulan berjalan di dashboard dibandingkan rekap keuangan internal;
   - kartu Piutang DP;
   - halaman Perlu Rekonsiliasi.
7. Pastikan `storage/app/bukti-bayar` bisa ditulis.

---

## 8. Di luar cakupan PR ini

- **Pelunasan online lewat Midtrans** (tombol "Bayar sisa" di halaman peserta, yang membuat Snap kedua dengan `order_id` turunan). Struktur `pembayaran_pesanan` dengan `midtrans_order_id` unik sudah disiapkan untuk itu. Kerjakan sebagai PR berikutnya bila disetujui CEO.
- **Pengingat otomatis sisa pelunasan** (email/WA) menjelang jadwal pelatihan.
- **Cicilan lebih dari dua kali:** sudah didukung datanya (banyak baris `pelunasan`). Yang di luar cakupan hanya tampilan jadwal cicilan.

---

## 9. Format laporan PR

- Ringkasan per bagian (2–5) dan daftar file.
- Output `php artisan test` (jumlah lulus) dan `vendor/bin/pint --test` pada file baru.
- Screenshot:
  - panel Pembayaran di detail pesanan;
  - form Paid Full untuk pesanan DP;
  - kartu Piutang DP;
  - halaman rekonsiliasi.
- Output `pembayaran:backfill --dry-run` pada data seeder/staging.
- Daftar test lama yang diubah beserta alasannya.

---

## Prompt siap tempel untuk developer

> Kerjakan `docs/TUGAS-DEVELOPER-RIWAYAT-PEMBAYARAN.md` di branch `claude/riwayat-pembayaran` dari `main` **setelah #50 merge**, sebagai satu PR terpisah.
>
> Inti perubahan:
> - Tabel baru `pembayaran_pesanan`: satu baris per DP / pelunasan / pembayaran penuh / refund, dengan void dan tanpa hapus.
> - Kolom `total_tagihan`, `total_dibayar`, `lunas_at` di `pesan_programs`.
> - Satu pintu tulis `PembayaranService`. Status `paid_dp`/`paid_full` diturunkan dari total pembayaran.
> - Webhook Midtrans mencatat baris secara idempoten.
> - Tombol Paid DP / Paid Full / Canceled di halaman edit **tetap ada**, tetapi kini mencatat nominal, tanggal, metode, kwitansi, dan bukti. Paid Full pada pesanan DP = pelunasan sebesar sisa.
> - Omzet dashboard = SUM pembayaran menurut tanggal bayar. Ada kartu baru Piutang DP.
> - Command `pembayaran:backfill --dry-run` untuk data lama. Hasil dry-run produksi dikirim ke CEO sebelum dijalankan.
>
> Jangan ubah pengecekan nominal Midtrans yang ada. Penuhi 18 test di bagian 6. Laporkan dengan format bagian 9.
>
> Pelunasan online via Midtrans **di luar cakupan**.
