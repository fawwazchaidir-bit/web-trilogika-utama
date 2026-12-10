# Instruksi Developer: Tombol "Tambah Pendaftar Manual"

**Tujuan bisnis:** peserta yang mendaftar dan membayar di kantor atau di lokasi (tunai, transfer langsung ke rekening, EDC) bisa langsung diinput admin. Pendaftaran ini harus tetap masuk omzet dashboard, alur LMS, ekspor, dan log aktivitas, tanpa lewat Midtrans.

**Basis:** `main` terbaru (sudah memuat #39 log aktivitas, #40, #41).
**Branch:** `claude/pendaftar-manual`. **Satu PR.**
**Wajib dibaca dulu:**
- `app/Actions/Checkout/CreateRegistration.php`
- `app/Services/Checkout/PricingService.php`
- `app/Services/Payment/MidtransPaymentService.php`
- `app/Http/Controllers/PesanProgramController.php`

---

> **Pembaruan 8 Des 2026: kerjakan SETELAH PR Riwayat Pembayaran** (`docs/TUGAS-DEVELOPER-RIWAYAT-PEMBAYARAN.md`). Akibatnya di PR ini:
> - Pendaftar manual yang **sudah bayar** dicatat lewat `PembayaranService::catat()`:
>   - baris `dp` atau `penuh`, `sumber = manual`;
>   - `metode`, `no_kwitansi`, `bukti_bayar`, `catatan` disimpan di baris pembayaran, **bukan** di kolom `pesan_programs`.
> - Status dan `paid_at` diturunkan oleh service, tidak di-set langsung.
> - `total_tagihan` diisi seperti pesanan publik.
> - Kolom `metode_bayar_manual`, `no_kwitansi`, `bukti_bayar` di bagian 2 **tidak perlu dibuat**. Yang tetap dibuat: `catatan_admin`, `dibuat_oleh`, `alasan_harga_khusus`.
> - Test di bagian 7 butir 1–2 mengecek baris pembayaran, bukan kolom-kolom tadi.

## 0. Kondisi sekarang (kenapa perlu)

- Route `pesan-program` memakai `->except(['create'])`, dan `PesanProgramController@store` kosong. **Admin tidak bisa membuat pendaftaran dari panel.**
- Admin terpaksa mengisi form publik atas nama peserta, lalu mengubah status lewat tombol pensil. Akibatnya:
  - Pesanan tercatat sebagai transaksi Midtrans yang tidak pernah dibayar lewat Midtrans.
  - Kalau admin lupa mengubah status lebih dari 72 jam, pesanan masuk "menggantung" dan **ikut batal** saat super-admin menekan "Tandai batal" massal (#50).
  - Halaman edit memanggil API Midtrans untuk pesanan yang memang tidak ada di sana.
  - Tidak ada catatan cara bayar (tunai/transfer/EDC), nomor kwitansi, atau siapa yang menerima uang.

---

## 1. Keputusan desain (sudah ditetapkan)

| Hal | Keputusan |
|---|---|
| Penanda pesanan manual | `payment_type = 'manual'` dan `midtrans_status = 'manual'`. Konstanta baru `MidtransPaymentService::PAYMENT_TYPE_MANUAL = 'manual'`. |
| Midtrans | **Tidak pernah dipanggil** untuk pesanan manual (sinkron, halaman detail/edit, cron, Tandai batal massal). |
| Biaya admin | `admin_fee = 0`. Tidak ada biaya channel Midtrans. |
| Harga | Dihitung server lewat `PricingService::quote()` yang sama dengan form publik: FULL = `harga`, DP = `harga_dp`. Kode promo/referral boleh dipakai dengan validasi dan kunci kuota yang sama. |
| Harga khusus (nego) | **Hanya super-admin.** Wajib mengisi alasan. Dicatat di log aktivitas (harga sistem vs harga dipakai). |
| Status awal | Dipilih admin: **Sudah bayar** (`paid_full`/`paid_dp`, `paid_at` = tanggal bayar) atau **Belum bayar** (`process_full`/`process_dp`). |
| Omzet dashboard | Pesanan manual yang lunas **masuk** Lunas dan Omzet (bukan Gratis), menurut `paid_at`. |
| Siapa boleh | Admin dan super-admin. |
| Jadwal | Admin hanya bisa memilih jadwal yang **terbuka** (`Program::isScheduleOpenForRegistration`). Super-admin boleh memilih jadwal yang sudah ditutup atau lewat (input susulan), dengan label peringatan di dropdown. |
| Kuota promo/referral | Mengikuti aturan yang ada: dihitung sekali saat lunas oleh `PesanProgramObserver`. Tidak ada perubahan. |

---

## 2. Database (1 migrasi, aditif)

Tabel `pesan_programs`, semua kolom `nullable` supaya data lama tidak berubah:

| Kolom | Tipe | Isi |
|---|---|---|
| `metode_bayar_manual` | `string(30)` | `tunai`, `transfer_langsung`, `edc`, `lainnya` |
| `no_kwitansi` | `string(100)` | Nomor kwitansi/bukti dari kantor |
| `catatan_admin` | `text` | Catatan bebas (mis. "bayar di lokasi Bandung, diterima Sdr. X") |
| `bukti_bayar` | `string` | Path file bukti (opsional), disimpan di disk **private** |
| `dibuat_oleh` | `unsignedBigInteger` | User admin yang menginput. FK ke `users` dengan `nullOnDelete()`. |
| `alasan_harga_khusus` | `string(255)` | Wajib terisi bila harga dioverride super-admin |

- Index: `payment_type`, bila belum ada.
- Migrasi harus idempotent (`hasColumn`), mengikuti pola migrasi lain di repo.
- **Jangan** tambahkan kolom-kolom ini ke `$fillable`. Isi dengan `forceFill`, sama seperti kolom sensitif lain.
- Tambahkan `metode_bayar_manual`, `no_kwitansi`, `dibuat_oleh`, `alasan_harga_khusus` ke `auditAttributes()` di `PesanProgram`.

---

## 3. Backend

### 3.1 Route
`routes/web.php`, grup admin (role `admin|super-admin`):
- Ubah `Route::resource('pesan-program', …)->except(['create'])` menjadi `->except([])`, atau tambahkan `create` secara eksplisit.
- Pastikan `create` dan `store` tidak bentrok dengan `pesan-program/export`.
- Tambahkan `GET pesan-program/{pesanProgram}/bukti-bayar` untuk mengunduh bukti dari disk private. Hanya admin/super-admin.

### 3.2 Form request: `StoreManualRegistrationRequest`
- **Data peserta:** turunkan dari aturan `StoreRegistrationRequest` (semua field identitas, pesan dan label Indonesia yang sama), dengan dua perbedaan:
  - `email` → `required|email:rfc|max:255`. **Tanpa `dns`**: input di lokasi bisa offline, dan admin bertanggung jawab atas isiannya.
  - `jenis_kelamin`, `pendidikan` → pakai pilihan (select) yang sama dengan form publik.
- **Data pembayaran:**
  - `id_program`, `program_schedule_id`: required, exists.
  - `jenis_bayar`: `required|in:FULL,DP`.
  - `status_bayar`: `required|in:sudah,belum`.
  - `metode_bayar_manual`: `required|in:tunai,transfer_langsung,edc,lainnya`.
  - `tanggal_bayar`: `required_if:status_bayar,sudah|date_format:Y-m-d|before_or_equal:today|after:` 1 tahun lalu.
  - `no_kwitansi`: `nullable|string|max:100`.
  - `catatan_admin`: `nullable|string|max:2000`.
  - `bukti_bayar`: `nullable|file|mimes:jpg,jpeg,png,pdf|max:2048`.
  - `promo_code`, `promo_code_id`, `referral_code_id`: sama dengan form publik.
  - `harga_khusus`: `nullable|integer|min:0`. **Ditolak 403 bila pengirimnya bukan super-admin.**
  - `alasan_harga_khusus`: `required_with:harga_khusus|string|max:255`.
  - `konfirmasi_duplikat`: `nullable|boolean` (lihat 3.4).

### 3.3 Action: `App\Actions\Checkout\CreateManualRegistration`
**Jangan menyalin `CreateRegistration`.** Refactor bagian bersamanya:
1. Pindahkan pengecekan kode + kunci kuota + `saveOrder` ke method yang bisa dipakai bersama, mis. `CreateRegistration::simpanDalamTransaksi(array $data, ?CodeSelection, PriceQuote, callable $isiTambahan)`. Alur publik **tidak boleh berubah perilakunya**: semua test checkout yang ada harus tetap lulus tanpa diubah.
2. Di `CreateManualRegistration::handle(array $data, ?CodeSelection $kode, User $admin)`:
   - **Program dan jadwal:** cek jadwal terbuka. Bila jadwal tidak terbuka, hanya super-admin yang lolos; admin mendapat `ValidationException` "Jadwal ini sudah ditutup. Hubungi super-admin untuk input susulan."
   - **Harga:** `PricingService::quote($program, $jenisBayar, 'manual')` dengan **biaya admin dipaksa 0**. Jangan ubah `AdminFeeCalculator`; set `adminFee` 0 di quote untuk jalur manual.
   - **Kode promo/referral:** terapkan seperti alur publik (hanya FULL).
   - **Harga khusus** (super-admin): `harga` diganti nilai override setelah promo. Simpan `alasan_harga_khusus`.
   - **Isi kolom:**
     - `payment_type = 'manual'`, `midtrans_status = 'manual'`, `payment_method = null`, `admin_fee = 0`.
     - `metode_bayar_manual`, `no_kwitansi`, `catatan_admin`, `dibuat_oleh = $admin->id`.
     - `order_id` = uuid (sama dengan publik). **Snap tidak dipanggil.**
   - **Status:**
     - `status_bayar = sudah` → `paid_full`/`paid_dp` sesuai jenis, `paid_at` = `tanggal_bayar` (jam 12:00 WIB, supaya tidak bergeser hari di laporan).
     - `status_bayar = belum` → `process_full`/`process_dp`, `paid_at = null`.
     - Total Rp0 (promo 100%) → tetap `payment_type = 'free'`, ikuti aturan gratis yang ada. Jangan dicatat manual.
   - **Bukti bayar:** simpan ke `Storage::disk('local')`, folder `bukti-bayar/{Y}/{m}`, nama file acak. **Jangan** simpan ke `public/`.
   - **Log aktivitas:** `AuditLog::record('pendaftar_manual_dibuat', $order, [...])` setelah tersimpan. Isinya: program, jadwal, jenis, status, nominal, metode, no_kwitansi, `harga_sistem` vs `harga_dipakai` bila ada override.
     - Model `PesanProgram` hanya mencatat `updated`/`deleted`, jadi pembuatan wajib dicatat eksplisit di sini.

### 3.4 Cek duplikat
Sebelum menyimpan, cek apakah sudah ada pesanan dengan email yang sama (case-insensitive) di jadwal yang sama, statusnya bukan `canceled`, dan belum dihapus.
- **Kalau ada** dan `konfirmasi_duplikat` tidak dicentang: kembali ke form dengan peringatan "Peserta dengan email ini sudah terdaftar di jadwal yang sama (status: …, tanggal: …). Centang konfirmasi bila memang ingin menambah pendaftaran baru." Isian form tetap dipertahankan (`withInput`).

### 3.5 Controller
`PesanProgramController`:
- **`create()`:** kirim daftar program aktif + jadwalnya. Admin hanya mendapat jadwal terbuka; super-admin mendapat semua jadwal, dengan penanda `tertutup`.
  - Parameter `?jenis=webinar` memfilter ke kategori webinar (`WEBINAR_CATEGORY_ID`), supaya tombol di halaman Webinar langsung relevan.
- **`store()`:** panggil action, lalu redirect ke `admin.pesan-program.show` (atau index webinar) dengan pesan sukses: "Pendaftar manual berhasil ditambahkan. Status: Lunas DP / Lunas Penuh / Belum bayar."
- **Error kode promo** atau validasi lain: kembali ke form dengan `withInput()`.

### 3.6 Pesanan manual tidak boleh menyentuh Midtrans
Setiap tempat yang sekarang mengecualikan `PAYMENT_TYPE_FREE` juga harus mengecualikan `PAYMENT_TYPE_MANUAL`. Buat satu helper, mis. `MidtransPaymentService::tanpaMidtrans(PesanProgram|string|null): bool`, lalu pakai di:

| File | Perubahan |
|---|---|
| `MidtransPaymentService::sync()` dan `apply()` (cek ulang di baris terkunci) | Kembalikan hasil baru `RESULT_MANUAL` (atau `RESULT_FREE`) tanpa memanggil API dan tanpa mengubah baris |
| `Console/Commands/SyncPendingPayments` | Kecualikan manual dari query |
| `PesanProgramController@show` | Jangan panggil `sync()` untuk manual |
| `PesanProgramController@edit` | Jangan panggil `Transaction::status()`. Tampilkan label "Manual (tanpa Midtrans)". |
| `CheckoutController@pay` dan view `guest/payment` | Pesanan manual yang belum bayar **tidak** membuka Snap. Tampilkan "Pembayaran untuk pendaftaran ini dilakukan langsung ke admin Trilogika. Hubungi admin." |
| `Helpers/MetaPixelHelper` | Pesanan manual tidak mengirim event Purchase/CompleteRegistration (bukan konversi iklan) |
| `DashboardMetrics` (setelah #50 merge) | Lihat bagian 4 |

---

## 4. Dashboard (koordinasi dengan #50)

Setelah #50 merge, ubah `app/Support/DashboardMetrics.php`:
- **`lunas()`:** manual yang lunas **ikut** (sudah otomatis, karena filternya hanya mengecualikan `free`). Pastikan ada test.
- **`menungguAktif()` dan `menggantung()`:** **kecualikan** `payment_type = 'manual'`. Pesanan manual belum bayar tidak boleh ikut "Tandai batal" massal.
- **Kartu/angka baru "Belum bayar (manual)":** jumlah pesanan manual dengan status `process_*`. Klik mengarah ke daftar pendaftar yang difilter manual + belum bayar. Ini daftar tagihan untuk admin.
- **`periksaKeMidtrans` / `tandaiBatalMenggantung`:** pengaman tambahan. Bila ada manual yang lolos ke daftar kandidat, lewati.

Bila PR ini merge **sebelum** #50, tulis catatan di deskripsi PR dan beri tahu developer #50 agar mengecualikan manual di `menggantung()`.

---

## 5. Tampilan

1. **Tombol** di header halaman **Pendaftaran PBK** dan **Pendaftaran Webinar**: `+ Tambah Pendaftar Manual` (btn-primary), di samping tombol Export.
2. **Form** (`resources/views/pesan_program/create.blade.php`, layout admin):
   - **Bagian A: Data peserta.** Field sama dengan form publik, urutan sama.
   - **Bagian B: Program.** Pilih program → dropdown jadwal (AJAX dari route `program.schedules.json` yang sudah ada). Jadwal tertutup diberi label "(Tertutup, input susulan)".
   - **Bagian C: Pembayaran.**
     - Jenis (Full / DP, dengan nominal otomatis tampil dari program).
     - Status (Sudah bayar / Belum bayar).
     - Metode (Tunai / Transfer langsung / EDC / Lainnya).
     - Tanggal bayar (muncul bila sudah bayar, default hari ini).
     - No. kwitansi, upload bukti, catatan.
     - Kode promo/referral: tombol "Terapkan" memakai endpoint cek kode yang dipakai form publik.
     - **Ringkasan total** (harga, diskon, total). Biaya admin selalu Rp0.
   - **Bagian D (hanya super-admin):** "Harga khusus" + alasan, tersembunyi di balik checkbox "Pakai harga khusus".
   - Tombol **Simpan**. Konfirmasi SweetAlert menampilkan ringkasan: nama, program, jadwal, total, status.
3. **Daftar pendaftar (DataTable):**
   - Badge **"Manual"** di kolom status untuk `payment_type = 'manual'`.
   - Filter dropdown sumber: Semua / Online (Midtrans) / Manual.
4. **Detail pesanan (`show`):**
   - Tampilkan metode bayar manual, no. kwitansi, catatan, diinput oleh siapa, link unduh bukti.
   - Untuk manual, sembunyikan informasi Midtrans.
5. **Ekspor Excel:** tambah kolom `sumber` (online/manual), `metode_bayar_manual`, `no_kwitansi`, `diinput_oleh`.

---

## 6. Setelah dibuat: alur lanjutan harus tetap jalan

Uji manual bahwa pesanan manual yang **lunas**:
- muncul di **Enrollment LMS** (`Admin/EnrollmentController` memakai `status IN (paid_full, paid_dp)`), dan bisa di-enroll;
- bisa **Export to Peserta** dan **Promote to Alumni** (tombol yang sudah ada);
- bisa diubah statusnya lewat tombol pensil (Paid DP / Paid Full / Canceled), dan perubahannya tercatat di Log Aktivitas;
- masuk Omzet dashboard sesuai tanggal bayar.

---

## 7. Test wajib (Feature, SQLite)

1. Admin membuat pendaftar manual **sudah bayar FULL**: hasilnya `paid_full`, `payment_type = manual`, `admin_fee = 0`, `paid_at` = tanggal bayar, `dibuat_oleh` terisi, satu baris log `pendaftar_manual_dibuat`.
2. **DP sudah bayar:** `harga` = `harga_dp`, status `paid_dp`.
3. **Belum bayar:** status `process_*`, `paid_at` null. Pesanan **tidak** masuk `menggantung()` walau umurnya lebih dari 72 jam.
4. **Midtrans tidak pernah dipanggil:** mock `MidtransPaymentService` atau facade `Transaction` dengan expectation `never()`, untuk store, show, edit, `payments:sync-pending`, dan Tandai batal massal.
5. **Halaman bayar** (`pay`) untuk pesanan manual tidak membuat Snap token dan menampilkan pesan "hubungi admin".
6. **Kode promo:**
   - diskon diterapkan;
   - kuota dihitung sekali saat lunas (cek `code_usage_counted_at`);
   - kode yang kuotanya penuh ditolak dengan pesan yang sama seperti form publik.
7. **Harga khusus:**
   - admin biasa yang mengirim `harga_khusus` mendapat 403;
   - super-admin berhasil, tanpa alasan → 422;
   - log berisi harga sistem vs harga dipakai.
8. **Jadwal tertutup:** admin ditolak, super-admin diterima.
9. **Duplikat:** tanpa konfirmasi → kembali ke form dengan peringatan dan isian tetap; dengan konfirmasi → tersimpan.
10. **Bukti bayar:**
    - tersimpan di disk private;
    - tidak bisa diakses lewat URL publik;
    - route unduh menolak tamu dan user non-admin;
    - file `.php`/`.svg` ditolak.
11. **Tamu dan alumni** tidak bisa membuka `create`/`store` (redirect login / 403).
12. **Dashboard:** manual lunas masuk `lunas()` dan omzet, tidak masuk `gratis()`.
13. **Regresi:** semua test checkout publik, `DashboardMetricsTest`, `TandaiBatalMenggantungMidtransTest` tetap lulus **tanpa diubah**, kecuali penambahan kasus manual.

---

## 8. Di luar cakupan PR ini (catat, jangan dikerjakan)

- **Pencatatan pelunasan DP dengan nominal terpisah.** Saat status diubah dari Paid DP ke Paid Full, kolom `harga` tetap berisi nominal DP, sehingga omzet tidak memuat pelunasannya. Ini berlaku untuk pesanan online maupun manual.
  - Perlu keputusan CEO: tabel `pembayaran_pesanan` (riwayat cicilan) atau kolom `nominal_pelunasan` + `dilunasi_at`.
  - Jadikan PR terpisah setelah ada keputusan.
- **Impor massal pendaftar dari Excel** (untuk in-house training satu instansi). Bisa memakai action yang sama nanti.

---

## 9. Checklist deploy

1. `php artisan migrate` (1 migrasi aditif, aman).
2. `php artisan config:clear && php artisan route:clear && php artisan view:clear`.
3. Pastikan folder `storage/app/bukti-bayar` bisa ditulis (`chmod 775` di cPanel bila perlu).
4. **Uji di produksi** dengan satu pendaftar manual ke program uji:
   - buat → cek detail → cek dashboard;
   - ubah ke Canceled;
   - hapus (super-admin).

---

## 10. Format laporan PR

- Ringkasan perubahan per bagian (2–6).
- Screenshot form create (admin dan super-admin), daftar dengan badge Manual, dan detail pesanan manual.
- Output `php artisan test` (jumlah lulus) dan `vendor/bin/pint --test` pada file baru.
- Konfirmasi tertulis bahwa tidak ada test lama yang diubah, kecuali yang disebut di bagian 7 butir 13.

---

## Prompt siap tempel untuk developer

> Kerjakan `docs/TUGAS-DEVELOPER-PENDAFTAR-MANUAL.md` di branch `claude/pendaftar-manual` dari `main` terbaru, sebagai satu PR.
>
> Intinya: tombol "+ Tambah Pendaftar Manual" di halaman Pendaftaran PBK dan Webinar, untuk peserta yang bayar langsung di kantor/lokasi.
> - Pesanan manual ditandai `payment_type = 'manual'`, tidak pernah memanggil Midtrans, dan biaya adminnya Rp0.
> - Harga dihitung lewat `PricingService` (promo/referral tetap berlaku). Harga khusus hanya untuk super-admin, dengan alasan wajib.
> - Status awal bisa lunas atau belum bayar. Pesanan manual yang belum bayar dikecualikan dari "menggantung" dan dari Tandai batal massal.
> - Pembuatan dicatat ke `AuditLog`.
>
> Refactor `CreateRegistration` supaya logika kode/kuota dipakai bersama; **jangan disalin**, dan perilaku checkout publik tidak boleh berubah.
>
> Ikuti keputusan desain di bagian 1 apa adanya. Penuhi 13 test di bagian 7. Laporkan dengan format bagian 10.
>
> Pelunasan DP dengan nominal terpisah dan impor Excel **di luar cakupan**.
