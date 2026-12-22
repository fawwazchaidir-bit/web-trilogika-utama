# Instruksi Developer: Integrasi FMS (pembayaran peserta Midtrans menjadi invoice otomatis di sistem keuangan)

**Tujuan bisnis:** setiap pembayaran peserta yang sudah terverifikasi lewat Midtrans (DP atau bayar penuh) dilaporkan otomatis ke FMS, sistem keuangan lembaga, sehingga invoice (DP) atau kwitansi (lunas) terbit tanpa Finance mengetik ulang, uangnya tercatat di akun kas Midtrans di buku, dan peserta menerima PDF-nya lewat email. Uang peserta **tidak boleh** tertahan atau hilang karena integrasi ini: bila FMS atau email bermasalah, pembayaran di web tetap tercatat, sistem mencoba lagi sendiri, dan yang tidak bisa diperbaiki otomatis diserahkan ke admin dengan penjelasan yang dapat dipahami orang non-teknis.

**Basis:** `main` pada commit `dd449f0` (15 Des 2026).
**Branch:** `claude/fms-integration-ypdl2e`. **Satu PR.**
**Status:** fase 1 (pembayaran Midtrans DP dan penuh) sudah dibangun dan diverifikasi. Fase 2 dan 3 **belum dibangun** (bagian 8). Fitur **mati secara bawaan**: dengan `.env` bawaan, perilaku situs dan seluruh tes lama tidak berubah. **Pembaruan 21 Des 2026 (tahap W, kontrak v1.2):** payload kini membawa `fraudStatus` (keputusan CEO #113) dan katalog alasan menjadi 18 (`FRAUD_NOT_ACCEPTED`, `TAX_PROFILE_MISMATCH`); keputusan CEO #104 sampai #117 menjadi acuan resmi go-live (bagian 2.1). Ringkasannya ada di bagian 4.6.
**Kontrak:** `docs/INTEGRASI-WEB-UTAMA.md` **v1.2** di repositori FMS, dibaca pada commit `edc593f9086f53b15ff2cbfb6b6aec64db682004` (21 Des 2026): payload §5.1 (termasuk `payment.midtrans.fraudStatus`), katalog error §7 (18 alasan), tanggung jawab web §9 (butir 13 dan 14 untuk v1.2), prasyarat go-live §11, deviasi v1.1 ke v1.2 §15c, panduan uji §17 (skenario 18a sampai 18e). Pembangunan tahap awal membaca v1.1 (commit `203a868`, lalu `f983586`); v1.2 hanya **aditif** di bentuk kabel (satu bidang opsional baru dan dua alasan penolakan baru), jadi semua yang dibangun untuk v1.1 tetap berlaku. Dokumen ini tidak menyalin kontrak; bila keduanya berbeda, kontrak yang berlaku.
**Catatan sisi web (K-U1, belum bernomor resmi):** go-live web 2027-02-01; pesanan web sebelum go-live tetap diproses manual dan tidak dikirim ke FMS; usulan mundur ke 2027-03-01 bila G-W3 belum lulus pada 28 Januari 2027 (pemilik dapat mengubah; developer tidak menggeser tanggal sendiri). Ini berbeda dari syarat waktu resmi #104; lihat banner rekonsiliasi di `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md`.
**Wajib dibaca dulu:**
- `app/Services/Payment/PembayaranService.php` (`catatDariMidtrans`) dan `app/Services/Payment/MidtransPaymentService.php`
- `docs/TUGAS-DEVELOPER-RIWAYAT-PEMBAYARAN.md` (buku pembayaran dan prinsip satu pintu tulis)
- `docs/LMS-WEBHOOK-HMAC.md` (pola HMAC yang sudah ada; FMS memakai skema `FMS1-HMAC-SHA256` yang berbeda)
- `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` (deploy, go-live, rollback)

---

## 0. Kondisi sebelum integrasi (kenapa perlu)

- Semua jalur Midtrans (webhook, callback browser, sinkron di halaman detail, cron `payments:sync-pending`) bermuara di `PembayaranService::catatDariMidtrans`, yang menulis satu baris `pembayaran_pesanan` per transaksi. FMS tidak diberi tahu apa pun; Finance mengetik invoice dan pembayaran secara manual.
- Peserta belum menerima email invoice atau kwitansi dari web (tidak ada folder `app/Mail`).
- `transaction_id` Midtrans tidak disimpan di mana pun (hanya hidup di objek transaksi saat dicatat), padahal kontrak FMS mewajibkannya.
- Pesanan gratis dan pesanan manual (admin menerima uang langsung) tidak melewati `catatDariMidtrans`, jadi otomatis di luar integrasi ini.

---

## 1. Prinsip desain (sudah ditetapkan)

1. **Webhook tidak pernah memanggil FMS.** Satu-satunya efek baru di jalur uang adalah satu `INSERT` baris outbox (`fms_outbox`) di transaksi database yang **sama** dengan baris buku pembayaran. Pengiriman ke FMS dan pengiriman email dikerjakan command terjadwal. Tidak ada HTTP, email, atau antrean di jalur webhook, callback, atau sinkron (dijaga tes dengan `Http::assertNothingSent()`).
2. **Hook tidak pernah menahan uang.** Penulisan outbox berjalan di savepoint; galat biasa (tabel belum dimigrasi, kunci unik, galat program) ditelan dan dilaporkan tanpa data pribadi, lalu `fms:cocokkan-outbox` membuat baris yang terlewat. Hanya deadlock dan koneksi putus yang dilempar ulang supaya Laravel membatalkan transaksi dengan bersih (pola `AuditLog::tahanGagal`).
3. **Outbox adalah sumber kebenaran pengiriman.** Payload dibekukan sekali sebagai **string JSON**; byte yang sama dipakai untuk hash, tanda tangan, kirim, dan kirim ulang. Ledger yang berubah belakangan (void, refund, pelunasan manual) tidak mengubah apa yang sudah dilaporkan.
4. **Dua mesin status yang terpisah:** `status_sinkron` (ke FMS) dan `status_email` (ke peserta). Kegagalan SMTP tidak pernah mengubah status sinkron; invoice di FMS tidak ikut gagal karena email peserta bermasalah.
5. **Idempotensi berlapis:** `midtrans_order_id` unik di buku, lalu `pembayaran_pesanan_id` unik dan `event_id` unik di outbox, lalu `Idempotency-Key` stabil (`wp:<externalId>`), lalu kunci alami `externalId` di FMS.
6. **Mati secara bawaan, tanpa rahasia wajib.** Syarat menyala: `FMS_ENABLED=true`, `FMS_BASE_URL` origin sah, `FMS_KEY_ID` dan `FMS_SECRET` terisi, `FMS_GO_LIVE_DATE` tanggal sah. Kurang satu = fitur mati (satu warning log per jam yang hanya menyebut NAMA kunci). Konfigurasi FMS **tidak** masuk `REQUIRED_PRODUCTION_CONFIG`: kredensial kosong tidak boleh mematikan situs.
7. **Web adalah sumber kebenaran uang peserta.** Tidak ada kode FMS yang menulis ke buku pembayaran atau pesanan (tindakan admin "Perbaiki email peserta" hanya menulis kolom email isian pendaftaran).
8. **Tanpa data pribadi di log, riwayat, halaman admin, dan Activity Log.** Yang dicatat hanya uuid pesanan, id baris buku, status HTTP, `reason` yang sudah dibersihkan, `X-Request-Id`, dan durasi. Teks bebas dari FMS tidak pernah disimpan; pesan untuk admin berasal dari katalog `FmsAlasan`.

---

## 2. Keputusan desain D1 sampai D15

Semua nilai di bawah adalah **default konservatif yang dipakai pengembang**, kecuali butir yang kolom "Persetujuan pemilik"-nya menyebut **resmi** disertai nomor keputusan di `docs/BUSINESS-DECISIONS.md` (#104 sampai #117, jawaban CEO 21 Des 2026, bagian 2.1). **Perlu persetujuan** = belum ada nomor resmi, jadi belum disetujui; tidak ada butir yang dinyatakan disetujui tanpa nomor. Kolom "Menahan" menyebut apa yang tidak boleh dilakukan sebelum diputuskan. Perubahan keputusan tidak mengubah skema database, kecuali D8 (hanya nilai env) dan D12.

| Id | Keputusan | Default yang dipakai, perlu persetujuan | Persetujuan pemilik | Menahan |
|---|---|---|---|---|
| D1 | Tanggal go-live web | `FMS_GO_LIVE_DATE` sama dengan go-live kredensial di FMS, diisi bersamaan **paling terakhir** setelah semua checklist hijau; sebelum itu hook tidak menulis apa pun. ~~Rekomendasi: go-live >= 2027-01-01~~ **Syarat waktunya kini resmi (#104):** go-live setelah tutup buku akrual Januari 2027 selesai dan PR #6 terpasang di produksi, paling cepat Februari 2027 | **resmi (#104) untuk syarat waktunya**; tanggal pastinya belum ditetapkan secara resmi (rujukan sisi web 2027-02-01, K-U1, belum bernomor; lihat banner rekonsiliasi di checklist) | go-live |
| D2 | Izin tombol | Kirim ulang dan Kirim ulang email: admin dan super-admin. Bangun ulang payload, Tandai ditangani manual (alasan wajib), Perbaiki email peserta: super-admin saja | perlu persetujuan | tidak ada |
| D3 | Templat email | Pengirim `MAIL_FROM_ADDRESS`, Reply-To `CONTACT_EMAIL`, dua templat (INVOICE untuk DP, KWITANSI untuk lunas; dipilih menurut `documentType` PDF dari FMS), tanpa BCC. Sakelar `FMS_EMAIL_ENABLED` (bawaan `false`) | email ke peserta dikirim website dengan templat yang disetujui pemilik: **resmi (#114, butir 3.5)**; **teks templat ini sendiri tetap perlu persetujuan pemilik (belum ada)** | `FMS_EMAIL_ENABLED=true` |
| D4 | Memperbaiki email yang tidak sah | Aksi kecil super-admin "Perbaiki email peserta" (tercatat di Activity Log), lalu "Bangun ulang & kirim" | email kosong atau tidak sah tidak dikirim ke FMS dan ditandai "perlu tindakan admin": **resmi (#114, butir 3.3)**; bentuk aksi "Perbaiki email peserta" perlu persetujuan | tidak ada |
| D5 | Nama peserta di luar batas FMS | Lebih dari 150 karakter: lipat spasi lalu potong 150. Kurang dari 2 karakter: `NEEDS_ADMIN` | perlu persetujuan | tidak ada |
| D6 | Ledger berubah setelah invoice terbit (pelunasan manual, refund, void, anggap lunas) | **Tidak diblokir** dan **tidak diteruskan** ke FMS; panel detail menampilkan peringatan baca-saja; SOP: admin memberi tahu Finance | perlu persetujuan | tidak ada |
| D7 | Email otomatis | Untuk DP (invoice) dan pembayaran penuh (kwitansi) | perlu persetujuan | `FMS_EMAIL_ENABLED=true` |
| D8 | Retensi | Riwayat percobaan 90 hari; payload beku dikosongkan setelah 365 hari (metadata dan sidik jari tetap). Berbeda dari retensi LMS 90 hari (K-U2); jangan diubah sebelum pemilik memutuskan | perlu persetujuan | tidak ada |
| D9 | Latensi | Cukup cron per menit (invoice dan email 1 sampai 3 menit setelah bayar), tanpa pengiriman segera | perlu persetujuan | tidak ada |
| D10 | Pemberitahuan "perlu tindakan" | Badge sidebar dan filter daftar saja; tanpa email atau WhatsApp otomatis ke admin | perlu persetujuan | tidak ada |
| D11 | Pembayaran antara go-live FMS dan deploy web | `fms:cocokkan-outbox --dry-run --sejak=YYYY-MM-DD`; baris susulan dikirim ke FMS tetapi **tidak pernah diemail** otomatis (`status_email = DILEWATI`). Go-live dan hari menyala sama (2027-02-01), jadi jendela ini kosong; `--sejak` tidak boleh sebelum 2027-02-01 (pesanan Januari 2027 tetap manual) | perlu persetujuan | tidak ada |
| D12 | Penamaan dan menu | Tabel `fms_outbox`; item "Sinkron FMS" di grup Pembayaran, terlihat admin dan super-admin | perlu persetujuan | tidak ada |
| D13 | `transaction_id` Midtrans | Disimpan permanen di buku (dua kolom nullable baru di `pembayaran_pesanan`, diisi di `simpanBaris`). Baris lama tanpa kolom itu: id diambil dari API Midtrans **hanya** oleh `fms:cocokkan-outbox` dan "Bangun ulang", tidak pernah di jalur webhook; status jatuh ke `capture` untuk `credit_card`, selain itu `settlement`; id tidak diketahui sama sekali = `NEEDS_ADMIN`. **Kontrak v1.2:** `fraud_status` tidak disimpan di buku (tanpa kolom ketiga: jalur uang tidak disentuh); baris berstatus `capture` mengambilnya dari Midtrans pada jalur yang sama (bagian 4.6) | keputusan teknis; tidak perlu persetujuan bisnis | tidak ada |
| D14 | Jadwal self-paced | Tanggal jadwal **dihilangkan** (dikirim tanpa jadwal), bukan rentang 10 tahun. Berlaku juga bila salah satu sisi kosong atau rentang > 366 hari inklusif | **resmi (#116)**: rentang program > 366 hari = tanpa jadwal, jadwal satu sisi = tidak lengkap; akibatnya di FMS: pesanan tanpa jadwal sah pada invoice >= 1 Jan 2027 ditolak ke kotak Pengecualian (#115); lihat checklist bagian 5 | tidak ada |
| D15 | Pertanyaan hosting | Daftar pertanyaan di checklist (IP keluar tetap, versi PHP dan MySQL, cron tiap menit, batas email per jam, `exec`, NTP). Bukan kode | **perlu dijawab** | uji staging |

Perilaku kontrak v1.1 yang dipatuhi sisi web:

- `scheduleStart` dan `scheduleEnd` = tanggal kalender WIB (`YYYY-MM-DD`), keduanya atau tidak sama sekali, selesai >= mulai, inklusif <= 366 hari. Rentang terbalik dikirim apa adanya agar FMS menjawab `PROGRAM_PERIOD_INVALID` (data jadwal salah di web).
- Alasan `PROGRAM_PERIOD_REQUIRED`, `PROGRAM_PERIOD_INVALID`, dan `SETTLED_BY_CREDIT_NOTE` menjadi `NEEDS_ADMIN` (permanen sampai diperbaiki). "Kirim ulang" memakai kunci baru `wp:<externalId>:r<n>`.
- Saat membaca status (`GET`), "selesai" ditentukan dari `settledByCreditNote` atau (`ISSUED` dan `payable <= 0`), bukan dari `balance` atau `paymentStatus`.

Perilaku kontrak v1.2 yang dipatuhi sisi web (keputusan CEO #113 dan #110):

- `payment.midtrans.fraudStatus` = `fraud_status` Midtrans **apa adanya** (`accept`, `challenge`, `deny`; huruf kecil), dibaca dari **objek transaksi** (hook webhook; hasil `fetchStatus` pada pencocokan celah dan "Bangun ulang"). Buku pembayaran tidak menyimpannya (tidak ada kolom baru; jalur uang tidak disentuh). Dikirim untuk semua pembayaran bila diketahui; untuk `settlement` yang tidak diketahui kuncinya dihilangkan (opsional di FMS, hanya informasi).
- FMS hanya menerima `transactionStatus = capture` bila `fraudStatus = accept` dan **tidak menganggap "tanpa kabar" sebagai accept**. Karena itu `capture` yang fraud status-nya tidak diketahui (Midtrans tidak mengirimnya, atau baris buku tanpa objek transaksi) **tidak dikirim dan tidak ditebak**: baris menjadi `NEEDS_ADMIN` dengan alasan lokal `FRAUD_STATUS_TIDAK_DIKETAHUI` (pesan Indonesia tanpa data pribadi, payload kosong). **Bangun ulang & kirim** (super-admin) mengambil status dari Midtrans (`fetchStatus`) dan memulihkannya bila Midtrans kini mengirim `accept`; bila tetap tidak diketahui, baris tetap menunggu dan kunci idempotensi tidak terbuang. Baris `settlement` tidak memanggil Midtrans.
- Kode web yang membaca `fraud_status` kosong sebagai `accept` (`MidtransPaymentService::apply`, untuk memutuskan lunas) **tidak diubah** (perilaku pembayaran tetap): `capture` + `challenge` tidak pernah tercatat lunas (status `pending`), sedangkan `capture` tanpa `fraud_status` tetap tercatat lunas seperti sebelumnya, tetapi **tidak dilaporkan** ke FMS sampai fraud status-nya diketahui. Bila `capture` + `challenge` atau `deny` ternyata tercatat (di luar dugaan), nilainya dikirim apa adanya supaya FMS menolaknya (`FRAUD_NOT_ACCEPTED`) dan Finance melihatnya.
- Dua alasan baru menjadi `NEEDS_ADMIN` permanen tanpa coba lagi otomatis (katalog menjadi 18): `FRAUD_NOT_ACCEPTED` (Midtrans yang memutuskan; "Proses ulang" di FMS tidak membantu; jalannya "Bangun ulang & kirim" setelah Midtrans menyetujui, atau Finance menandai selesai bila ditolak) dan `TAX_PROFILE_MISMATCH` (profil pajak FMS berstatus PKP; Administrator FMS mengoreksi lalu Finance menekan "Proses ulang" atau admin web menekan "Kirim ulang" dengan kunci baru). Web tidak mengirim PPN dan tidak perlu mengubah apa pun untuk `TAX_PROFILE_MISMATCH`.

### 2.1 Keputusan CEO 21 Des 2026 (#104 sampai #117) dan prasyarat go-live sisi web

Dicatat resmi di `docs/BUSINESS-DECISIONS.md` (repositori FMS). Hanya butir yang punya nomor di bawah yang boleh disebut "resmi"; butir D lain tetap default yang perlu persetujuan. Kolom "Status di web" berisi hasil periksa kode apa adanya.

| Nomor | Isi keputusan (ringkas) | Status di web |
|---|---|---|
| #104 | Integrasi dimajukan: go-live **setelah tutup buku akrual Januari 2027 selesai dan PR #6 terpasang di produksi** (paling cepat Februari 2027). Akun kas Midtrans dibuat dengan tanggal saldo awal >= 1 Jan 2027, di luar pembekuan 23 Des 2026 sampai 5 Jan 2027 (menggantikan WI-2). Merge PR integrasi tetap mengikuti #98 | Belum waktunya go-live: `FMS_ENABLED=false` dan `FMS_GO_LIVE_DATE` kosong sampai syarat terpenuhi. Rekomendasi lama "go-live >= 2027-01-01" dan "akun dibuat sebelum Desember 2026 ditutup" **tidak berlaku lagi** (dokumen ini dan checklist sudah diperbarui) |
| #105 | Bukti di staging bahwa status bayar berasal dari **webhook server Midtrans** (bukan hanya callback browser), disaksikan Administrator, sebelum go-live | Hasil periksa kode (21 Des 2026): web **sudah memakai webhook server**. `POST /api/payments/midtrans/notification` (`routes/api.php`, `MidtransNotificationController`) memeriksa `signature_key` (SHA-512 dari order_id, status_code, gross_amount, dan server key; tidak sah = 403), lalu **mengambil ulang status dari API Midtrans** (`MidtransPaymentService::sync` dan `fetchStatus`) dan baru mencatat lewat `catatDariMidtrans`; isi notifikasi hanya pemicu. Callback browser `POST /pay-success/{uuid}` juga tidak memercayai browser (server mengecek ke API Midtrans), dan cron `payments:sync-pending` (tiap 10 menit) menjadi jaring pengaman. **Yang belum ada:** bukti staging itu sendiri. Dari kode tidak dapat diketahui apakah Notification URL di dasbor Midtrans sudah menunjuk ke situs, dan buku pembayaran tidak mencatat jalur mana (webhook, callback, atau cron) yang mencatat sebuah pembayaran. Prosedur bukti ada di checklist bagian 4 |
| #106 | Penanggung jawab sisi website: **CEO** | Organisasi; tidak ada kode |
| #107 | Invoice web terbit otomatis oleh pengguna sistem berperan Finance Manager (pengecualian maker != checker), **bersyarat**: (1) pembayaran web dicocokkan **harian** dengan laporan settlement Midtrans (#113), (2) Finance Manager meninjau daftar invoice otomatis **mingguan**, (3) kotak Pengecualian integrasi **bersih** sebelum tutup buku. Peninjau harian: Alfina Nur Atika, cadangan Elva Aditya (#117). Bila salah satu syarat belum berjalan, integrasi **tidak go-live** | Prasyarat go-live sisi web, dikerjakan di FMS dan oleh Finance (pencocokan settlement = paket R7-C2 di sisi FMS, **belum terimplementasi per kontrak v1.2**). Web tidak menyalakan integrasi sebelum ketiganya berjalan (checklist bagian 1) |
| #108 | Akun penampung "Midtrans (dalam penyelesaian)"; pembayaran web wajib masuk akun itu (sistem FMS menolak rekening bank biasa); pencairan ke BCA dicatat Finance sebagai Transfer | Sisi FMS (paket R7-C4, belum terimplementasi per kontrak v1.2). Web tidak mengatur akun penerima |
| #109 | Biaya layanan Midtrans tidak dicatat per transaksi; selisih pencairan: lebih ke 4-2100, kurang ke 6-1800 | Sesuai: web mengirim `amount` tanpa biaya layanan; `serviceFee` dan `grossAmount` hanya informasi |
| #110 | Invoice web tanpa PPN; lembaga non-PKP; **pengaman**: bila `company_settings.isPkp = true`, pesanan web tidak diterbitkan dan masuk Pengecualian `TAX_PROFILE_MISMATCH` | Web tidak mengirim PPN. Penolakan `TAX_PROFILE_MISMATCH` ditangani sebagai `NEEDS_ADMIN` permanen (bagian 4.4 dan 4.6) |
| #111, #112 | Satu pelanggan per peserta (email); hanya pesanan online berbayar setelah go-live | #112 dijaga web (`FmsOutboxService::layak`: sumber `midtrans`, jenis `dp`/`penuh`, bukan gratis/manual/input admin, dibayar sesudah 00:00 WIB tanggal go-live); #111 sisi FMS |
| #113 | `capture` hanya diterima bila `fraud_status = accept`; pembayaran web "belum dicocokkan" sampai cocok dengan laporan settlement; pencocokan **harian** wajib berjalan **sebelum go-live**; pelaksana Alfina Nur Atika, cadangan Elva Aditya (#117) | Fraud status: **dikerjakan di web** (bagian 4.6). Pencocokan harian: prasyarat go-live, sisi FMS dan Finance (belum terimplementasi per kontrak v1.2) |
| #114 | Sembilan pertanyaan terbuka kontrak disetujui sesuai usulan | Yang menyangkut web: (3.3) email kosong atau tidak sah tidak dikirim, ditandai perlu tindakan admin; (3.5) email ke peserta dikirim website dengan templat yang disetujui pemilik (**teks templat belum disetujui**); (3.8) kegagalan permanen yang sudah diperbaiki dikirim ulang dengan kunci baru, anti-ganda tetap; (3.9) hanya kode promo yang dikirim sebagai informasi |
| #115, #116 | Pesanan tanpa jadwal program sah pada invoice >= 1 Jan 2027 ditolak ke Pengecualian (akuntan memutuskan per produk); ketetapan teknis era akrual WI-3 sampai WI-9 dan WI-11 (label "K-1 sampai K-11" diganti WI-1 sampai WI-11) | Web mengirim jadwal sesuai D14 dan menangani `PROGRAM_PERIOD_*` sebagai permanen |
| #117 | Cadangan pencocokan harian dan peninjau kotak Pengecualian: Elva Aditya | Organisasi; masuk checklist |

Yang **tetap perlu persetujuan pemilik** (tanpa nomor resmi): teks email peserta (D3), tanggal pasti go-live (D1), seluruh D2, D4 (bentuk aksinya), D5 sampai D13, dan jawaban hosting (D15, tetap pertanyaan).

---

## 3. Database (2 migrasi, aditif, idempoten)

Berkas: `database/migrations/2026_12_20_100000_add_midtrans_transaksi_to_pembayaran_pesanan_table.php` dan `2026_12_20_100100_create_fms_outbox_tables.php`. Keduanya anonymous class, melewati tabel atau kolom yang sudah ada (`hasTable`/`hasColumn`), tanpa `->change()` dan tanpa doctrine, nama index dan FK eksplisit <= 64 karakter, rupiah tidak disimpan di tabel ini.

### 3.1 `pembayaran_pesanan` (dua kolom nullable)

| Kolom | Tipe | Keterangan |
|---|---|---|
| `midtrans_transaction_id` | string(100) null | `transaction_id` Midtrans; bukan rahasia; batas 100 sama dengan FMS |
| `midtrans_transaction_status` | string(20) null | `settlement` atau `capture` saat uang dicatat |

Hanya `PembayaranService::simpanBaris` pada cabang `catatDariMidtrans` yang mengisinya, dan **hanya bila kolomnya sudah ada** (jendela deploy: kode terpasang sebelum `migrate` tidak boleh membuat setiap settlement gagal dibukukan). Baris lama, manual, dan migrasi tetap NULL. Kedua kolom masuk `auditAttributes()`.

### 3.2 `fms_outbox` (satu baris = satu pembayaran Midtrans yang dilaporkan)

| Kelompok | Kolom | Keterangan |
|---|---|---|
| Kunci | `pesan_program_id` FK `restrictOnDelete`; `pembayaran_pesanan_id` FK `restrictOnDelete` **UNIQUE**; `event_id` string(200) **UNIQUE** (= `externalId`, `midtrans:<uuid>`); `order_uuid` string(36) | Satu baris buku = paling banyak satu event |
| Payload | `payload` text null; `payload_sha256` char(64) null | String JSON beku (bukan tipe `json`, supaya byte tetap sama). NULL hanya untuk baris `NEEDS_ADMIN` yang gagal dibangun. Memuat data pribadi, disembunyikan dari serialisasi |
| Sinkron | `status_sinkron` string(20) default `PENDING`; `alasan` string(60); `pesan_terakhir` string(500); `percobaan`; `resend_seq` (n pada `wp:<externalId>:r<n>`); `idempotency_key` string(128); `next_attempt_at`; `locked_until`; `last_http_status`; `fms_request_id`; `sent_at` | Status: `PENDING`, `SENDING`, `SENT`, `FAILED_RETRYABLE`, `NEEDS_ADMIN`, `IGNORED`, `DISMISSED`. Sengaja bukan `status` agar tidak tertukar dengan `pesan_programs.status` dan tidak terbaca pemindai satu-pintu-tulis |
| Hasil FMS | `fms_invoice_number`; `fms_document_type`; `fms_payment_status` | Dari balasan POST/GET |
| Email | `status_email` (null, `PENDING`, `SENDING`, `SENT`, `FAILED_RETRYABLE`, `NEEDS_ADMIN`, `DILEWATI`); `email_percobaan`; `email_next_attempt_at`; `email_locked_until`; `email_sent_at`; `email_dokumen`; `email_pesan_terakhir` | `email_sent_at` + klaim atomik = pencegah email ganda |
| Penanganan | `dibuat_ulang_oleh` FK users `nullOnDelete`; `diselesaikan_oleh` FK users `nullOnDelete`; `diselesaikan_at`; `catatan_penanganan` string(500) | Audit manusia |

Index: `fms_outbox_status_next_index (status_sinkron, next_attempt_at)`, `fms_outbox_email_next_index (status_email, email_next_attempt_at)`, `fms_outbox_pesanan_index`, `fms_outbox_order_uuid_index`; unik `fms_outbox_pembayaran_unique` dan `fms_outbox_event_unique`.

### 3.3 `fms_outbox_percobaan` (riwayat panggilan)

`fms_outbox_id` FK `cascadeOnDelete`, `tipe` (`POST`, `STATUS`, `PDF`, `EMAIL`, `ULANG`), `idempotency_key`, `http_status`, `kode`, `reason`, `fms_request_id`, `durasi_ms`, `ringkasan` (300), `oleh` FK users `nullOnDelete`, `created_at`. **Tanpa** badan, header, alamat email, atau data pribadi. Dipangkas oleh `fms:prune`.

### 3.4 Catatan MySQL/MariaDB

Panjang kunci: kolom terpanjang yang diindeks adalah `event_id` (unik, 200 karakter x 4 byte utf8mb4 = 800 byte); `midtrans_order_id` di buku pembayaran sudah unik dengan `varchar(255)` (1020 byte), jadi bila migrasi buku pembayaran sudah berhasil di produksi batas ini terbukti cukup. Pada MySQL < 5.7.7 atau MariaDB < 10.2 dengan format baris lama (batas 767 byte) indeks tersebut gagal dengan error 1071; versi produksi ditanyakan di D15 (checklist). Klaim baris memakai `UPDATE ... WHERE` bersyarat (compare-and-swap), tanpa `SKIP LOCKED` dan tanpa fungsi khusus satu mesin. **Rollback `fms_outbox` menghapus seluruh antrean dan riwayat**; backup dulu.

---

## 4. Backend

Namespace `App\Services\Fms` (kode kompatibel PHP 8.1: tanpa `readonly class`, `json_validate`, konstanta bertipe).

### 4.1 Alur

1. **Hook:** `PembayaranService::catatDariMidtrans`, hanya cabang "baris BARU", setelah hitung ulang dan log, sebelum `salin`: `FmsOutboxService::catatAman($locked, $pembayaran, $transaksi)`. Fitur mati = kembali seketika, nol query. Kelayakan (`layak()`): sumber `midtrans`, jenis `dp` atau `penuh`, belum void, bukan gratis atau manual atau input admin, `dibayar_at` pada atau sesudah 00:00 WIB tanggal go-live.
2. **Pembangun payload** (`FmsPayloadBuilder`): memetakan pesanan dan baris buku ke payload kontrak v1.2 dan memvalidasi lokal setara aturan FMS. Yang bisa diperbaiki diam-diam diperbaiki (nama dilipat dan dipotong, telepon tak sah dibuang, teks opsional dipotong); yang tidak mungkin (nama < 2 karakter, email tak sah, harga tak sah, id transaksi tidak diketahui, fraud status kartu `capture` tidak diketahui) menjadi baris `NEEDS_ADMIN` tanpa payload dan tidak dikirim. `programPrice` **diturunkan** = `total_tagihan + discount_amount` (tidak berubah oleh "anggap lunas"); `promoCode` hanya kode promo (bukan referral).
3. **Pengirim** (`fms:kirim-outbox`, tiap menit): klaim atomik, pra-cek (`FmsPraCek`: pembayaran sumber di-void atau refund yang membuat uang bersih <= 0 = `IGNORED`), POST bertanda tangan, klasifikasi respons, jadwal ulang.
4. **Email** (`fms:kirim-email`, tiap menit, hanya bila `FMS_EMAIL_ENABLED`): setelah `SENT`, ambil PDF terkini dari FMS, verifikasi, kirim sebagai lampiran dari memori. PDF **tidak disimpan**.
5. **Pemeriksa status** (`fms:periksa-status`, tiap 30 menit): baris `NEEDS_ADMIN` yang pernah dikirim ditanyakan ke FMS; bila pembayarannya sudah tercatat (Finance menekan "Proses ulang") baris otomatis menjadi `SENT`. Tidak pernah menulis buku atau pesanan.
6. **Pencocok celah** (`fms:cocokkan-outbox`, tiap jam): jaring pengaman hook; anti-join buku ke outbox untuk pembayaran yang terlewat. Baris susulan tidak memicu email.
7. **Pangkas** (`fms:prune`, harian 02:40): retensi D8; tetap berjalan walau fitur mati.

### 4.2 Command dan jadwal (`app/Console/Kernel.php`)

| Command | Jadwal | Opsi | Catatan |
|---|---|---|---|
| `fms:kirim-outbox` | tiap menit, `withoutOverlapping(10)`, hanya bila `FMS_ENABLED` | `--limit` (25), `--detik` (40) | Berhenti pada sirkuit terbuka atau anggaran waktu habis |
| `fms:kirim-email` | tiap menit, `withoutOverlapping(10)`, hanya bila `FMS_ENABLED` **dan** `FMS_EMAIL_ENABLED` | `--limit` (10), `--detik` (40) | Maksimal 8 percobaan lalu `status_email = NEEDS_ADMIN` |
| `fms:periksa-status` | tiap 30 menit, `withoutOverlapping(30)` | `--limit` (50) | Jeda per baris: 25 menit (2 hari pertama), 3 jam (sampai 14 hari), lalu 12 jam |
| `fms:cocokkan-outbox` | tiap jam, `withoutOverlapping(30)` | `--sejak=YYYY-MM-DD`, `--dry-run`, `--limit` (200) | Hanya memperpendek jendela, tidak pernah lebih awal dari go-live (jangan memakai `--sejak` sebelum 2027-02-01); baris berumur > 5 menit |
| `fms:prune` | harian 02:40 | `--dry-run` | Riwayat > 90 hari dihapus per kelompok 1000 id; payload > 365 hari dikosongkan |

Tidak ada worker antrean (`QUEUE_CONNECTION=sync`): semua kerja asinkron adalah command terjadwal, jadi cron `schedule:run` **wajib tiap menit**.

### 4.3 Klien dan penandatangan

- `FmsSigner` (murni): kanonik 7 baris `FMS1-HMAC-SHA256`, `METODE`, `path`, query kanonik, timestamp, nonce, `sha256(badan)`; tanda tangan `hash_hmac('sha256', kanonik, secret)`. Urutan query memakai `strcmp` (bukan `<=>`, yang membandingkan string numerik sebagai angka).
- `FmsClient`: `Http::withBody($json, 'application/json')` (string yang SAMA dengan yang ditandatangani), `withoutRedirecting()`, tanpa `->retry()` (retry dimiliki outbox karena nonce dan tanda tangan harus baru tiap percobaan), timeout 5 / 15 / 30 detik, tangkap galat jaringan. Nonce baru tiap percobaan. `FMS_BASE_URL` harus origin tanpa path (path ikut ditandatangani) dan https di produksi.
- Endpoint: `POST /api/integration/v1/participant-payments`, `GET .../participant-payments/{orderId}`, `GET .../{orderId}/pdf`.

### 4.4 Klasifikasi respons (`FmsKlasifikasi`, murni)

| Respons FMS | Tindakan |
|---|---|
| 200 atau 201 yang badannya memuat invoice bernomor | `SENT`; simpan nomor, jenis dokumen, status; `status_email = PENDING` hanya bila sakelar email menyala. Badan lain (mis. halaman proxy) tidak menutup baris: dicoba lagi paling banyak 3 kali |
| 409 `IDEMPOTENCY_IN_PROGRESS`, 5xx, 408, 425, timeout | `FAILED_RETRYABLE`, kunci SAMA, hormati `Retry-After` |
| 409 `CONCURRENT_DUPLICATE` | sekali: kunci baru `:r<n>` setelah 15 detik; kedua kali jadwal biasa |
| 401, 403, 429, 503, 3xx, 404 atau 405 pada POST, 3 gagal koneksi beruntun | `FAILED_RETRYABLE` + **sakelar sirkuit** (seluruh batch berhenti 15 menit; tidak menghabiskan percobaan) |
| 409 atau 422 dengan salah satu dari **18** alasan Pengecualian (kontrak v1.2; termasuk `FRAUD_NOT_ACCEPTED` dan `TAX_PROFILE_MISMATCH`) | `NEEDS_ADMIN` + `alasan`, permanen (tanpa coba lagi otomatis); menunggu Finance "Proses ulang" (dideteksi pemeriksa status) atau tombol Kirim ulang. `FRAUD_NOT_ACCEPTED`: "Proses ulang" tidak membantu, jalannya "Bangun ulang & kirim" setelah Midtrans memutuskan |
| 422 `BEFORE_GO_LIVE` | `IGNORED` (periksa kesamaan go-live web dan FMS) |
| 422 `VALIDATION` tanpa `reason`, 422 `IDEMPOTENCY_KEY_REUSED`, 400, 413, 409 `INVOICE_NOT_ISSUED` atau `CLIENT_INACTIVE`, 4xx dengan `reason` tak dikenal | `NEEDS_ADMIN` (anggap bug klien; hanya PATH `fieldErrors` yang disimpan) |
| Lainnya | `FAILED_RETRYABLE`, paling banyak 3 percobaan lalu `NEEDS_ADMIN` |

Backoff kegagalan sementara: 1 menit, 5 menit, 15 menit, 1 jam, lalu 6 jam berulang, jitter +-10%, tidak kurang dari `Retry-After`. Retry otomatis berhenti setelah `FMS_RETRY_HARI` (7 hari, selaras retensi kunci idempotensi FMS) menjadi `NEEDS_ADMIN/RETRY_HABIS`. Kunci SAMA untuk seluruh retry otomatis; kunci baru hanya untuk kirim ulang manual.

### 4.5 Konfigurasi dan Activity Log

- `config/fms.php` dan blok `FMS_*` di `.env.example` (dijaga `EnvExampleTest`: kunci rahasia kosong, semua kunci terbaca config). `env()` hanya di `config/`. Kunci dan bawaannya:

| Kunci `.env` | Bawaan | Arti |
|---|---|---|
| `FMS_ENABLED` | `false` | Sakelar utama; menyala hanya bersama empat kunci di bawah ini terisi sah |
| `FMS_BASE_URL` | kosong | Origin FMS tanpa path (https di produksi) |
| `FMS_KEY_ID`, `FMS_SECRET` | kosong, tanpa default | Kredensial HMAC dari FMS (Pengaturan > Integrasi); rahasia tidak pernah masuk log, halaman admin, atau Activity Log |
| `FMS_GO_LIVE_DATE` | kosong | `YYYY-MM-DD` (WIB); sama dengan go-live kredensial di FMS; diisi paling akhir |
| `FMS_CONNECT_TIMEOUT`, `FMS_TIMEOUT`, `FMS_PDF_TIMEOUT` | 5, 15, 30 | Detik |
| `FMS_BATCH`, `FMS_ANGGARAN_DETIK` | 25, 40 | Baris per putaran `fms:kirim-outbox` dan batas waktu satu putaran |
| `FMS_RETRY_HARI` | 7 | Lama retry otomatis sejak baris dibuat (selaras retensi kunci idempotensi FMS) |
| `FMS_EMAIL_ENABLED`, `FMS_EMAIL_BATCH` | `false`, 10 | Sakelar email peserta (menunggu persetujuan teks, D3) dan batas email per putaran |
| `FMS_PERCOBAAN_RETENSI_HARI`, `FMS_PAYLOAD_RETENSI_HARI` | 90, 365 | Retensi D8 |

- Lima event audit baru, terdaftar di `ActivityLogController::EVENTS` dan `EVENT_LABEL`: `fms_kirim_ulang`, `fms_payload_dibangun_ulang`, `fms_ditandai_selesai`, `fms_email_dikirim_ulang`, `fms_email_peserta_diperbaiki`. `FmsOutbox` tampil di log hanya sebagai `FmsOutbox #id`.
- `FmsOutbox` tanpa `$fillable` (ditulis dengan `forceFill`, sama dengan `PembayaranPesanan`), `payload` di `$hidden`, relasi selalu di-eager-load (lazy loading dilarang di non-produksi).

### 4.6 Kontrak v1.2: fraud status dan dua alasan baru (tahap W, 21 Des 2026)

Berkas yang berubah: `FmsPayloadBuilder` (kunci `fraudStatus`, alasan lokal baru, `statusDariBuku`), `FmsPayloadHasil` (`FRAUD_STATUS_TIDAK_DIKETAHUI`), `FmsOutboxService::bangunHasil` (mengambil objek transaksi dari Midtrans juga untuk baris `capture`), `FmsAlasan` (18 alasan; `FRAUD_NOT_ACCEPTED`, `TAX_PROFILE_MISMATCH`, pesan Indonesia, kelompok perbaikan), dan dokumentasi kode `FmsKlasifikasi` dan `FmsKirimUlang`. Tidak ada migrasi, tidak ada kolom baru, `MidtransPaymentService` dan `PembayaranService` tidak diubah.

| Keadaan | Hasil di web |
|---|---|
| `settlement`, objek transaksi membawa `fraud_status` sah | payload memuat `fraudStatus` (urutan: `orderId`, `transactionId`, `transactionStatus`, `fraudStatus`) |
| `settlement`, `fraud_status` tidak ada atau bukan salah satu dari `accept`/`challenge`/`deny` | kunci `fraudStatus` dihilangkan (bentuk v1.1 persis); tetap `PENDING` |
| `capture` + `accept` | dikirim |
| `capture` + `challenge` atau `deny` (di luar dugaan sudah tercatat) | dikirim apa adanya; FMS menolak `FRAUD_NOT_ACCEPTED`; baris `NEEDS_ADMIN` dengan alasan FMS |
| `capture`, fraud status **tidak diketahui** | `NEEDS_ADMIN` lokal `FRAUD_STATUS_TIDAK_DIKETAHUI`, payload kosong, tidak dikirim, tidak ditebak |
| FMS menjawab 422 `FRAUD_NOT_ACCEPTED` | `NEEDS_ADMIN` permanen; kelompok perbaikan "admin web" (setelah Midtrans memutuskan: Bangun ulang & kirim); tidak dapat diperbaiki lewat "Proses ulang" di FMS |
| FMS menjawab 422 `TAX_PROFILE_MISMATCH` | `NEEDS_ADMIN` permanen; kelompok perbaikan "Finance atau Administrator di FMS"; setelah profil pajak dikoreksi, "Proses ulang" (web menutup baris otomatis lewat `fms:periksa-status`) atau "Kirim ulang" (kunci baru, badan sama) |

Pemulihan: objek transaksi dari Midtrans (`MidtransPaymentService::fetchStatus`) diambil oleh "Bangun ulang & kirim" dan `fms:cocokkan-outbox` hanya bila buku tidak cukup: id transaksi kosong, atau status transaksi di buku `capture` (kartu kredit tanpa status tersimpan ditebak `capture`). Baris `settlement` tidak memanggil Midtrans. Status di buku (`capture`) menang atas status Midtrans saat ini; hanya `fraud_status` yang diambil dari Midtrans. Jalur webhook tidak pernah memanggil jaringan (objek transaksinya sudah dibawa hook).

Katalog alasan dibandingkan secara programatik dengan kontrak: `tests/Fixtures/fms/kontrak-v1.2-katalog-error.md` adalah kutipan utuh §7 kontrak pada commit `edc593f9086f53b15ff2cbfb6b6aec64db682004`, dibaca `tests/Support/FmsKontrak.php`; `FmsAlasanTest` dan `FmsKlasifikasiTest` memastikan daftar 18 alasan, status HTTP (409 atau 422), dan kolom "Pengecualian" di kontrak sama dengan kode. Payload hasil pembangun juga diperiksa terhadap skema zod FMS yang sebenarnya (bagian 6).

---

## 5. Tampilan (admin dan super-admin)

- **Daftar pendaftar PBK dan webinar:** kolom lencana **FMS** (`Menunggu kirim`, `Mencoba lagi`, `Invoice terbit`, `Perlu tindakan`, `Diabaikan`, `Ditangani manual`, atau `-`) dan filter `?fms=perlu_tindakan|mencoba_lagi|menunggu|terkirim`, dengan jumlah query tetap (tanpa N+1). Dengan fitur mati, kolom, filter, dan query tambahan **tidak ada**.
- **Detail pesanan:** panel **Sinkron FMS** (status, nomor invoice, jenis dokumen, status email, alasan dan penjelasan siapa yang memperbaiki, `X-Request-Id`, riwayat 15 percobaan terakhir, peringatan baca-saja D6) dan tombol aksi menurut peran.
- **Halaman Pembayaran > Sinkron FMS:** daftar kartu baris yang butuh tindakan manusia (`FmsOutbox::scopePerluTindakan`: sinkron `NEEDS_ADMIN`, atau sinkron `SENT` dengan email `NEEDS_ADMIN`), bergaya halaman Rekonsiliasi.
- **Sidebar:** item "Sinkron FMS" dan badge jumlah (satu definisi yang sama dengan filter dan halaman daftar). Tabel yang belum ada (jendela sebelum `migrate`) tidak merusak halaman admin: menu disembunyikan, angka 0.
- **Akses (D2):** route, Form Request, dan `FmsPenanganan` memeriksa peran (tiga lapis); tombol yang pasti ditolak tidak ditampilkan. Tabel peran ada di checklist.
- **Email peserta:** `App\Mail\InvoicePesertaMail` (Markdown, tema dan logo `resources/views/vendor/mail`), view di `resources/views/emails/fms/`. Nama peserta dan judul program di-escape dan ditaruh di blok HTML. Teks lengkap dan status persetujuannya ada di checklist.

---

## 6. Tes wajib (Feature, SQLite; API Midtrans dan FMS selalu dipalsukan)

Berkas di `tests/Feature/Fms/` (22 berkas) dengan fixture `tests/Support/FmsFixtures.php` (dan, untuk kontrak v1.2, `tests/Support/FmsKontrak.php` yang membaca kutipan kontrak `tests/Fixtures/fms/kontrak-v1.2-katalog-error.md`):

| Berkas | Yang dikunci |
|---|---|
| `FmsSignerTest` | Vektor emas dari kontrak FMS (rahasia uji milik kontrak, bukan kredensial; `POST /api/integration/v1/demo?b=2&a=1&a=%C3%A9%20%21`, `timestamp=1790000000`, tanda tangan `a70c7bfc...e06501`), GET badan kosong, urutan query byte (`a=10&a=9`), tiap bagian terikat tanda tangan |
| `FmsKonfigurasiTest`, `FmsMigrasiTest`, `FmsKernelScheduleTest` | Default aman, `base_url` berpath ditolak, satu warning tanpa nilai rahasia, `REQUIRED_PRODUCTION_CONFIG` tidak berubah, migrasi idempoten, nama index <= 64, FK restrict, jadwal hanya aktif bila sakelar menyala |
| `FmsPayloadBuilderTest` | FULL, FULL+promo, DP (diskon 0), invarian "anggap lunas", uang integer, `paidAt` `+07:00`, self-paced tanpa jadwal, rentang terbalik dan > 366 hari, nama dilipat dan dipotong, email huruf kecil dan tak sah = `NEEDS_ADMIN`, tanpa field di luar kontrak, JSON stabil per byte. Tiga tes lama disesuaikan untuk kontrak v1.2: objek transaksi `capture` kini wajib membawa `fraud_status` yang diketahui |
| `FmsFraudStatusTest` (baru, 43 tes) | Kontrak v1.2: `fraudStatus` dan urutannya, `capture` + `accept` / `challenge` / `deny`, `capture` tanpa informasi (tujuh bentuk) = `NEEDS_ADMIN` lokal tanpa data pribadi, normalisasi huruf, `settlement` tanpa informasi = kunci dihilangkan, jalur uang tidak berubah (lewat `MidtransPaymentService`: `challenge` tidak tercatat, `capture` tanpa `fraud_status` tetap tercatat tetapi tidak dilaporkan, FMS mati = nol outbox), pemulihan "Bangun ulang & kirim" dan pencocokan celah lewat `fetchStatus` (accept, tidak diketahui, 404, jaringan putus, challenge), baris `settlement` tidak memanggil Midtrans, penolakan FMS `FRAUD_NOT_ACCEPTED` dan `TAX_PROFILE_MISMATCH` (satu permintaan, permanen, Kirim ulang kunci `:r2`, penutupan otomatis oleh pemeriksa status), dan tampilan admin (panel detail dan halaman Sinkron FMS) untuk ketiga alasan |
| `FmsOutboxAtomikTest` | Satu baris outbox bersama baris buku untuk webhook, webhook ganda, sinkron, dan callback; rollback bersama; fitur mati = nol baris dan nol query; gratis, manual, sebelum go-live, void tidak layak; kegagalan hook (tabel tidak ada, kunci unik, galat pembangun) tidak menahan uang; deadlock dilempar ulang; tanpa HTTP di jalur webhook |
| `FmsClientTest`, `FmsPdfTest` | Header dan tanda tangan terekam dihitung ulang dan cocok, badan terkirim = string yang diberikan (satu byte beda = tanda tangan beda), nonce baru tiap percobaan, tanpa redirect dan retry, klien tidak mencatat log dan tidak membocorkan rahasia lewat `var_dump`, verifikasi PDF (base64 ketat, sha256, `%PDF`, <= 8 MB) |
| `FmsKlasifikasiTest`, `FmsAlasanTest`, `FmsBackoffSirkuitTest` | Tabel penuh respons ke tindakan, **18 alasan** (daftar, status HTTP 409/422, dan kolom "Pengecualian" dibandingkan programatik dengan kutipan kontrak v1.2) dan kode lokal, kelompok perbaikan web/FMS, saran bangun ulang, backoff dan jitter, `Retry-After`, sakelar sirkuit |
| `FmsKirimOutboxTest` | 201 dan 200, kunci stabil di retry, `CONCURRENT_DUPLICATE`, batas 7 hari, lease `SENDING` kedaluwarsa, dua klaim satu pemenang, pra-cek void dan refund, `--limit` dan `--detik`, log tanpa rahasia dan badan |
| `FmsKirimUlangTest`, `FmsPenangananTest`, `FmsPerbaikiEmailTest` | Kunci `r2`, `r3`, badan sama persis, bangun ulang, klik ganda, otorisasi per peran, Activity Log terdaftar, respons 200 setelah "Proses ulang" menjadi `SENT` |
| `FmsEmailTest` | Terkirim tepat sekali ke email pesanan terkini, templat per `documentType`, lampiran (nama, mime, byte), tidak ganda, SMTP gagal tidak mengubah status sinkron, PDF rusak tidak dikirim, baris `DILEWATI` tidak diemail, escape nama |
| `FmsPeriksaStatusTest`, `FmsCocokkanOutboxTest`, `FmsPruneTest` | Auto-`SENT` setelah Finance memproses (`payable`, `settledByCreditNote`), pencocokan idempoten dan tanpa email, `--sejak` dan `--dry-run`, retensi |
| `FmsAdminTampilanTest` | Kolom dan filter dengan jumlah query tetap, nama ber-apostrof ter-escape, panel, badge, peringatan D6, halaman daftar, 403 untuk peran yang tidak berhak |
| `FmsReviewAdversarialTest` | Temuan tinjauan: `JsonDataSeeder` mengosongkan outbox bersama buku pembayaran (anak lebih dulu, tanpa baris yatim); kode terpasang sebelum migrasi kolom transaksi dijalankan tetap membukukan uang, dengan FMS mati maupun menyala |

Penjaga lama yang harus tetap hijau: `PembayaranSatuPintuTest` (pemindai satu pintu tulis), `EnvExampleTest`, `LogAktivitasPembayaranTest` (event terdaftar), `RouteAuthorizationTest`, `RequiredSecretsTest`, `PembayaranMidtransTest`. `tests/TestCase.php` menambahkan `FmsOutbox` dan `FmsOutboxPercobaan` ke model yang menolak atribut terbuang diam-diam.

**Hasil verifikasi penuh (tahap dokumentasi, 21 Des 2026; PHP 8.3 lokal, SQLite `:memory:`, API Midtrans dan FMS dipalsukan):**

- `php artisan test`: **4359 lulus, 0 gagal, 2 peringatan** (22164 asersi, 517,65 detik). Dua peringatan itu lama dan sudah ada di baseline (`BatchSertifikatKompetensiTest` S6: tidak ada berkas `.env`). Baseline `main` 3671 lulus, jadi selisihnya 688 tes baru. Tidak ada tes lama yang diubah; satu-satunya berkas tes lama yang disentuh adalah `tests/TestCase.php` (dua model ditambahkan ke daftar penolak atribut terbuang).
- `vendor/bin/pint --test`: 79 berkas PHP **baru** lulus (yang diperiksa CI). Dari 16 berkas lama yang diubah, 12 lulus dan 4 sudah gagal Pint di `main` (bagian 7).
- `php artisan migrate:fresh` pada SQLite sementara: seluruh migrasi lulus; `migrate` kedua = "Nothing to migrate"; `migrate:rollback --step=2` lalu `migrate` lagi lulus; skema diperiksa (index dan FK bernama, dua kolom nullable, nol baris).
- Fitur mati secara bawaan, alur pembayaran penuh: webhook (dua kali), sinkron, dan callback browser untuk satu pesanan DP dan satu pesanan penuh menghasilkan 2 baris buku, **0 baris `fms_outbox`, 0 query ke `fms_outbox`, 0 permintaan HTTP, 0 email** (dijalankan dengan tes sementara yang tidak dikomit, selain `FmsOutboxAtomikTest` yang mengunci hal yang sama secara permanen).

**Pembaruan tahap W (kontrak v1.2; 21 Des 2026; PHP 8.3 lokal, SQLite `:memory:`, API Midtrans dan FMS dipalsukan):**

- `php artisan test` penuh: **4419 lulus, 0 gagal, 2 peringatan** (22544 asersi, 644,15 detik). Dua peringatan itu sama dengan baseline (`BatchSertifikatKompetensiTest` S6: tidak ada berkas `.env`). Baseline sebelum tahap ini 4359 lulus, jadi selisihnya **60 tes baru**: `FmsFraudStatusTest` 43, `FmsAlasanTest` 11, `FmsKlasifikasiTest` 6. Tes lama yang diubah: `FmsKlasifikasiTest` dan `FmsAlasanTest` (16 menjadi 18 alasan), serta tiga tes yang memakai objek transaksi `capture` tanpa `fraud_status` (`FmsPayloadBuilderTest` dua tes, `FmsCocokkanOutboxTest` satu tes), karena kontrak v1.2 menolak `capture` tanpa fraud status. Tidak ada tes lain yang diubah.
- Payload hasil pembangun (delapan skenario: settlement dengan dan tanpa `fraudStatus`, `capture` dengan `accept`, `challenge`, `deny`, huruf besar yang dinormalkan, berjadwal) diperiksa terhadap **skema zod FMS yang sebenarnya**, diekstrak dengan `git show` dari commit kontrak `edc593f9086f53b15ff2cbfb6b6aec64db682004` (`src/server/services/participant-payments.ts` dan helper `common.ts`, `due-date.ts`), dijalankan dengan zod 4.6.7 yang dipasang di folder sementara (bukan di repositori ini): kedelapan lolos; empat kontrol negatif (`fraudStatus` huruf besar, nilai asing, angka, `transactionId` hilang) ditolak. Fungsi `assertFraudAccepted` asli FMS atas kedelapan payload itu: enam diterima, dua (`capture` + `challenge`, `capture` + `deny`) ditolak `FRAUD_NOT_ACCEPTED`, sesuai rancangan.
- Uji mutasi singkat (dikembalikan setelahnya): menebak `accept`, membuang pemeriksaan `capture`, memaksa `accept`, tidak mengambil objek Midtrans untuk `capture`, menghapus `TAX_PROFILE_MISMATCH` dari daftar, dan membuang normalisasi huruf masing-masing menggagalkan sedikitnya satu tes.
- `vendor/bin/pint --test`: 12 berkas PHP baru dan yang diubah pada tahap ini lulus.

---

## 7. Cara kerja yang harus dijaga (aturan repositori)

- Komentar, docblock, pesan, dan nama tes dalam Bahasa Indonesia dengan docblock yang menjelaskan alasan.
- Tidak ada panggilan jaringan nyata dari tes (`Http::fake`, `Mail::fake`); PHP 8.1; SQL portabel MySQL/MariaDB dan SQLite.
- Status pembayaran hanya lewat `MidtransPaymentService`/`PembayaranService`; integrasi FMS tidak menulis status pesanan.
- Berkas PHP baru wajib lolos `vendor/bin/pint --test` (CI memeriksa berkas baru). Empat berkas lama yang diubah branch ini (`PesanProgramController`, `PesanProgram`, `JsonDataSeeder`, `routes/web.php`) sudah gagal Pint di `main`; tidak diformat ulang agar diff tidak membengkak.

---

## 8. Di luar cakupan (dicatat, JANGAN dikerjakan di PR ini)

**Fase 2, BELUM dibangun:** pelaporan **pelunasan** (DP lalu pelunasan manual), **refund**, **void**, dan **pembatalan** pesanan ke FMS (nota kredit, pembatalan pengakuan, perubahan jadwal). Di fase 1 perubahan ledger setelah invoice terbit tidak diteruskan dan tidak diblokir; panel hanya memperingatkan (D6) dan Finance menyesuaikan di FMS secara manual. Kontrak menolak `kind: "pelunasan"` dengan `KIND_NOT_SUPPORTED`, jadi web tidak mengirimnya.

**Fase 3, BELUM dibangun:** rekonsiliasi **pencairan** Midtrans (pencocokan settlement bank dengan saldo akun Midtrans di FMS). Kolom `midtrans_transaction_id` yang disimpan sekarang disiapkan sebagai kunci pencocokannya.

Lainnya yang tidak dikerjakan: pengiriman segera setelah respons webhook (D9), notifikasi email atau WhatsApp otomatis ke admin (D10), penyimpanan PDF di web, antrean berbasis worker, perubahan alur checkout, dan perubahan perilaku pembayaran yang ada.

---

## 9. Checklist deploy

Ringkas: **`migrate` SEBELUM kode baru aktif**; isi `.env`; `FMS_GO_LIVE_DATE` dan `FMS_ENABLED` diisi **TERAKHIR**; cron `schedule:run` tiap menit; uji staging end-to-end. Rincian, prasyarat sisi FMS, rollback, dan pertanyaan hosting ada di [`docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md`](CHECKLIST-DEPLOY-INTEGRASI-FMS.md).

---

## 10. Format laporan PR

- Ringkasan perubahan per bagian (3 sampai 5).
- Output `php artisan test` (jumlah lulus, gagal, peringatan, durasi) dan `vendor/bin/pint --test` pada berkas PHP baru.
- Konfirmasi tertulis bahwa tidak ada tes lama yang diubah dan bahwa dengan `.env` bawaan jumlah baris `fms_outbox` setelah alur pembayaran penuh adalah 0.
- Daftar keputusan D1 sampai D15 yang masih **perlu persetujuan pemilik** (yang sudah punya nomor resmi #104 sampai #117 ditandai di bagian 2 dan 2.1), terutama tanggal pasti go-live (D1; syarat waktunya sudah resmi lewat #104), D3 (teks email), dan D15 (jawaban hosting). Dari sisi web juga: D7 (penyalaan email; menahan `FMS_EMAIL_ENABLED=true`) dan D8 (retensi payload 365 hari, berbeda dari 90 hari LMS; belum diputuskan).
- Catatan risiko MySQL/MariaDB (bagian 3.4 dan checklist).

---

## Prompt siap tempel untuk developer

> Kerjakan `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` di branch `claude/fms-integration-ypdl2e` dari `main` (commit `dd449f0`), sebagai satu PR.
>
> Intinya: setiap pembayaran Midtrans yang sudah terverifikasi (DP atau penuh) dilaporkan ke FMS lewat **outbox** supaya invoice atau kwitansi terbit otomatis, lalu PDF-nya diemail ke peserta.
> - Satu-satunya efek baru di jalur uang adalah satu `INSERT` baris `fms_outbox` di transaksi yang sama dengan baris buku pembayaran. **Tidak ada HTTP, email, atau antrean** di webhook, callback, dan sinkron; kegagalan hook tidak pernah menahan uang.
> - Pengiriman ke FMS (HMAC `FMS1-HMAC-SHA256`, kunci idempotensi `wp:<externalId>`, backoff, sakelar sirkuit) dan email dikerjakan command terjadwal; cron `schedule:run` wajib tiap menit.
> - Fitur **mati secara bawaan** (`FMS_ENABLED=false`, `FMS_GO_LIVE_DATE` kosong): perilaku situs dan semua tes lama tidak boleh berubah. Konfigurasi FMS **tidak** masuk `REQUIRED_PRODUCTION_CONFIG`.
> - Yang butuh persetujuan pemilik (D3, D7, D8, D15 dan default lain di bagian 2; D1: syarat waktunya resmi #104, tanggal 2027-02-01 hanya rujukan sisi web K-U1 yang belum bernomor) ditulis jelas sebagai "default yang dipakai, perlu persetujuan".
>
> Fase 2 (pelunasan, refund, void, pembatalan) dan fase 3 (rekonsiliasi pencairan) **tidak dibangun** di PR ini. Kode wajib kompatibel PHP 8.1 dan SQL portabel MySQL/MariaDB. Jangan push ke `main`.
