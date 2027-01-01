# Tugas Developer: PR lanjutan integrasi FMS (syarat sebelum go-live FMS)

> Catatan: ditulis sebelum keputusan #132; tanggal di dalamnya (termasuk 1 Feb 2027 dan perkiraan pertengahan Februari) tidak berlaku. Go-live mengikuti syarat di CHECKLIST-DEPLOY-INTEGRASI-FMS.md.
> Catatan 1 Jan 2027: bawaan `FMS_EMAIL_PELUNASAN_HARI` kini **1** (H-1) dan teks pengganti batas kini "sebelum pelaksanaan diklat dimulai" (keputusan CEO atas PR #80); angka 7 dan kalimat lama di dokumen ini tidak berlaku. Lihat checklist bagian 6.

**Tanggal:** 22 Des 2026
**Base:** `main` setelah PR #66 di-merge. Bila #66 belum di-merge, buat branch dari `claude/fms-integration-ypdl2e` dan rebase ke `main` setelah #66 masuk. Satu PR.
**Judul PR:** `FMS lanjutan: cron tanpa proc_open, eskalasi galat, email DP/kwitansi, email tersamar, retensi 90 hari`
**Estimasi:** ±1,5–2 hari kerja.
**Migrasi:** diusahakan **tanpa migrasi**. Bila F-2 benar-benar butuh kolom, buat satu migrasi aditif dan idempoten, lalu jelaskan alasannya di PR.

Keputusan pemilik yang menjadi dasar dokumen ini (22 Des 2026):

| Kode | Keputusan |
|---|---|
| D3/D7 | Email invoice/kwitansi **disetujui** dan akan dinyalakan sejak go-live, dengan tambahan pada F-3. Tanpa promosi atau diskon di badan email. |
| R-3 | Email peserta di Log Aktivitas **disamarkan**. |
| R-8 | Eskalasi galat program **wajib** sebelum go-live. |
| D8 | Retensi payload **90 hari** (bukan 365), sama dengan LMS. |
| D2, D4–D6, D9–D14 | Default PR #66 **disetujui apa adanya**. |
| **Go-live (D1)** | **Mengikuti keputusan resmi #104** (CEO, 22 Des 2026), menggantikan K-U1 (1 Feb 2027): go-live FMS **sesudah tutup buku akrual Januari 2027** dan sesudah PR FMS #6 ada di produksi; saldo awal akun Midtrans mulai 1 Jan 2027. Target praktis: H+1 setelah tutup buku Januari (sekitar pertengahan Februari 2027). `FMS_GO_LIVE_DATE` diisi tanggal itu saat fitur dinyalakan. Pembayaran web sebelum tanggal itu (termasuk 1 Feb sampai go-live) tetap dicatat manual oleh Finance, dan `fms:cocokkan-outbox --sejak` tidak boleh sebelum tanggal go-live. |

---

## F-1. Cron Laravel tanpa `proc_open` (PRIORITAS TERTINGGI)

**Masalah.** Di server produksi (cPanel), `proc_open` **dimatikan untuk PHP CLI**. Ini terbukti saat deploy 15 Des: `composer install` gagal di `package:discover` dengan pesan *"The Process class relies on proc_open, which is not available"*. `$schedule->command(...)` menjalankan setiap command lewat Symfony Process, yang memakai `proc_open`. Akibatnya `php artisan schedule:run` **tidak bisa menjalankan satu pun command terjadwal**, termasuk yang sudah ada sejak lama:
- `payments:sync-pending` (jaring pengaman webhook Midtrans);
- `audit:prune-auth`, `activitylog:clean`, `auth:clear-resets`;
- semua command FMS (`fms:kirim-outbox` tiap menit, dan lainnya).

**Perbaikan.** Jalankan command terjadwal **di dalam proses yang sama** (`Artisan::call`) bila `proc_open` tidak tersedia:

1. Buat helper privat di `app/Console/Kernel.php`, misalnya `jadwalkan(Schedule $schedule, string $perintah): Event`:
   - bila `function_exists('proc_open')` dan tidak ada di `disable_functions` → `$schedule->command($perintah)` (perilaku sekarang);
   - bila tidak → `$schedule->call(fn () => Artisan::call($perintah))->name($perintah)`. `name()` **wajib**, karena `withoutOverlapping()` pada callback butuh nama.
2. Pakai helper itu untuk **semua** entri di `schedule()`, tanpa mengubah frekuensi, `withoutOverlapping`, atau `when()` yang sudah ada.
3. Hasil `Artisan::call` yang bukan 0 → `Log::warning` (nama command dan exit code saja).
4. **Satu kegagalan tidak boleh menghentikan command lain** dalam putaran `schedule:run` yang sama. Bungkus callback dengan try/catch, catat nama command dan kelas galat, lalu lanjut.
5. Tambahkan pengecekan di `php artisan fms:status` (atau command baru `app:cek-jadwal`) yang mencetak: `proc_open` tersedia ya/tidak, mode jadwal yang dipakai, dan waktu terakhir tiap command berhasil. Waktu terakhir disimpan di cache dengan kunci `jadwal:terakhir:{nama}`, diisi oleh callback. Dengan ini tim bisa memastikan cron benar-benar jalan.

**Catatan operasional (bukan kode).** Pastikan crontab server berisi:
```
* * * * * cd ~/public_html && php artisan schedule:run >> /dev/null 2>&1
```

## F-2. Eskalasi galat program per baris (R-8)

**Masalah.** Di `FmsPengirimOutbox::jalankan()` (±baris 97–105), galat tak terduga pada satu baris (`catch (Throwable)`) **menghentikan seluruh putaran** (`break`). Baris yang sama dicoba lagi 5 menit kemudian tanpa batas. Satu data rusak menahan invoice peserta lain, tanpa masuk daftar "Perlu tindakan".

**Perbaikan.**
1. Galat pada satu baris → `lepaskanSetelahGalat()` seperti sekarang, lalu **`continue`** ke baris berikutnya, bukan `break`.
2. Tetap `break` untuk galat yang berarti koneksi database bermasalah (`AuditLog::mematikanTransaksi($e)` atau putus koneksi). Batasi juga **maksimal 5 galat per putaran**: setelah itu berhenti, untuk mencegah badai galat.
3. **Setelah 3 galat program berturut-turut pada baris yang sama**, baris menjadi `NEEDS_ADMIN` dengan alasan baru `GALAT_PROGRAM`, sehingga masuk `scopePerluTindakan`, badge sidebar, dan filter. Hitung dari riwayat `fms_outbox_percobaan` (tipe galat sejak percobaan sukses atau kirim ulang terakhir), tanpa kolom baru bila memungkinkan.
4. Tambahkan teks alasan `GALAT_PROGRAM` di `FmsAlasan`: *"Terjadi galat program berulang saat mengirim. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang."*
5. "Kirim ulang" oleh admin mereset hitungan.
6. Terapkan pola yang sama di `FmsPengirimEmail` dan `FmsPemeriksaStatus` bila keduanya punya `break` pada galat per baris.

## F-3. Isi email invoice (DP) dan kwitansi (lunas)

Ubah `FmsEmailIsi`, `invoice-peserta.blade.php`, `kwitansi-peserta.blade.php`, dan `teks-peserta.blade.php`.

### F-3a. Invoice DP: sisa tagihan dan cara pelunasan
Tambahkan blok di bawah rincian pembayaran:

> **Sisa pembayaran: Rp {sisa}**
> Mohon dilunasi paling lambat **{batas}**.
> Untuk pelunasan, hubungi admin melalui WhatsApp: **[Lunasi via WhatsApp]**

- **Sisa** = total tagihan dikurangi total dibayar, diambil dari `RingkasanPembayaran`/`TagihanResolver` yang sudah ada. **Jangan menghitung ulang rumus.** Bila sisa ≤ 0, blok tidak ditampilkan.
- **Batas pelunasan** = tanggal mulai jadwal dikurangi `FMS_EMAIL_PELUNASAN_HARI` hari (config baru, bawaan `7`), dalam WIB. Kalau tanpa jadwal (self-paced), atau batas itu sudah lewat saat email dikirim, gunakan teks *"sebelum kelas dimulai"*.
- **Tombol WhatsApp** memakai `wa_url()` yang sudah ada, dengan pesan terisi: *"Halo Admin, saya {nama} ingin melunasi pembayaran program {judul} (No. {nomor invoice})."* Nilai dinamis wajib di-encode dan dibatasi panjangnya. Kalau `wa_number()` kosong, tombol disembunyikan.

### F-3b. Kwitansi lunas: langkah berikutnya
Tambahkan blok **"Langkah berikutnya"**:
- Program terhubung LMS (`program.lms_course_id` terisi): *"Akses kelas online Anda di {LmsService::loginUrl()}. Bila belum punya password, cek email 'Atur password' dari LMS atau gunakan 'Lupa password'."* Kalau `loginUrl()` null, baris ini dihilangkan.
- Program lain: *"Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis."* Ditambah tautan WhatsApp admin.

### F-3c. Aturan isi
- **Tanpa promosi, diskon, atau banner** di invoice dan kwitansi. Paling jauh satu baris di bagian bawah: *"Punya rekan yang butuh pelatihan serupa? Hubungi kami."*
- Semua nilai dinamis tetap melewati `satuBaris()` dan escape. Versi teks (`text/plain`) ikut diperbarui.
- Subjek tidak berubah.

## F-4. Email peserta disamarkan di Log Aktivitas (R-3)

- Buat `App\Support\EmailSamar::samarkan(?string $email): string` dengan pola yang sama seperti `NikSamar`. Contoh hasil: `budi.santoso@gmail.com` → `b***@gmail.com`. Email tidak sah atau kosong → `-`.
- `FmsPenanganan` (±baris 327–332): `email_lama` dan `email_baru` dicatat **tersamar**.
- Pastikan tidak ada jalur lain di kode FMS yang menulis email utuh ke `audit_logs`, `activity_log`, `fms_outbox_percobaan`, atau `laravel.log`. Tambahkan tes penjaga yang mencari pola email di ketiga tempat itu setelah semua aksi admin FMS dijalankan.
- Perbarui `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` (baris yang menyatakan email lama/baru tercatat).

## F-5. Retensi payload 90 hari (D8)

- `config/fms.php`: bawaan `payload_retensi_hari` → **90**. `.env.example`: `FMS_PAYLOAD_RETENSI_HARI=90`.
- Metadata (status, nomor dokumen, `payload_sha256`, waktu) tetap permanen, hanya isi payload yang dikosongkan (perilaku `fms:prune` tidak berubah).
- **Baris yang belum selesai** (PENDING, SENDING, FAILED_RETRYABLE, NEEDS_ADMIN) **tidak dipangkas** walau melewati 90 hari. Pastikan aturan ini sudah benar dan ada tesnya.
- Perbarui dokumen D8 di `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` dan checklist.

## F-6. Test rapuh `FmsKonfigurasiTest`

`it('config bawaan: fitur dan email mati, ...')` gagal bila `.env` berisi blok `FMS_*` kosong (hasil salinan `.env.example`): `base_url` bernilai `''`, bukan `null`. Kode produksi memperlakukan keduanya sebagai "kosong", jadi tesnya yang diperbaiki. Ganti `toBeNull()` dengan pengecekan "kosong" (`null` atau `''`), atau jalankan tes dengan env `FMS_*` dikosongkan eksplisit. Uji di dua kondisi: `.env` gaya CI (`APP_ENV=testing`) dan `.env` hasil `cp .env.example .env`.

---

## Test wajib

1. **F-1:** dengan `proc_open` dianggap tidak tersedia (helper bisa dipalsukan di tes), semua entri jadwal menjadi `CallbackEvent` bernama sama dengan command-nya, dengan frekuensi, `withoutOverlapping`, dan `when()` yang sama. Dengan `proc_open` tersedia, perilaku sama seperti sekarang. `schedule:run` pada mode callback benar-benar menjalankan `payments:sync-pending` (mock service), dan satu command yang melempar galat tidak menghentikan command berikutnya.
2. **F-1:** `fms:status`/`app:cek-jadwal` menampilkan mode dan waktu terakhir berjalan.
3. **F-2:** galat program pada baris A tidak menghentikan baris B dan C dalam putaran yang sama. Setelah 3 galat berturut-turut, A menjadi `NEEDS_ADMIN/GALAT_PROGRAM` dan masuk "Perlu tindakan". "Kirim ulang" mereset hitungan. Galat koneksi database tetap menghentikan putaran. Lebih dari 5 galat dalam satu putaran → berhenti.
4. **F-3a:** invoice DP menampilkan sisa yang benar (DP saja; DP + pelunasan sebagian; sisa 0 → blok hilang), batas = H-7 jadwal (WIB), self-paced atau sudah lewat → "sebelum kelas dimulai", dan tombol WhatsApp ter-encode benar. Nama berisi karakter khusus tidak merusak URL atau HTML.
5. **F-3b:** kwitansi program LMS menampilkan URL login LMS; tanpa `loginUrl` baris hilang; program non-LMS menampilkan teks WhatsApp.
6. **F-3c:** versi `text/plain` memuat sisa dan batas yang sama dengan versi HTML, dan tidak ada kata "diskon" atau "promo" di kedua versi.
7. **F-4:** `EmailSamar` (dataset: email normal, subdomain, satu huruf, kosong, tidak sah). Setelah "Perbaiki email peserta", `audit_logs` hanya memuat versi tersamar. Tes penjaga: tidak ada email utuh di `audit_logs`, `activity_log`, `fms_outbox_percobaan`, maupun log.
8. **F-5:** baris SENT berumur 91 hari payload-nya dikosongkan; berumur 89 hari belum; baris NEEDS_ADMIN berumur 200 hari **tidak** dikosongkan.
9. **F-6:** tes konfigurasi lulus di kedua bentuk `.env`.

Full suite hijau di **dua** kondisi `.env` (gaya CI dan `cp .env.example .env`), `vendor/bin/pint --test` bersih untuk file baru, dan tes lama FMS tidak dilemahkan.

## Checklist deploy (tambahkan ke `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md`)

1. Deploy kode dengan perintah standar (tanpa migrasi, kecuali F-2 menambah satu).
2. Cek crontab: `crontab -l` harus memuat `schedule:run` tiap menit.
3. Tunggu 15 menit, lalu jalankan `php artisan app:cek-jadwal` (atau `fms:status`). `payments:sync-pending` harus tercatat berjalan dalam 10 menit terakhir.
4. Tambahkan `FMS_EMAIL_PELUNASAN_HARI=7` dan `FMS_PAYLOAD_RETENSI_HARI=90` ke `.env` produksi, lalu `php artisan config:cache`.
5. `FMS_ENABLED` dan `FMS_EMAIL_ENABLED` **tetap `false`** sampai uji staging lulus (paling lambat seminggu sebelum go-live) dan tanggal go-live sesuai keputusan #104 (sesudah tutup buku Januari 2027).

## Di luar cakupan

- Pelunasan online lewat Midtrans (ditunda pemilik).
- Fase 2 FMS (pelunasan manual, refund, void).
- Pengalihan e-learning (W-2). Program self-paced ditangani Finance dengan menandai produk `WEB-<id>` "diakui saat terbit" di FMS (keputusan Finance dan akuntan).

## Format laporan PR

- Ringkasan per F-1 sampai F-6 dan file yang diubah.
- Bukti F-1: output `schedule:list` dan uji `schedule:run` di lingkungan dengan `proc_open` dimatikan (`php -d disable_functions=proc_open artisan schedule:run`).
- Contoh render email DP dan kwitansi (HTML dan teks) dari data uji, tanpa data pribadi asli.
- Hasil full suite di dua kondisi `.env`, dan hasil pint.

## Prompt siap tempel untuk developer

```
Kerjakan docs/TUGAS-DEVELOPER-FMS-LANJUTAN.md di repo web-trilogika-utama, base main setelah PR #66 di-merge, satu PR.
Urutan prioritas: F-1 (schedule tanpa proc_open: Artisan::call di dalam proses bila proc_open tidak tersedia, semua entri
jadwal, satu kegagalan tidak menghentikan yang lain, command cek jadwal), F-2 (galat per baris continue + eskalasi
NEEDS_ADMIN/GALAT_PROGRAM setelah 3 kali), F-3 (email DP: sisa tagihan dari service yang ada, batas H-7 jadwal, tombol
WhatsApp; kwitansi: langkah berikutnya LMS/WhatsApp; tanpa promosi), F-4 (EmailSamar di Log Aktivitas), F-5 (retensi 90 hari,
baris belum selesai tidak dipangkas), F-6 (test konfigurasi tahan .env kosong). Usahakan tanpa migrasi. Tulis tes di bagian
"Test wajib", jalankan full suite di dua kondisi .env dan pint, laporkan dengan format di dokumen.
```
