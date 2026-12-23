# Instruksi Developer: Integrasi FMS (pembayaran peserta Midtrans menjadi invoice otomatis di sistem keuangan)

**Tujuan bisnis:** setiap pembayaran peserta yang sudah terverifikasi lewat Midtrans (DP atau bayar penuh) dilaporkan otomatis ke FMS, sistem keuangan lembaga, sehingga invoice (DP) atau kwitansi (lunas) terbit tanpa Finance mengetik ulang, uangnya tercatat di akun kas Midtrans di buku, dan peserta menerima PDF-nya lewat email. Uang peserta **tidak boleh** tertahan atau hilang karena integrasi ini: bila FMS atau email bermasalah, pembayaran di web tetap tercatat, sistem mencoba lagi sendiri, dan yang tidak bisa diperbaiki otomatis diserahkan ke admin dengan penjelasan yang dapat dipahami orang non-teknis.

**Basis:** `main` pada commit `dd449f0` (15 Des 2026).
**Branch:** `claude/fms-integration-ypdl2e`. **Satu PR** (PR #66, sudah di-merge ke `main` commit `aaf04a0`).
**PR lanjutan (22 Des 2026):** spesifikasi `docs/TUGAS-DEVELOPER-FMS-LANJUTAN.md`, satu PR (dasar `main` commit `aaf04a0`), **tanpa migrasi**. Menambah F-1 (cron tanpa `proc_open`), F-2 (eskalasi galat program), F-3 (isi email DP dan kwitansi), F-4 (email tersamar di Activity Log), F-5 (retensi payload 90 hari), dan F-6 (tes konfigurasi tahan isi `.env`); lihat bagian 4.6 sampai 4.9 dan checklist deploy.
**Status:** fase 1 (pembayaran Midtrans DP dan penuh) dan PR lanjutan sudah dibangun dan diverifikasi. Fase 2 dan 3 **belum dibangun** (bagian 8). Fitur **mati secara bawaan**: dengan `.env` bawaan hook outbox, pengirim, email, dan UI FMS tidak aktif (nol baris `fms_outbox`). Jejak yang tetap ada saat mati (query `information_schema` di jalur pembayaran, satu `SELECT` di halaman detail, `fms:prune` harian, kunci cache jadwal) dirinci di bagian awal checklist deploy; klaim "nol jejak" tidak dipakai. **Pembaruan 21 Des 2026 (tahap W, kontrak v1.2):** payload kini membawa `fraudStatus` (keputusan CEO #113) dan katalog alasan menjadi 18 (`FRAUD_NOT_ACCEPTED`, `TAX_PROFILE_MISMATCH`); keputusan CEO #104 sampai #117, #122, dan #132 menjadi acuan resmi go-live (bagian 2.1). Ringkasannya ada di bagian 4.10.
**Waktu go-live (keputusan #104, #122, #132):** go-live web mengikuti syarat, bukan tanggal: setelah tutup buku akrual Januari 2027 selesai dan PR #6 FMS terpasang di produksi, dan hanya bila syarat #105, #107, dan #113 terpenuhi (bagian 2.1 dan `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md`). Perkiraan awal Maret 2027 hanya perkiraan, bukan janji. Perlakuan pesanan web antara 1 Jan 2027 dan go-live menunggu keputusan pemilik (usulan K2); developer tidak mengisi tanggal go-live sendiri.
**Kontrak:** `docs/INTEGRASI-WEB-UTAMA.md` **v1.2** di repositori FMS, dibaca pada commit `edc593f9086f53b15ff2cbfb6b6aec64db682004` (21 Des 2026): payload §5.1 (termasuk `payment.midtrans.fraudStatus`), katalog error §7 (18 alasan), tanggung jawab web §9 (butir 13 dan 14 untuk v1.2), prasyarat go-live §11, deviasi v1.1 ke v1.2 §15c, panduan uji §17 (skenario 18a sampai 18e). Pembangunan tahap awal membaca v1.1 (commit `203a868`, lalu `f983586`); v1.2 hanya **aditif** di bentuk kabel (satu bidang opsional baru dan dua alasan penolakan baru), jadi semua yang dibangun untuk v1.1 tetap berlaku. Dokumen ini tidak menyalin kontrak; bila keduanya berbeda, kontrak yang berlaku.
**Wajib dibaca dulu:**
- `app/Services/Payment/PembayaranService.php` (`catatDariMidtrans`) dan `app/Services/Payment/MidtransPaymentService.php`
- `docs/TUGAS-DEVELOPER-RIWAYAT-PEMBAYARAN.md` (buku pembayaran dan prinsip satu pintu tulis)
- `docs/LMS-WEBHOOK-HMAC.md` (pola HMAC yang sudah ada; FMS memakai skema `FMS1-HMAC-SHA256` yang berbeda)
- `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` (deploy, go-live, rollback)
- `docs/TUGAS-DEVELOPER-FMS-LANJUTAN.md` (spesifikasi PR lanjutan F-1 sampai F-6)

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
8. **Data pribadi tidak disalin ke log, riwayat percobaan, dan Activity Log.** Yang dicatat hanya uuid pesanan, id baris buku, status HTTP, `reason` yang sudah dibersihkan, `X-Request-Id`, durasi, dan nama kelas galat (pesan pengecualian program tidak pernah dicatat). Teks bebas dari FMS tidak pernah disimpan; pesan untuk admin berasal dari katalog `FmsAlasan`. **Alamat email peserta di Activity Log tersamar** (`b***@domain`, keputusan pemilik R-3, bagian 4.9); alamat utuh hanya ada di `pesan_programs.email`, payload beku outbox (dipangkas `fms:prune`), email yang dikirim ke peserta, dan `catatan_penanganan` bila admin mengetiknya sendiri. Halaman admin FMS menampilkan nama peserta dari pesanan (seperti halaman pendaftar lain), tetapi tidak pernah memuat payload beku, email, atau telepon dari outbox.
9. **Satu baris bermasalah tidak menahan baris lain (R-8).** Galat program tak terduga dihitung per baris; setelah 3 galat beruntun baris menjadi `NEEDS_ADMIN/GALAT_PROGRAM`. Putaran lanjut ke baris berikutnya dan berhenti hanya pada galat infrastruktur atau setelah 5 galat program dalam satu putaran (bagian 4.6).
10. **Semua command terjadwal didaftarkan lewat `Kernel::jadwalkan()`** supaya tetap berjalan, di dalam proses `schedule:run`, bila `proc_open` mati untuk PHP CLI (F-1, bagian 4.7). Entri baru yang memakai `$schedule->command()` langsung akan gagal diam-diam di produksi.

---

## 2. Keputusan desain D1 sampai D15

Nilai di bawah semula adalah **default konservatif pengembang**. Status per 23 Des 2026 (kolom "Persetujuan pemilik"): D1 mengikuti syarat #104, #122, dan #132 (bukan tanggal); pada 22 Des pemilik memutuskan D3 dan D7 disetujui (dengan tambahan F-3, tanpa promosi atau diskon), D8 = 90 hari (bukan 365), R-3 (email peserta di Activity Log disamarkan), R-8 (eskalasi galat program wajib sebelum go-live), dan D2, D4 sampai D6, D9 sampai D14 **disetujui apa adanya**. D15 (jawaban hosting) terjawab 23 Des 2026. Butir yang bernomor di `docs/BUSINESS-DECISIONS.md` repositori FMS (#104 sampai #117, #122, #132) ditandai **resmi** (bagian 2.1). Kolom "Menahan" menyebut apa yang tidak boleh dilakukan sebelum syaratnya terpenuhi. Perubahan keputusan tidak mengubah skema database, kecuali D12; keputusan D8 (22 Des) mengubah aturan pemangkas dan nilai env, bukan skema.

| Id | Keputusan | Yang dipakai | Persetujuan pemilik | Menahan |
|---|---|---|---|---|
| D1 | Tanggal go-live web | `FMS_GO_LIVE_DATE` = tanggal go-live kredensial di FMS, diisi pemilik bersamaan **paling terakhir** dengan `FMS_ENABLED=true` setelah semua checklist hijau; sebelum itu hook tidak menulis apa pun. Go-live web mengikuti FMS #104, #122, dan #132: setelah tutup buku akrual Januari 2027 selesai dan PR #6 FMS terpasang di produksi, dan hanya bila syarat #105 (bukti webhook di staging), #107, dan #113 terpenuhi. Syarat, bukan tanggal. `FMS_GO_LIVE_DATE` diisi pemilik bersamaan dengan go-live kredensial di FMS, paling akhir. Pesanan web sebelum go-live: menunggu keputusan pemilik (usulan K2) | **resmi (#104, #122, #132)** untuk syaratnya, tanpa tanggal | go-live |
| D2 | Izin tombol | Kirim ulang dan Kirim ulang email: admin dan super-admin. Bangun ulang payload, Tandai ditangani manual (alasan wajib), Perbaiki email peserta: super-admin saja | disetujui 22 Des 2026 | tidak ada |
| D3 | Templat email | Pengirim `MAIL_FROM_ADDRESS`, Reply-To `CONTACT_EMAIL`, dua templat (INVOICE untuk DP, KWITANSI untuk lunas; dipilih menurut `documentType` PDF dari FMS), tanpa BCC. Tambahan F-3: invoice DP memuat sisa pembayaran, batas pelunasan, dan tombol WhatsApp; kwitansi memuat "Langkah berikutnya"; tanpa promosi atau diskon. Sakelar `FMS_EMAIL_ENABLED` (bawaan `false`) | **disetujui 22 Des 2026** (dengan tambahan F-3); email ke peserta dikirim website dengan templat yang disetujui = resmi (#114, butir 3.5) | `FMS_EMAIL_ENABLED=true` sampai uji staging lulus (G-W3 dan UAT #140) |
| D4 | Memperbaiki email yang tidak sah | Aksi kecil super-admin "Perbaiki email peserta" (tercatat di Activity Log dengan email tersamar, R-3), lalu "Bangun ulang & kirim" | disetujui 22 Des 2026; email kosong atau tidak sah tidak dikirim dan ditandai perlu tindakan admin = resmi (#114, butir 3.3) | tidak ada |
| D5 | Nama peserta di luar batas FMS | Lebih dari 150 karakter: lipat spasi lalu potong 150. Kurang dari 2 karakter: `NEEDS_ADMIN` | disetujui 22 Des 2026 | tidak ada |
| D6 | Ledger berubah setelah invoice terbit (pelunasan manual, refund, void, anggap lunas) | **Tidak diblokir** dan **tidak diteruskan** ke FMS; panel detail menampilkan peringatan baca-saja; SOP: admin memberi tahu Finance | disetujui 22 Des 2026 | tidak ada |
| D7 | Email otomatis | Untuk DP (invoice) dan pembayaran penuh (kwitansi), dinyalakan sejak go-live (syarat #132) | **disetujui 22 Des 2026** | `FMS_EMAIL_ENABLED=true` sampai uji staging lulus |
| D8 | Retensi | Riwayat percobaan 90 hari sejak dicatat; payload beku dikosongkan **90 hari sejak dibuat** (`created_at`, seperti PR #66; angkanya turun dari 365) pada baris berstatus akhir (`SENT`, `DISMISSED`, `IGNORED`); sama dengan retensi LMS 90 hari (K-U2). Baris `PENDING`, `SENDING`, `FAILED_RETRYABLE`, dan `NEEDS_ADMIN` tidak pernah dipangkas; metadata dan sidik jari permanen (bagian 4.1 butir 7) | **diputuskan 22 Des 2026 (90 hari)**; jam "sejak dibuat" adalah bawaan teraman yang dipakai sampai pemilik memilih (alternatif "90 hari setelah status akhir" menahan data pribadi lebih lama; lihat catatan review di bawah butir 7) | tidak ada |
| D9 | Latensi | Cukup cron per menit (invoice dan email 1 sampai 3 menit setelah bayar), tanpa pengiriman segera | disetujui 22 Des 2026 | tidak ada |
| D10 | Pemberitahuan "perlu tindakan" | Badge sidebar dan filter daftar saja; tanpa email atau WhatsApp otomatis ke admin | disetujui 22 Des 2026 | tidak ada |
| D11 | Pembayaran antara go-live FMS dan deploy web | `fms:cocokkan-outbox --dry-run`; baris susulan dikirim ke FMS tetapi **tidak pernah diemail** otomatis (`status_email = DILEWATI`). Samakan tanggal go-live dengan hari menyala (checklist bagian 3 butir 9) supaya jendela ini kosong; `--sejak` tidak dipakai sebelum pemilik menjawab usulan K2 | disetujui 22 Des 2026 | tidak ada |
| D12 | Penamaan dan menu | Tabel `fms_outbox`; item "Sinkron FMS" di grup Pembayaran, terlihat admin dan super-admin | disetujui 22 Des 2026 | tidak ada |
| D13 | `transaction_id` Midtrans | Disimpan permanen di buku (dua kolom nullable baru di `pembayaran_pesanan`, diisi di `simpanBaris`). Baris lama tanpa kolom itu: id diambil dari API Midtrans **hanya** oleh `fms:cocokkan-outbox` dan "Bangun ulang", tidak pernah di jalur webhook; status jatuh ke `capture` untuk `credit_card`, selain itu `settlement`; id tidak diketahui sama sekali = `NEEDS_ADMIN`. **Kontrak v1.2:** `fraud_status` tidak disimpan di buku (tanpa kolom ketiga: jalur uang tidak disentuh); baris berstatus `capture` mengambilnya dari Midtrans pada jalur yang sama (bagian 4.10) | disetujui 22 Des 2026 (keputusan teknis) | tidak ada |
| D14 | Jadwal self-paced | Tanggal jadwal **dihilangkan** (dikirim tanpa jadwal), bukan rentang 10 tahun. Berlaku juga bila salah satu sisi kosong atau rentang > 366 hari inklusif. Pada go-live (era akrual) pesanan program self-paced ditolak FMS `PROGRAM_PERIOD_REQUIRED`; lihat checklist bagian 5 | disetujui 22 Des 2026; **resmi (#116)**: rentang program > 366 hari = tanpa jadwal, jadwal satu sisi = tidak lengkap; akibatnya di FMS: pesanan tanpa jadwal sah pada invoice >= 1 Jan 2027 ditolak ke kotak Pengecualian (#115) | tidak ada |
| D15 | Pertanyaan hosting | Daftar pertanyaan di checklist (IP keluar tetap, versi PHP dan MySQL, cron tiap menit, batas email per jam, NTP, batas waktu dan memori CLI). Bukan kode | **terjawab 23 Des 2026**: MariaDB 10.11.20 (`innodb_default_row_format` = dynamic), PHP CLI 8.2.37, `proc_open` CLI mati; sisa: konfirmasi IP keluar tetap | tidak ada |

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
| #110 | Invoice web tanpa PPN; lembaga non-PKP; **pengaman**: bila `company_settings.isPkp = true`, pesanan web tidak diterbitkan dan masuk Pengecualian `TAX_PROFILE_MISMATCH` | Web tidak mengirim PPN. Penolakan `TAX_PROFILE_MISMATCH` ditangani sebagai `NEEDS_ADMIN` permanen (bagian 4.4 dan 4.10) |
| #111, #112 | Satu pelanggan per peserta (email); hanya pesanan online berbayar setelah go-live | #112 dijaga web (`FmsOutboxService::layak`: sumber `midtrans`, jenis `dp`/`penuh`, bukan gratis/manual/input admin, dibayar sesudah 00:00 WIB tanggal go-live); #111 sisi FMS |
| #113 | `capture` hanya diterima bila `fraud_status = accept`; pembayaran web "belum dicocokkan" sampai cocok dengan laporan settlement; pencocokan **harian** wajib berjalan **sebelum go-live**; pelaksana Alfina Nur Atika, cadangan Elva Aditya (#117) | Fraud status: **dikerjakan di web** (bagian 4.10). Pencocokan harian: prasyarat go-live, sisi FMS dan Finance (belum terimplementasi per kontrak v1.2) |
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
| Payload | `payload` text null; `payload_sha256` char(64) null | String JSON beku (bukan tipe `json`, supaya byte tetap sama). NULL untuk baris `NEEDS_ADMIN` yang gagal dibangun, atau setelah dikosongkan `fms:prune` (D8, bagian 4.1 butir 7). Memuat data pribadi, disembunyikan dari serialisasi |
| Sinkron | `status_sinkron` string(20) default `PENDING`; `alasan` string(60); `pesan_terakhir` string(500); `percobaan`; `resend_seq` (n pada `wp:<externalId>:r<n>`); `idempotency_key` string(128); `next_attempt_at`; `locked_until`; `last_http_status`; `fms_request_id`; `sent_at` | Status: `PENDING`, `SENDING`, `SENT`, `FAILED_RETRYABLE`, `NEEDS_ADMIN`, `IGNORED`, `DISMISSED`. Sengaja bukan `status` agar tidak tertukar dengan `pesan_programs.status` dan tidak terbaca pemindai satu-pintu-tulis |
| Hasil FMS | `fms_invoice_number`; `fms_document_type`; `fms_payment_status` | Dari balasan POST/GET |
| Email | `status_email` (null, `PENDING`, `SENDING`, `SENT`, `FAILED_RETRYABLE`, `NEEDS_ADMIN`, `DILEWATI`); `email_percobaan`; `email_next_attempt_at`; `email_locked_until`; `email_sent_at`; `email_dokumen`; `email_pesan_terakhir` | `email_sent_at` + klaim atomik = pencegah email ganda |
| Penanganan | `dibuat_ulang_oleh` FK users `nullOnDelete`; `diselesaikan_oleh` FK users `nullOnDelete`; `diselesaikan_at`; `catatan_penanganan` string(500) | Audit manusia |

Index: `fms_outbox_status_next_index (status_sinkron, next_attempt_at)`, `fms_outbox_email_next_index (status_email, email_next_attempt_at)`, `fms_outbox_pesanan_index`, `fms_outbox_order_uuid_index`; unik `fms_outbox_pembayaran_unique` dan `fms_outbox_event_unique`.

### 3.3 `fms_outbox_percobaan` (riwayat panggilan)

`fms_outbox_id` FK `cascadeOnDelete`, `tipe` (`POST`, `STATUS`, `PDF`, `EMAIL`, `ULANG`), `idempotency_key`, `http_status`, `kode`, `reason`, `fms_request_id`, `durasi_ms`, `ringkasan` (300), `oleh` FK users `nullOnDelete`, `created_at`. **Tanpa** badan, header, alamat email, atau data pribadi. Dipangkas oleh `fms:prune`.

### 3.4 Catatan MySQL/MariaDB

Panjang kunci: kolom terpanjang yang diindeks adalah `event_id` (unik, 200 karakter x 4 byte utf8mb4 = 800 byte); `midtrans_order_id` di buku pembayaran sudah unik dengan `varchar(255)` (1020 byte), jadi bila migrasi buku pembayaran sudah berhasil di produksi batas ini terbukti cukup. Pada MySQL < 5.7.7 atau MariaDB < 10.2 dengan format baris lama (batas 767 byte) indeks tersebut gagal dengan error 1071; versi produksi ditanyakan di D15 (checklist). Klaim baris memakai `UPDATE ... WHERE` bersyarat (compare-and-swap), tanpa `SKIP LOCKED` dan tanpa fungsi khusus satu mesin. **Rollback `fms_outbox` menghapus seluruh antrean dan riwayat**; backup dulu.

### 3.5 PR lanjutan: tanpa migrasi

PR lanjutan tidak menambah migrasi. Hitungan galat program beruntun (F-2) disimpan di kolom yang sudah ada: untuk sinkron di `alasan` (`GALAT_PROGRAM_1`, `GALAT_PROGRAM_2` pada baris `FAILED_RETRYABLE`, lalu `GALAT_PROGRAM` pada `NEEDS_ADMIN`), untuk email sebagai awalan `GALAT_PROGRAM_<n>: ` pada `email_pesan_terakhir`. Penanda waktu retensi (F-5) memakai kolom yang sudah ada (`sent_at`, `diselesaikan_at`, `updated_at`, cadangan `created_at`).

---

## 4. Backend

Namespace `App\Services\Fms` (kode kompatibel PHP 8.1: tanpa `readonly class`, `json_validate`, konstanta bertipe).

### 4.1 Alur

1. **Hook:** `PembayaranService::catatDariMidtrans`, hanya cabang "baris BARU", setelah hitung ulang dan log, sebelum `salin`: `FmsOutboxService::catatAman($locked, $pembayaran, $transaksi)`. Fitur mati = kembali seketika, nol query di hook (pemeriksaan skema `PembayaranService` di luar hook memakai dua query `information_schema`, lihat checklist bagian 11 butir 12). Kelayakan (`layak()`): sumber `midtrans`, jenis `dp` atau `penuh`, belum void, bukan gratis atau manual atau input admin, `dibayar_at` pada atau sesudah 00:00 WIB tanggal go-live.
2. **Pembangun payload** (`FmsPayloadBuilder`): memetakan pesanan dan baris buku ke payload kontrak v1.2 dan memvalidasi lokal setara aturan FMS. Yang bisa diperbaiki diam-diam diperbaiki (nama dilipat dan dipotong, telepon tak sah dibuang, teks opsional dipotong); yang tidak mungkin (nama < 2 karakter, email tak sah, harga tak sah, id transaksi tidak diketahui, fraud status kartu `capture` tidak diketahui) menjadi baris `NEEDS_ADMIN` tanpa payload dan tidak dikirim. `programPrice` **diturunkan** = `total_tagihan + discount_amount` (tidak berubah oleh "anggap lunas"); `promoCode` hanya kode promo (bukan referral).
3. **Pengirim** (`fms:kirim-outbox`, tiap menit): klaim atomik, pra-cek (`FmsPraCek`: pembayaran sumber di-void atau refund yang membuat uang bersih <= 0 = `IGNORED`), POST bertanda tangan, klasifikasi respons, jadwal ulang. Galat program tak terduga pada satu baris dihitung per baris dan tidak menghentikan putaran (bagian 4.6).
4. **Email** (`fms:kirim-email`, tiap menit, hanya bila `FMS_EMAIL_ENABLED`): setelah `SENT`, ambil PDF terkini dari FMS, verifikasi, kirim sebagai lampiran dari memori. PDF **tidak disimpan**. Isi email (sisa pembayaran, batas pelunasan, tombol WhatsApp, langkah berikutnya) disusun sekali di `FmsEmailIsi` dan dibaca versi HTML maupun teks (bagian 4.8). Galat program pada satu email memakai batas 3 beruntun yang sama dengan pengirim sinkron (bagian 4.6).
5. **Pemeriksa status** (`fms:periksa-status`, tiap 30 menit): baris `NEEDS_ADMIN` yang pernah dikirim (punya status HTTP dan payload) ditanyakan ke FMS; bila pembayarannya sudah tercatat (Finance menekan "Proses ulang") baris otomatis menjadi `SENT`. Tidak pernah menulis buku atau pesanan. Galat per baris ditangkap dan tidak menyumbat antrean (bagian 4.6).
6. **Pencocok celah** (`fms:cocokkan-outbox`, tiap jam): jaring pengaman hook; anti-join buku ke outbox untuk pembayaran yang terlewat. Baris susulan tidak memicu email.
7. **Pangkas** (`fms:prune`, harian 02:40, `FmsPemangkas`): retensi D8 (diputuskan 22 Des 2026: 90 hari); tetap berjalan walau fitur mati, idempoten, `--dry-run` hanya menghitung.
   - Riwayat percobaan dihapus 90 hari sejak dicatat (per kelompok 1000 id).
   - Payload beku dikosongkan `FMS_PAYLOAD_RETENSI_HARI` (90) hari **sejak dibuat** (`created_at`), sama dengan PR #66 (yang memakai 365 hari). Hanya tiga status akhir yang dipangkas: `SENT`, `DISMISSED`, `IGNORED`; `PENDING`, `SENDING`, `FAILED_RETRYABLE`, dan `NEEDS_ADMIN` tidak pernah, berumur berapa pun. Begitu baris macet ditangani (terkirim, ditandai ditangani manual, atau diabaikan), payload-nya yang sudah lewat 90 hari sejak dibuat dikosongkan pada `fms:prune` berikutnya. Batas tegas: 89 dan tepat 90 hari belum, 91 hari dikosongkan. Pemangkas hanya menulis kolom `payload` (`updated_at` tidak bergeser) dan mengulang syarat status dan umur di dalam `UPDATE`-nya.
   - **Catatan review (F-5):** versi awal PR lanjutan memakai jam "90 hari SETELAH status akhir" (`sent_at`, `diselesaikan_at`, `updated_at`). Itu mengubah KAPAN jam mulai, padahal spesifikasi F-5 hanya menurunkan angka dan mengecualikan baris yang belum selesai ("perilaku `fms:prune` tidak berubah"), dan menahan nama, email, serta telepon peserta sampai ratusan hari bagi baris yang macet lalu selesai (mis. dibuat 200 hari lalu, ditandai ditangani manual hari ini: payload tertahan 90 hari lagi, sampai hari ke-290 sejak dibuat). Keputusan pemilik D8 hanya menyebut angka 90 hari, jadi dipakai perilaku yang paling hemat data pribadi (`created_at`) sampai pemilik memilih; kedua pilihan diajukan ke pemilik untuk diputuskan.
   - **Baris yang belum selesai tidak pernah dipangkas**, berumur berapa pun: `PENDING`, `SENDING`, `FAILED_RETRYABLE`, dan `NEEDS_ADMIN` (termasuk `GALAT_PROGRAM`). Di PR #66 `NEEDS_ADMIN` ikut dipangkas (365 hari sejak dibuat); pengecualian itu kini dihapus. Akibatnya baris `NEEDS_ADMIN` yang dibiarkan lama tetap memegang data pribadi peserta sampai ditangani, lalu 90 hari kemudian dipangkas. SOP admin (checklist bagian 8): tangani atau tandai ditangani manual; jangan membiarkan baris menumpuk di "Perlu tindakan".
   - Metadata permanen: `status_sinkron`, nomor dan jenis dokumen, `payload_sha256`, seluruh kolom waktu, `event_id`, `order_uuid`, `catatan_penanganan`. Hanya isi `payload` yang kosong.
   - Email tidak membaca payload (pesanan, buku, dan PDF dari FMS), jadi baris `SENT` yang emailnya belum selesai tetap dipangkas dan "Kirim ulang email" tetap jalan. Tombol "Kirim ulang" biasa tidak tampil untuk baris tanpa payload (tersisa "Bangun ulang & kirim", super-admin). Peringatan D6 "Total tagihan pesanan berubah" dibaca dari payload sehingga hilang setelah payload dikosongkan; peringatan void, refund, dan pembayaran manual tidak memakai payload. `fms:periksa-status` tetap menanyakan baris `NEEDS_ADMIN` yang tua karena payload-nya tidak dipangkas.

### 4.2 Command dan jadwal (`app/Console/Kernel.php`)

Semua entri didaftarkan lewat `Kernel::jadwalkan()`, bukan `$schedule->command()` langsung (F-1, bagian 4.7). Nama jadwal = teks command lengkap beserta argumen. Zona waktu jadwal = `app.timezone` (Asia/Jakarta): jam harian di bawah adalah WIB.

| Command | Jadwal | Opsi | Catatan |
|---|---|---|---|
| `fms:kirim-outbox` | tiap menit, `withoutOverlapping(10)`, hanya bila `FMS_ENABLED` | `--limit` (25), `--detik` (40) | Berhenti pada sirkuit terbuka, anggaran waktu habis, galat infrastruktur, atau 5 galat program dalam satu putaran (bagian 4.6) |
| `fms:kirim-email` | tiap menit, `withoutOverlapping(10)`, hanya bila `FMS_ENABLED` **dan** `FMS_EMAIL_ENABLED` | `--limit` (10), `--detik` (40) | Kegagalan SMTP atau penyusunan isi: maksimal 8 percobaan lalu `status_email = NEEDS_ADMIN`. Galat program: 3 beruntun lalu `NEEDS_ADMIN` (bagian 4.6) |
| `fms:periksa-status` | tiap 30 menit, `withoutOverlapping(30)` | `--limit` (50) | Jeda per baris: 25 menit (2 hari pertama), 3 jam (sampai 14 hari), lalu 12 jam; jeda yang sama dipakai bila pemeriksaan satu baris melempar galat program (bagian 4.6) |
| `fms:cocokkan-outbox` | tiap jam, `withoutOverlapping(30)` | `--sejak=YYYY-MM-DD`, `--dry-run`, `--limit` (200) | Hanya memperpendek jendela, tidak pernah lebih awal dari go-live (jangan memakai `--sejak` sebelum 2027-02-01); baris berumur > 5 menit |
| `fms:prune` | harian 02:40, tanpa `when()` (berjalan juga saat FMS mati) | `--dry-run` | Riwayat > 90 hari dihapus per kelompok 1000 id; payload dikosongkan 90 hari sejak dibuat pada baris status akhir, baris belum selesai tidak dipangkas (butir 7 di atas) |

Empat entri non-FMS yang sudah ada sejak lama ikut didaftarkan lewat `jadwalkan()` tanpa mengubah frekuensinya:

| Command | Jadwal | `withoutOverlapping` |
|---|---|---|
| `payments:sync-pending` | `*/10 * * * *` | 30 menit |
| `audit:prune-auth --days=180` | harian 02:10 | tidak |
| `activitylog:clean --days=365 --force` | harian 02:20 | tidak |
| `auth:clear-resets invites` | harian 02:30 | tidak |

`php artisan app:cek-jadwal [--periksa]` (bukan entri jadwal) menampilkan mode jadwal dan waktu terakhir tiap command berhasil (bagian 4.7).

Tidak ada worker antrean (`QUEUE_CONNECTION=sync`): semua kerja asinkron adalah command terjadwal, jadi cron `schedule:run` **wajib tiap menit** dan harus terbukti bekerja (`app:cek-jadwal`).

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

Backoff kegagalan sementara: 1 menit, 5 menit, 15 menit, 1 jam, lalu 6 jam berulang, jitter +-10%, tidak kurang dari `Retry-After`. Retry otomatis berhenti setelah `FMS_RETRY_HARI` (7 hari, selaras retensi kunci idempotensi FMS) menjadi `NEEDS_ADMIN/RETRY_HABIS`. Kunci SAMA untuk seluruh retry otomatis; kunci baru hanya untuk kirim ulang manual. Galat program tak terduga di kode web (bukan respons FMS) tidak lewat tabel ini: lihat bagian 4.6.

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
| `FMS_EMAIL_ENABLED`, `FMS_EMAIL_BATCH` | `false`, 10 | Sakelar email peserta (teks disetujui 22 Des 2026, D3 dan D7; tetap `false` sampai uji staging lulus) dan batas email per putaran |
| `FMS_EMAIL_PELUNASAN_HARI` | 7 | Batas pelunasan di email invoice DP = tanggal mulai jadwal (tanggal kalender WIB) dikurangi sekian hari. Hanya bilangan bulat 0 sampai 60; nilai kosong, bukan angka, pecahan (`3.5` tidak dibulatkan), notasi ilmiah (`1e1`), negatif, atau di atas 60 dibaca 7 tanpa galat (`FmsKonfigurasi::pelunasanHariDari`, dipanggil `config/fms.php` pada nilai env mentah dan `emailPelunasanHari()` pada nilai config) |
| `FMS_PERCOBAAN_RETENSI_HARI`, `FMS_PAYLOAD_RETENSI_HARI` | 90, 90 | Retensi D8: riwayat percobaan dihapus 90 hari sejak dicatat; payload dikosongkan 90 hari sejak dibuat (baris berstatus akhir). Hanya bilangan bulat 1 ke atas yang dipakai; kosong, `0`, negatif, atau bukan angka dibaca 90, bukan 1 hari (`FmsKonfigurasi::retensiHariDari`, dibaca `fms:prune` lewat `payloadRetensiHari()` dan `percobaanRetensiHari()`). `.env` hasil salinan `.env.example` PR #66 berisi 365 untuk kunci kedua dan harus diubah |

- Lima event audit baru, terdaftar di `ActivityLogController::EVENTS` dan `EVENT_LABEL`: `fms_kirim_ulang`, `fms_payload_dibangun_ulang`, `fms_ditandai_selesai`, `fms_email_dikirim_ulang`, `fms_email_peserta_diperbaiki`. `FmsOutbox` tampil di log hanya sebagai `FmsOutbox #id`. Alamat email di properti `fms_email_peserta_diperbaiki` dan alasan `fms_ditandai_selesai` tersamar (bagian 4.9).
- `FmsOutbox` tanpa `$fillable` (ditulis dengan `forceFill`, sama dengan `PembayaranPesanan`), `payload` di `$hidden`, relasi selalu di-eager-load (lazy loading dilarang di non-produksi).

### 4.6 Eskalasi galat program per baris (R-8, F-2)

Berkas: `FmsPengirimOutbox`, `FmsPengirimEmail`, `FmsPemeriksaStatus`, `FmsAlasan`, `FmsGalatInfrastruktur`. Tanpa migrasi. Ops dan SOP admin ada di checklist bagian 8 ("Galat program").

- **Masalah semula:** `catch (Throwable)` pada satu baris menghentikan seluruh putaran (`break`) dan baris yang sama dicoba lagi 5 menit kemudian tanpa batas, jadi satu data rusak menahan invoice peserta lain tanpa masuk "Perlu tindakan".
- **Per baris:** galat ke-1 dan ke-2 beruntun menulis `FAILED_RETRYABLE` dengan alasan `GALAT_PROGRAM_1` atau `GALAT_PROGRAM_2` dan `next_attempt_at` = 5 menit kemudian (`FmsAlasan::JEDA_GALAT_PROGRAM_MENIT`); galat ke-3 (`FmsAlasan::MAKS_GALAT_PROGRAM`) menulis `NEEDS_ADMIN` dengan alasan `GALAT_PROGRAM`, sehingga masuk `scopePerluTindakan`, badge sidebar, dan filter. Putaran **lanjut** ke baris berikutnya. Teks katalog: *"Terjadi galat program berulang saat mengirim. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang."* (perbaikan = teknis, pembangunan ulang tidak disarankan).
- **Batas per putaran:** setelah `FmsAlasan::MAKS_GALAT_PER_PUTARAN` (5) galat program dalam satu putaran (semua baris), putaran berhenti (`FmsRingkasan::BERHENTI_GALAT`, satu `Log::warning`); baris sisanya tidak disentuh dan dikerjakan putaran berikutnya. Mencegah badai galat.
- **Galat infrastruktur tidak dihitung:** `FmsGalatInfrastruktur::menghentikanPutaran()` (menggabungkan `adalah()`, yang membaca SQLSTATE 40001 dan kelas 08, kode driver 1040/1053/1205/1213/2002/2003/2006/2013/2055, `DeadlockException`, `LostConnectionException`, dan "database is locked", dengan `AuditLog::mematikanTransaksi`) menghentikan putaran seketika; baris dilepas tanpa dihitung (`percobaan` dikembalikan, lease dilepas) dan tidak ikut batas 5. Teks peserta yang kebetulan berbunyi "Lost connection" tidak membuat galat program tampak sebagai infrastruktur (pesan hanya diperiksa pada pengecualian driver asli). Bila pencatatan galat itu sendiri gagal, database dianggap bermasalah dan putaran berhenti. `mematikanTransaksi` efektif hanya pada tingkat transaksi >= 1; pengirim berjalan di tingkat 0, jadi `adalah()` yang bekerja di produksi.
- **Penyimpangan dari kalimat spesifikasi (disengaja):** spesifikasi F-2 butir 3 menyebut hitungan dari riwayat `fms_outbox_percobaan`. Hitungan disimpan di kode `alasan` (kolom yang sudah ada), dalam `UPDATE` yang sama dengan perpindahan status. Alasannya: penulisan riwayat bisa justru yang gagal (penghitung riwayat tidak naik persis saat galat terjadi, dan baris racun dicoba selamanya); `UPDATE` bersyarat (`SENDING` dan nilai `percobaan` saat klaim) atomik; hasil lain apa pun (sukses, 5xx, jaringan, kirim ulang, bangun ulang) menimpa `alasan` sehingga rangkaian "beruntun" terputus sendiri. Kerugiannya: panel riwayat tidak menampilkan satu baris per galat (hanya alasan, pesan, dan log `galat_beruntun`).
- **`percobaan` dikembalikan** ke nilai sebelum klaim pada galat program: kolom itu menghitung POST yang selesai diklasifikasi (backoff, batas tiga percobaan untuk balasan tak dikenal), jadi galat program tidak boleh mencemarinya.
- **Kirim ulang** (`alasan` menjadi `null`, `percobaan` 0, kunci baru) dan **Bangun ulang** mereset hitungan. Bangun ulang yang ditolak karena data masih salah menimpa `alasan` dengan alasan data.
- **Email** (`FmsPengirimEmail`): tanpa kolom alasan, hitungan beruntun disimpan sebagai awalan `GALAT_PROGRAM_<n>: ` pada `email_pesan_terakhir` (`FmsAlasan::pesanGalatEmailKe` dan `hitungGalatEmail`, diurai ketat). Galat ke-3: `status_email = NEEDS_ADMIN` dengan teks `FmsAlasan::PESAN_GALAT_PROGRAM_EMAIL` (*"Terjadi galat program berulang saat mengirim email. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang email."*); `email_percobaan` dikembalikan sehingga batas 8 untuk kegagalan SMTP dan penyusunan isi tidak tercemar. Kegagalan SMTP dan penyusunan isi tetap memakai jalur dan batas 8 percobaan yang sudah ada. `status_sinkron` tidak pernah disentuh.
- **Pemeriksa status** (`FmsPemeriksaStatus`): tanpa `catch` sebelumnya, pengecualian satu baris membatalkan seluruh putaran dan, karena `next_attempt_at` baris itu tidak maju, baris itu selalu di depan antrean sehingga baris di belakangnya tak pernah diperiksa. Kini galat per baris ditangkap, pemeriksaan baris itu dijadwalkan ulang seperti "belum tercatat" (25 menit, 3 jam, atau 12 jam menurut umur baris), putaran lanjut, dan berhenti setelah 5 galat program atau seketika untuk galat infrastruktur. Tanpa eskalasi 3 kali: baris yang diperiksa sudah `NEEDS_ADMIN`. Ini tafsiran atas butir 6 spesifikasi (pemeriksa tidak punya `break` pada galat per baris, tetapi punya masalah setara).
- **Log:** `FMS: galat program ...` (error), `FMS: putaran ... dihentikan karena galat program berulang ...` (warning), dan padanan infrastruktur; konteks hanya `order_uuid`, `exception` (nama kelas), dan `galat_beruntun`. Pesan pengecualian tidak pernah dicatat atau disimpan (bisa memuat nilai bind atau data peserta).
- **Exit code** command tetap 0 walau putaran berhenti karena galat (keluaran memuat `galat=N` dan `(berhenti: galat)`); memantau lewat log. Mengembalikan `FAILURE` hanya bila berhenti karena galat adalah usulan terbuka (callback jadwal F-1 sudah mencatat exit code bukan 0 sebagai peringatan).
- **Risiko sisa:** galat fatal yang tak tertangkap (kehabisan memori, proses dibunuh) di tengah satu baris meninggalkan baris `SENDING`; lease habis dalam 5 menit lalu diklaim lagi, `percobaan` naik tiap klaim, tanpa eskalasi.

### 4.7 Jadwal tanpa `proc_open` (F-1)

Berkas: `app/Console/Kernel.php` (`jadwalkan()`, seam `procOpenTersedia()`), `app/Support/JadwalCron.php`, `app/Console/Commands/CekJadwal.php`. Tanpa konfigurasi atau env baru.

- **Masalah:** di cPanel `proc_open` dimatikan untuk PHP CLI (deploy 15 Des: `composer install` gagal di `package:discover`). `$schedule->command()` memakai Symfony Process (`proc_open`), sehingga `schedule:run` tidak bisa menjalankan satu command terjadwal pun: `payments:sync-pending`, `audit:prune-auth`, `activitylog:clean`, `auth:clear-resets`, dan semua command FMS. Pada kode lama `schedule:run` tetap mencetak "DONE" (`ScheduleRunCommand::runEvent` mengembalikan `$event->exitCode == 0` dan `exitCode` masih `null` saat pengecualian dilempar sebelum proses dimulai); galatnya hanya ada di log harian.
- **Dua mode:** `proc_open` tersedia (`function_exists` dan tidak tercantum di `disable_functions`) = `Event` command (Symfony Process), waktu berhasil dicatat lewat `onSuccess` dan exit code bukan 0 lewat `onFailure`. Tidak tersedia = `CallbackEvent` bernama (nama = teks command) yang memanggil `JadwalCron::jalankanDalamProses` (`Artisan::call` dan penangkap `Throwable`). Seam tes: `protected Kernel::procOpenTersedia()`.
- **Aturan jadwal:** frekuensi, `withoutOverlapping`, dan `when()` identik di kedua mode (dibandingkan `tests/Feature/Console/JadwalTanpaProcOpenTest`). Entri baru **wajib** lewat `jadwalkan()`.
- **Satu kegagalan tidak menghentikan command lain:** galat ditangkap di callback; `Log::error` hanya nama command dan kelas galat (tanpa pesan); exit code bukan 0 = `Log::warning` nama command dan kode saja. Galat fatal PHP (kehabisan memori, `exit()`) di mode in-process mengakhiri seluruh putaran menit itu, dan kunci `withoutOverlapping` command yang mati tidak dilepas sampai kedaluwarsa (10 sampai 30 menit; exception biasa dan exit code bukan 0 melepasnya). Pemulihannya `php artisan schedule:clear-cache` (dites di `JadwalTanpaProcOpenTest`); selengkapnya di checklist ("Catatan `proc_open`").
- **Perilaku Laravel 10.48 yang diverifikasi dan dijadikan tes:** `withoutOverlapping()` dan `onOneServer()` pada `CallbackEvent` wajib `name()` lebih dulu; `runInBackground()` pada callback melempar `RuntimeException`; callback yang mengembalikan `false` atau melempar berexit code 1; mutex `withoutOverlapping` dilepas di `Event::finish()` (blok `finally`) walau callback melempar; `ScheduleRunCommand::runEvent` sudah menangkap `Throwable` per event. Command berjalan berurutan (bukan paralel) di kedua mode karena `runInBackground` tidak dipakai.
- **`app:cek-jadwal [--periksa]`:** mencetak `proc_open tersedia: ya|tidak`, `mode jadwal: process|in-process|campuran|tidak ada entri jadwal`, tabel (perintah, cron, `Lolos filter`, waktu terakhir berhasil dalam WIB), dan ringkasan `payments:sync-pending` (peringatan bila belum pernah atau lebih dari 15 menit, `CekJadwal::BATAS_BASI_MENIT`); `--periksa` keluar dengan kode 1 pada keadaan itu. Tidak menjalankan command, tidak menulis waktu terakhir berhasil, tidak menampilkan konfigurasi; kolom `Lolos filter` untuk command ber-`withoutOverlapping` memakai pemeriksaan kunci Laravel yang mengambil lalu segera melepas kunci itu (aman dipanggil manual, bukan dalam loop rapat). Cara membaca keluaran ada di checklist ("Deploy FMS lanjutan").
- **Cache:** waktu terakhir berhasil disimpan dengan `Cache::forever('jadwal:terakhir:{nama}')` (mis. `jadwal:terakhir:audit:prune-auth --days=180`), ISO-8601 UTC. Wajib driver yang tersimpan antar proses (`file`, `database`, atau `redis`); `array` membuat semuanya "belum pernah" (command memperingatkan); hindari `memcached` karena kunci mengandung spasi. Gagal menulis cache tidak membuat command dianggap gagal.
- **Tes lama:** `FmsKernelScheduleTest` mencari event lewat `$event->command`, jadi hanya valid pada mesin dengan `proc_open`.

### 4.8 Isi email invoice DP dan kwitansi (F-3)

Berkas: `FmsEmailIsi`, `invoice-peserta.blade.php`, `kwitansi-peserta.blade.php`, `teks-peserta.blade.php`, `partials/sisa-pelunasan.blade.php`, `partials/langkah-berikutnya.blade.php`, `FmsKonfigurasi::emailPelunasanHari()`. Teks lengkap dan prasyarat produksi ada di checklist bagian 6. Semua nilai dihitung **sekali** di `FmsEmailIsi` dan dibaca apa adanya oleh versi HTML dan teks, jadi kedua versi tidak pernah berbeda angka atau tanggal.

- **Invoice DP:** blok "Sisa pembayaran: Rp {sisa}", "Mohon dilunasi paling lambat {batas}", kalimat cara pelunasan, dan tombol "Lunasi via WhatsApp" (`wa_url()` dengan pesan *"Halo Admin, saya {nama} ingin melunasi pembayaran program {judul} (No. {nomor invoice})."*; nama dibatasi 60, judul 80, nomor 40 karakter; nilai di-encode satu kali). Tampil hanya bila dokumen INVOICE, pembayaran sumber berjenis DP, dan sisa > 0.
- **Sisa** = angka resmi pesanan (`PanelPembayaran::angkaDaftar`: total tagihan dikurangi total dibayar, tanpa rumus baru), dibaca saat email **disusun**. Sisa 0 (lunas, kelebihan bayar, ditutup sebagai potongan), pesanan `canceled` atau gratis, dokumen KWITANSI, atau pembayaran sumber bukan DP: blok tidak tampil.
- **Batas** = tanggal mulai jadwal (tanggal kalender WIB) dikurangi `FMS_EMAIL_PELUNASAN_HARI`. Teks "sebelum kelas dimulai" bila tanpa jadwal, jadwal belajar mandiri, atau batas sudah lewat dibanding HARI INI (WIB) saat email disusun (batas yang jatuh hari ini masih berlaku).
- **Kwitansi:** blok "Langkah berikutnya": program LMS (`programs.lms_course_id` terisi) = "Akses kelas online Anda di {`LmsService::loginUrl()`} ..." hanya bila URL berskema http/https tanpa userinfo (seluruh blok hilang bila tidak ada URL); program lain = "Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis." ditambah tautan WhatsApp admin bila nomor ada. Di bawah kontak: satu baris *"Punya rekan yang butuh pelatihan serupa? Hubungi kami."* (hanya kwitansi, hanya bila ada kontak).
- **Aturan:** tanpa promosi, diskon, atau banner; rincian email tidak menampilkan potongan atau kode promo; subjek tidak berubah; semua nilai dinamis melewati `satuBaris()` (kini juga membuang karakter pengatur arah tulisan U+202A-202E dan U+2066-2069), termasuk nomor dokumen dari FMS (dibatasi 60 karakter) dan di-escape Blade.
- **Perilaku bawaan yang belum diputuskan pemilik:** program LMS tanpa URL login tidak mendapat teks pengganti; blok kwitansi mengikuti jenis dokumen FMS (bukan sisa web); batas yang sudah lewat memakai "sebelum kelas dimulai" juga untuk kelas yang sudah berjalan; angka 60/80/40 karakter dan rentang 0 sampai 60 hari adalah pilihan developer.

### 4.9 Email peserta tersamar di Activity Log (R-3, F-4)

Berkas: `App\Support\EmailSamar` (pola yang sama dengan `NikSamar`), `FmsPenanganan`.

- `EmailSamar::samarkan(?string $email): string`: huruf pertama bagian lokal, tiga bintang tetap, `@`, domain apa adanya. `budi.santoso@gmail.com` menjadi `b***@gmail.com`; `budi@mail.kantor.co.id` menjadi `b***@mail.kantor.co.id`; `a@x.id` menjadi `a***@x.id`. Kosong atau tidak sah (tanpa tepat satu `@`, domain tanpa titik, UTF-8 rusak) menjadi `-`. Murni dan tidak pernah melempar (dipakai di dalam transaksi aksi admin).
- `EmailSamar::samarkanDalamTeks(?string $teks): string`: menyamarkan setiap alamat di teks bebas; calon alamat yang tidak sah menjadi `-`.
- `FmsPenanganan::perbaikiEmail`: `email_lama` dan `email_baru` dicatat tersamar, plus `email_diubah` = `true` (dua alamat berbeda bisa tersamar menjadi bentuk yang sama, jadi bentuk tersamar tidak membuktikan perubahan). `FmsPenanganan::tandaiSelesai`: `alasan` yang diketik admin dicatat dengan `samarkanDalamTeks`; teks asli tetap di `catatan_penanganan`.
- Tabel Log Aktivitas adalah `activity_log` (tidak ada tabel `audit_logs`). `email` bukan atribut yang diaudit otomatis (`PesanProgram::auditAttributes`).
- Tes penjaga `FmsEmailTidakBocorTest`: satu alamat unik dipasang pada pesanan, lalu semua aksi admin dan semua pengirim dijalankan melalui jalur sukses dan jalur gagal yang pesan galatnya sengaja memuat alamat itu (balasan galat FMS, jaringan putus, penolakan SMTP, pelanggaran RFC, galat program); sesudahnya `activity_log`, `fms_outbox_percobaan`, kolom teks `fms_outbox`, dan log aplikasi dicari alamat utuh (juga huruf besar, URL-encoded, dan bagian lokalnya). Kolom teks `fms_outbox` (mis. `email_pesan_terakhir`) ditimpa langkah berikutnya, jadi dipotret SETELAH SETIAP langkah (`bcPotret`) dan semua potret ikut dicari; jalur galat program `fms:periksa-status` ikut dipicu. Payload beku sengaja tidak diperiksa (memuat data peserta sampai dikosongkan `fms:prune`). Kegagalan database saat aksi admin menulis data pribadi (UPDATE `pesan_programs.email`, `fms_outbox.payload`, `catatan_penanganan`) disimulasikan dengan `DB::beforeExecuting` yang melempar `QueryException` bermuatan SQL dan nilai bind; `laravel.log` tidak boleh memuat alamat, nama, telepon, maupun pesan `(Connection: ..., SQL: ...)` (`FmsPenanganan::tanpaSqlDanBind`). Batas di luar kode: `MAIL_MAILER=log` menulis seluruh email ke `laravel.log`.
- Baris `activity_log` berevent `fms_email_peserta_diperbaiki` yang ditulis sebelum PR lanjutan (staging yang menjalankan kode PR #66) masih memuat alamat utuh: hapus atau sunting sebelum go-live.

### 4.10 Kontrak v1.2: fraud status dan dua alasan baru (tahap W, 21 Des 2026)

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

- **Daftar pendaftar PBK dan webinar:** kolom lencana **FMS** (`Menunggu kirim`, `Mencoba lagi`, `Invoice terbit`, `Perlu tindakan`, `Diabaikan`, `Ditangani manual`, atau `-`) dan filter `?fms=perlu_tindakan|mencoba_lagi|menunggu|terkirim`, dengan jumlah query tetap (tanpa N+1). Dengan fitur mati, kolom, filter, dan query tambahan **tidak ada** (JSON DataTable tetap memuat kunci `fms` berisi string kosong).
- **Detail pesanan:** panel **Sinkron FMS** (status, nomor invoice, jenis dokumen, status email, alasan dan penjelasan siapa yang memperbaiki, `X-Request-Id`, riwayat 15 percobaan terakhir, peringatan baca-saja D6) dan tombol aksi menurut peran. Panel tampil bila FMS menyala atau pesanan itu sudah punya baris; dengan fitur mati halaman ini menjalankan satu `SELECT` ke `fms_outbox` (`FmsPanel::untuk` membaca baris sebelum memeriksa sakelar). Peringatan D6 "Total tagihan pesanan berubah" dibaca dari payload beku dan hilang setelah payload dikosongkan (D8). Form "Tandai ditangani manual" (satu partial `admin/fms/partials/aksi.blade.php`, dipakai panel dan halaman daftar) memuat kalimat tegas "Tindakan ini tidak bisa dibatalkan" (K-W4); tidak ada tombol atau rute "Buka kembali".
- **Halaman Pembayaran > Sinkron FMS:** daftar kartu baris yang butuh tindakan manusia (`FmsOutbox::scopePerluTindakan`: sinkron `NEEDS_ADMIN` (termasuk alasan `GALAT_PROGRAM`), atau sinkron `SENT` dengan email `NEEDS_ADMIN` (termasuk galat program email)), bergaya halaman Rekonsiliasi.
- **Sidebar:** item "Sinkron FMS" dan badge jumlah (satu definisi yang sama dengan filter dan halaman daftar). Tabel yang belum ada (jendela sebelum `migrate`) tidak merusak halaman admin: menu disembunyikan, angka 0.
- **Akses (D2):** route, Form Request, dan `FmsPenanganan` memeriksa peran (tiga lapis); tombol yang pasti ditolak tidak ditampilkan. Tabel peran ada di checklist.
- **Email peserta:** `App\Mail\InvoicePesertaMail` (Markdown, tema dan logo `resources/views/vendor/mail`), view di `resources/views/emails/fms/`. Nama peserta dan judul program di-escape dan ditaruh di blok HTML. Teks lengkap, prasyarat isi, dan status persetujuannya (disetujui 22 Des 2026, D3 dan D7) ada di checklist bagian 6; aturan isi di bagian 4.8.

---

## 6. Tes wajib (Feature, SQLite; API Midtrans dan FMS selalu dipalsukan)

Berkas di `tests/Feature/Fms/` (28 berkas: 21 dari PR #66, 6 dari PR lanjutan, dan `FmsFraudStatusTest` dari kontrak v1.2) dengan fixture `tests/Support/FmsFixtures.php` (dan, untuk kontrak v1.2, `tests/Support/FmsKontrak.php` yang membaca kutipan kontrak `tests/Fixtures/fms/kontrak-v1.2-katalog-error.md`):

| Berkas | Yang dikunci |
|---|---|
| `FmsSignerTest` | Vektor emas dari kontrak FMS (rahasia uji milik kontrak, bukan kredensial; `POST /api/integration/v1/demo?b=2&a=1&a=%C3%A9%20%21`, `timestamp=1790000000`, tanda tangan `a70c7bfc...e06501`), GET badan kosong, urutan query byte (`a=10&a=9`), tiap bagian terikat tanda tangan |
| `FmsKonfigurasiTest`, `FmsMigrasiTest`, `FmsKernelScheduleTest` | Default aman, `base_url` berpath ditolak, satu warning tanpa nilai rahasia, `REQUIRED_PRODUCTION_CONFIG` tidak berubah, migrasi idempoten, nama index <= 64, FK restrict, jadwal hanya aktif bila sakelar menyala. PR lanjutan (F-6, D8): tes config bawaan membaca `config/fms.php` dengan variabel `FMS_*` dikosongkan dari lingkungan proses (`fmsTanpaEnv()`), sehingga lulus untuk `.env` gaya CI, `.env` hasil `cp .env.example .env`, dan `.env` berkredensial; `null` dan `''` diperlakukan sama; bawaan `payload_retensi_hari` 90 |
| `FmsPayloadBuilderTest` | FULL, FULL+promo, DP (diskon 0), invarian "anggap lunas", uang integer, `paidAt` `+07:00`, self-paced tanpa jadwal, rentang terbalik dan > 366 hari, nama dilipat dan dipotong, email huruf kecil dan tak sah = `NEEDS_ADMIN`, tanpa field di luar kontrak, JSON stabil per byte. Tiga tes lama disesuaikan untuk kontrak v1.2: objek transaksi `capture` kini wajib membawa `fraud_status` yang diketahui |
| `FmsFraudStatusTest` (baru, 43 tes) | Kontrak v1.2: `fraudStatus` dan urutannya, `capture` + `accept` / `challenge` / `deny`, `capture` tanpa informasi (tujuh bentuk) = `NEEDS_ADMIN` lokal tanpa data pribadi, normalisasi huruf, `settlement` tanpa informasi = kunci dihilangkan, jalur uang tidak berubah (lewat `MidtransPaymentService`: `challenge` tidak tercatat, `capture` tanpa `fraud_status` tetap tercatat tetapi tidak dilaporkan, FMS mati = nol outbox), pemulihan "Bangun ulang & kirim" dan pencocokan celah lewat `fetchStatus` (accept, tidak diketahui, 404, jaringan putus, challenge), baris `settlement` tidak memanggil Midtrans, penolakan FMS `FRAUD_NOT_ACCEPTED` dan `TAX_PROFILE_MISMATCH` (satu permintaan, permanen, Kirim ulang kunci `:r2`, penutupan otomatis oleh pemeriksa status), dan tampilan admin (panel detail dan halaman Sinkron FMS) untuk ketiga alasan |
| `FmsOutboxAtomikTest` | Satu baris outbox bersama baris buku untuk webhook, webhook ganda, sinkron, dan callback; rollback bersama; fitur mati = nol baris dan nol query; gratis, manual, sebelum go-live, void tidak layak; kegagalan hook (tabel tidak ada, kunci unik, galat pembangun) tidak menahan uang; deadlock dilempar ulang; tanpa HTTP di jalur webhook |
| `FmsClientTest`, `FmsPdfTest` | Header dan tanda tangan terekam dihitung ulang dan cocok, badan terkirim = string yang diberikan (satu byte beda = tanda tangan beda), nonce baru tiap percobaan, tanpa redirect dan retry, klien tidak mencatat log dan tidak membocorkan rahasia lewat `var_dump`, verifikasi PDF (base64 ketat, sha256, `%PDF`, <= 8 MB) |
| `FmsKlasifikasiTest`, `FmsAlasanTest`, `FmsBackoffSirkuitTest` | Tabel penuh respons ke tindakan, **18 alasan** (daftar, status HTTP 409/422, dan kolom "Pengecualian" dibandingkan programatik dengan kutipan kontrak v1.2) dan kode lokal, kelompok perbaikan web/FMS, saran bangun ulang, backoff dan jitter, `Retry-After`, sakelar sirkuit. PR lanjutan: teks `GALAT_PROGRAM` persis, `GALAT_PROGRAM_<n>`, dan penanda galat program pada `email_pesan_terakhir` diurai ketat |
| `FmsKirimOutboxTest` | 201 dan 200, kunci stabil di retry, `CONCURRENT_DUPLICATE`, batas 7 hari, lease `SENDING` kedaluwarsa, dua klaim satu pemenang, pra-cek void dan refund, `--limit` dan `--detik`, log tanpa rahasia dan badan |
| `FmsKirimUlangTest`, `FmsPenangananTest`, `FmsPerbaikiEmailTest` | Kunci `r2`, `r3`, badan sama persis, bangun ulang, klik ganda, otorisasi per peran, Activity Log terdaftar, respons 200 setelah "Proses ulang" menjadi `SENT`. PR lanjutan: `email_lama` dan `email_baru` di Activity Log tersamar, bendera `email_diubah`, tidak ada alamat utuh di tabel `activity_log` maupun riwayat |
| `FmsEmailTest` | Terkirim tepat sekali ke email pesanan terkini, templat per `documentType`, lampiran (nama, mime, byte), tidak ganda, SMTP gagal tidak mengubah status sinkron, PDF rusak tidak dikirim, baris `DILEWATI` tidak diemail, escape nama |
| `FmsPeriksaStatusTest`, `FmsCocokkanOutboxTest`, `FmsPruneTest` | Auto-`SENT` setelah Finance memproses (`payable`, `settledByCreditNote`), pencocokan idempoten dan tanpa email, `--sejak` dan `--dry-run`, retensi. PR lanjutan (D8, F-5): batas 89/90/91 hari sejak dibuat per status akhir; baris SENT 91 hari dikosongkan dan 89 hari belum; `NEEDS_ADMIN` berumur 200 hari (termasuk `GALAT_PROGRAM`) dan `PENDING`/`SENDING`/`FAILED_RETRYABLE` tidak pernah dikosongkan; basis waktu `created_at`, bukan penanda status akhir (juga bila penanda kosong); baris macet yang ditangani ikut aturan sejak dibuat; metadata tetap; idempoten; angka lewat config; jalur nyata; pemangkasan benar-benar per kelompok (jumlah dan isi tiap `UPDATE` dan `DELETE` direkam); email tidak membutuhkan payload |
| `FmsAdminTampilanTest` | Kolom dan filter dengan jumlah query tetap, nama ber-apostrof ter-escape, panel, badge, peringatan D6, halaman daftar, 403 untuk peran yang tidak berhak. PR lanjutan (K-W4): form "Tandai ditangani manual" memuat kalimat "tidak bisa dibatalkan" di panel dan halaman daftar, hanya untuk peran dan baris yang berhak, dan tidak ada aksi "Buka kembali" |
| `FmsReviewAdversarialTest` | Temuan tinjauan: `JsonDataSeeder` mengosongkan outbox bersama buku pembayaran (anak lebih dulu, tanpa baris yatim); kode terpasang sebelum migrasi kolom transaksi dijalankan tetap membukukan uang, dengan FMS mati maupun menyala |
| `JadwalTanpaProcOpenTest`, `CekJadwalTest`, `JadwalKabelProduksiTest` (`tests/Feature/Console/`), `JadwalCronTest` (`tests/Unit/`), fixture `tests/Support/JadwalUji.php` dan `tests/Support/JadwalSubproses.php` (menjalankan artisan dan Kernel asli di proses PHP terpisah dengan `disable_functions=proc_open`; membuktikan kabel deteksi `proc_open` yang di tes lain dipalsukan) | F-1: asumsi Laravel 10.48 (nama wajib, `runInBackground` pada callback, exit code, mutex dilepas); mode proses persis seperti sebelum F-1; mode dalam-proses = semua sembilan entri `CallbackEvent` bernama sama dengan command dengan jadwal, `withoutOverlapping`, dan `when()` identik; `schedule:run` benar-benar menjalankan `payments:sync-pending` dan `fms:prune`; satu command yang melempar galat atau exit code bukan 0 tidak menghentikan berikutnya dan log hanya nama command dan kelas galat; gagal menulis cache tidak membuat command gagal; `app:cek-jadwal` (mode, waktu WIB, ambang 15 menit, `--periksa`, tidak menulis waktu terakhir, peringatan driver `array`, mode campuran dan kosong); argumen dan opsi tiap entri sampai ke command dalam-proses (broker `invites`, `--days=180`, `--days=365 --force`); kunci yang menyangkut dan `schedule:clear-cache`; kabel produksi: Schedule asli, `app:cek-jadwal`, dan `schedule:list` di proses PHP terpisah dengan dan tanpa `proc_open` |
| `FmsGalatProgramTest`, `FmsGalatProgramEmailTest`, `FmsGalatProgramStatusTest` | F-2: baris A, B, C dengan A rusak (B dan C terkirim, A dieskalasi pada putaran ketiga dan hanya A masuk perlu tindakan); hitungan `percobaan` tidak tercemar; galat sementara FMS memutus rangkaian; klaim yang diambil proses lain tidak dihitung; galat infrastruktur (koneksi putus, deadlock) menghentikan putaran tanpa eskalasi dan tidak ikut batas; pencatatan galat yang gagal menghentikan putaran; batas 5 galat per putaran hanya menunda; Kirim ulang dan Bangun ulang mereset hitungan; Tandai ditangani manual; scope, badge, filter, halaman Sinkron FMS, dan panel; log tanpa pesan galat mentah atau data pribadi; padanan untuk email dan pemeriksa status; keluaran command dan exit code 0 |
| `FmsEmailIsiTest` | F-3: `FMS_EMAIL_PELUNASAN_HARI` (bawaan 7, rentang 0 sampai 60, nilai tak sah kembali 7); sisa dari angka resmi (DP saja, DP + pelunasan sebagian, refund sebagian, sisa 0, canceled); batas H-N dalam WIB termasuk tepi tengah malam, "sebelum kelas dimulai" untuk tanpa jadwal, self-paced, atau batas lewat; tautan WhatsApp ter-encode satu kali, nama dan judul berkarakter khusus, RLO dibuang, batas panjang 60/80/40; nomor WhatsApp kosong; kwitansi LMS (URL login, URL tidak aman tidak tampil, tanpa `loginUrl` blok hilang) dan non-LMS; HTML dan teks memuat nilai yang sama; tanpa kata diskon atau promo; satu baris ajakan hanya di kwitansi; lewat `fms:kirim-email` dan pengirim sungguhan |
| `EmailSamarTest`, `FmsEmailTidakBocorTest` | F-4 (termasuk kegagalan penulisan database aksi admin yang tidak boleh membocorkan alamat, payload, atau alasan ketikan admin ke `laravel.log`): `EmailSamar` (dataset: email normal, subdomain, satu huruf, kosong, tidak sah; fuzz tidak pernah melempar; `samarkanDalamTeks`); penjaga: tidak ada alamat utuh di `activity_log`, `fms_outbox_percobaan`, kolom teks `fms_outbox`, maupun log setelah semua aksi admin dan semua pengirim dijalankan (jalur sukses dan gagal), (kolom teks `fms_outbox` dipotret tiap langkah karena ditimpa langkah berikutnya), dan alamat tidak ikut ke badan email DP dan kwitansi maupun tautan WhatsApp |

Penjaga lama yang harus tetap hijau: `PembayaranSatuPintuTest` (pemindai satu pintu tulis), `EnvExampleTest`, `LogAktivitasPembayaranTest` (event terdaftar), `RouteAuthorizationTest`, `RequiredSecretsTest`, `PembayaranMidtransTest`. `tests/TestCase.php` menambahkan `FmsOutbox` dan `FmsOutboxPercobaan` ke model yang menolak atribut terbuang diam-diam.

**Hasil verifikasi PR integrasi #66 (tahap dokumentasi, 21 Des 2026; PHP 8.3 lokal, SQLite `:memory:`, API Midtrans dan FMS dipalsukan):**

- `php artisan test`: **4359 lulus, 0 gagal, 2 peringatan** (22164 asersi, 517,65 detik). Dua peringatan itu lama dan sudah ada di baseline (`BatchSertifikatKompetensiTest` S6: tidak ada berkas `.env`). Baseline `main` 3671 lulus, jadi selisihnya 688 tes baru. Tidak ada tes lama yang diubah; satu-satunya berkas tes lama yang disentuh adalah `tests/TestCase.php` (dua model ditambahkan ke daftar penolak atribut terbuang).
- `vendor/bin/pint --test`: 79 berkas PHP **baru** lulus (yang diperiksa CI). Dari 16 berkas lama yang diubah, 12 lulus dan 4 sudah gagal Pint di `main` (bagian 7).
- `php artisan migrate:fresh` pada SQLite sementara: seluruh migrasi lulus; `migrate` kedua = "Nothing to migrate"; `migrate:rollback --step=2` lalu `migrate` lagi lulus; skema diperiksa (index dan FK bernama, dua kolom nullable, nol baris).
- Fitur mati secara bawaan, alur pembayaran penuh: webhook (dua kali), sinkron, dan callback browser untuk satu pesanan DP dan satu pesanan penuh menghasilkan 2 baris buku, **0 baris `fms_outbox`, 0 query ke `fms_outbox`, 0 permintaan HTTP, 0 email** (dijalankan dengan tes sementara yang tidak dikomit, selain `FmsOutboxAtomikTest` yang mengunci hal yang sama secara permanen).

**Pembaruan tahap W (kontrak v1.2; 21 Des 2026; PHP 8.3 lokal, SQLite `:memory:`, API Midtrans dan FMS dipalsukan):**

- `php artisan test` penuh: **4419 lulus, 0 gagal, 2 peringatan** (22544 asersi, 644,15 detik). Dua peringatan itu sama dengan baseline (`BatchSertifikatKompetensiTest` S6: tidak ada berkas `.env`). Baseline sebelum tahap ini 4359 lulus, jadi selisihnya **60 tes baru**: `FmsFraudStatusTest` 43, `FmsAlasanTest` 11, `FmsKlasifikasiTest` 6. Tes lama yang diubah: `FmsKlasifikasiTest` dan `FmsAlasanTest` (16 menjadi 18 alasan), serta tiga tes yang memakai objek transaksi `capture` tanpa `fraud_status` (`FmsPayloadBuilderTest` dua tes, `FmsCocokkanOutboxTest` satu tes), karena kontrak v1.2 menolak `capture` tanpa fraud status. Tidak ada tes lain yang diubah.
- Payload hasil pembangun (delapan skenario: settlement dengan dan tanpa `fraudStatus`, `capture` dengan `accept`, `challenge`, `deny`, huruf besar yang dinormalkan, berjadwal) diperiksa terhadap **skema zod FMS yang sebenarnya**, diekstrak dengan `git show` dari commit kontrak `edc593f9086f53b15ff2cbfb6b6aec64db682004` (`src/server/services/participant-payments.ts` dan helper `common.ts`, `due-date.ts`), dijalankan dengan zod 4.6.7 yang dipasang di folder sementara (bukan di repositori ini): kedelapan lolos; empat kontrol negatif (`fraudStatus` huruf besar, nilai asing, angka, `transactionId` hilang) ditolak. Fungsi `assertFraudAccepted` asli FMS atas kedelapan payload itu: enam diterima, dua (`capture` + `challenge`, `capture` + `deny`) ditolak `FRAUD_NOT_ACCEPTED`, sesuai rancangan.
- Uji mutasi singkat (dikembalikan setelahnya): menebak `accept`, membuang pemeriksaan `capture`, memaksa `accept`, tidak mengambil objek Midtrans untuk `capture`, menghapus `TAX_PROFILE_MISMATCH` dari daftar, dan membuang normalisasi huruf masing-masing menggagalkan sedikitnya satu tes.
- `vendor/bin/pint --test`: 12 berkas PHP baru dan yang diubah pada tahap ini lulus.

**Hasil verifikasi PR lanjutan (22 Des 2026, commit `5f7640c`; PHP 8.1.2 sungguhan, SQLite `:memory:`, API Midtrans, FMS, dan LMS dipalsukan):**

- Folder terarah `tests/Feature/Fms` (27 berkas), `tests/Feature/Console`, `tests/Feature/Infrastruktur`, `tests/Feature/EnvExampleTest.php`, dan `tests/Unit/JadwalCronTest.php`: **1084 lulus, 0 gagal (6241 asersi)**, pada dua bentuk `.env`: gaya CI (`APP_ENV=testing`, `php artisan key:generate`) dan hasil `cp .env.example .env`. Suite penuh PR lanjutan tidak termasuk dalam verifikasi ini; jalankan sebelum merge.
- Tes lama yang asersinya disesuaikan dengan keputusan 22 Des (tes lain hanya ditambah): `FmsKonfigurasiTest` (tes config bawaan: `payload_retensi_hari` 365 menjadi 90 karena D8, dan dibaca dari `config/fms.php` dengan `FMS_*` dikosongkan, F-6; ditambah asersi `FMS_PERCOBAAN_RETENSI_HARI` dan `FMS_PAYLOAD_RETENSI_HARI` di `.env.example`), `FmsPruneTest` (tes retensi 365 hari sejak dibuat diganti tes 90 hari sejak dibuat; `NEEDS_ADMIN` kini tidak dipangkas, D8), dan `FmsPerbaikiEmailTest` (`email_lama` dan `email_baru` kini tersamar, R-3).
- Batas yang diketahui: tes FMS lain mengandaikan `FMS_ENABLED` dan `FMS_EMAIL_ENABLED` mati di lingkungan (mereka menyalakannya sendiri lewat `FmsFixtures::aktifkan()`); `.env` yang menyalakan keduanya (mis. `.env` staging) membuat sebagian tes folder `tests/Feature/Fms` gagal. Jalankan tes dengan `.env` yang mematikan keduanya (keadaan CI dan `.env.example`). Usulan terbuka: tambahkan `FMS_ENABLED=false` dan `FMS_EMAIL_ENABLED=false` ke `phpunit.xml`.
- Uji MariaDB lokal: lihat checklist bagian 11 butir 13 (enam tes gagal yang sama dengan commit dasar; paritas penuh belum terbukti).

---

## 7. Cara kerja yang harus dijaga (aturan repositori)

- Komentar, docblock, pesan, dan nama tes dalam Bahasa Indonesia dengan docblock yang menjelaskan alasan.
- Tidak ada panggilan jaringan nyata dari tes (`Http::fake`, `Mail::fake`); PHP 8.1; SQL portabel MySQL/MariaDB dan SQLite.
- Status pembayaran hanya lewat `MidtransPaymentService`/`PembayaranService`; integrasi FMS tidak menulis status pesanan. PR lanjutan tidak menyentuh `PembayaranService` maupun alur Enroll.
- Command terjadwal baru wajib didaftarkan lewat `Kernel::jadwalkan()` (bagian 4.7), bukan `$schedule->command()` langsung.
- Pesan pengecualian program tidak boleh dicatat atau disimpan (bisa memuat nilai bind atau data peserta): log hanya `order_uuid`, nama kelas galat, dan hitungan. Alamat email peserta tidak boleh ditulis utuh ke `activity_log`, `fms_outbox_percobaan`, kolom teks `fms_outbox`, atau log aplikasi; pakai `EmailSamar` (bagian 4.9), dan perluas `FmsEmailTidakBocorTest` bila menambah jalur tulis baru.
- Berkas PHP baru wajib lolos `vendor/bin/pint --test` (CI memeriksa berkas baru). Empat berkas lama yang diubah branch ini (`PesanProgramController`, `PesanProgram`, `JsonDataSeeder`, `routes/web.php`) sudah gagal Pint di `main`; tidak diformat ulang agar diff tidak membengkak.

---

## 8. Di luar cakupan (dicatat, JANGAN dikerjakan di PR ini)

**Fase 2, BELUM dibangun:** pelaporan **pelunasan** (DP lalu pelunasan manual), **refund**, **void**, dan **pembatalan** pesanan ke FMS (nota kredit, pembatalan pengakuan, perubahan jadwal). Di fase 1 perubahan ledger setelah invoice terbit tidak diteruskan dan tidak diblokir; panel hanya memperingatkan (D6) dan Finance menyesuaikan di FMS secara manual. Kontrak menolak `kind: "pelunasan"` dengan `KIND_NOT_SUPPORTED`, jadi web tidak mengirimnya.

**Fase 3, BELUM dibangun:** rekonsiliasi **pencairan** Midtrans (pencocokan settlement bank dengan saldo akun Midtrans di FMS). Kolom `midtrans_transaction_id` yang disimpan sekarang disiapkan sebagai kunci pencocokannya.

**Di luar cakupan PR lanjutan juga (ditunda pemilik, 22 Des 2026):** pelunasan online lewat Midtrans; FMS fase 2 (pelunasan manual, refund, void); dan pengalihan e-learning (W-2). Program self-paced ditangani Finance dengan menandai produk `WEB-<id>` "diakui saat terbit" di FMS (keputusan Finance dan akuntan; checklist bagian 5).

Lainnya yang tidak dikerjakan: pengiriman segera setelah respons webhook (D9), notifikasi email atau WhatsApp otomatis ke admin (D10), penyimpanan PDF di web, antrean berbasis worker, perubahan alur checkout, dan perubahan perilaku pembayaran yang ada.

---

## 9. Checklist deploy

Ringkas (PR #66): **`migrate` SEBELUM kode baru aktif**; isi `.env`; `FMS_GO_LIVE_DATE` dan `FMS_ENABLED` diisi **TERAKHIR**; cron `schedule:run` tiap menit; uji staging end-to-end.

Ringkas (PR lanjutan, bagian "Deploy FMS lanjutan" di checklist): deploy standar **tanpa migrasi**; `crontab -l` memuat `* * * * * cd ~/public_html && php artisan schedule:run >> /dev/null 2>&1`; tunggu 15 menit lalu `php artisan app:cek-jadwal` (`payments:sync-pending` harus tercatat berjalan dalam 10 menit terakhir); tambahkan `FMS_EMAIL_PELUNASAN_HARI=7` dan `FMS_PAYLOAD_RETENSI_HARI=90` ke `.env` produksi (blok `FMS_*` lama berisi 365) lalu `config:cache`; `FMS_ENABLED` dan `FMS_EMAIL_ENABLED` tetap `false` sampai uji staging lulus (paling lambat 28 Januari 2027) dan go-live 1 Februari 2027.

Rincian, prasyarat sisi FMS, rollback, dan pertanyaan hosting ada di [`docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md`](CHECKLIST-DEPLOY-INTEGRASI-FMS.md).

---

## 10. Format laporan PR

- Ringkasan perubahan per bagian (3 sampai 5).
- Output `php artisan test` (jumlah lulus, gagal, peringatan, durasi) dan `vendor/bin/pint --test` pada berkas PHP baru.
- Konfirmasi tertulis bahwa tidak ada tes lama yang diubah (PR #66) dan bahwa dengan `.env` bawaan jumlah baris `fms_outbox` setelah alur pembayaran penuh adalah 0. Untuk PR lanjutan: daftar tiap asersi tes lama yang diubah beserta alasannya (berkas, nama tes, sebelum menjadi sesudah; bagian 6) dan hasil tes pada dua bentuk `.env`.
- Status keputusan per 23 Des 2026: D1 mengikuti syarat #104, #122, dan #132 (syarat, bukan tanggal); D2 sampai D14 sudah diputuskan pemilik (D3 dan D7 disetujui dengan tambahan F-3 dan menahan `FMS_EMAIL_ENABLED=true` sampai uji staging lulus; D8 = 90 hari; R-3 dan R-8 diputuskan; sisanya default PR #66 disetujui); D15 (jawaban hosting) terjawab 23 Des 2026. Yang masih menunggu pemilik: perlakuan pesanan web antara 1 Jan 2027 dan go-live (usulan K2) dan kebijakan produk self-paced (usulan K3). Perilaku bawaan yang bukan keputusan pemilik (bagian 4.8, bagian 4.6) dilaporkan sebagai usulan.
- Catatan risiko MySQL/MariaDB (bagian 3.4 dan checklist).

---

## Prompt siap tempel untuk developer (PR integrasi #66; untuk PR lanjutan lihat `docs/TUGAS-DEVELOPER-FMS-LANJUTAN.md`)

> Kerjakan `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` di branch `claude/fms-integration-ypdl2e` dari `main` (commit `dd449f0`), sebagai satu PR.
>
> Intinya: setiap pembayaran Midtrans yang sudah terverifikasi (DP atau penuh) dilaporkan ke FMS lewat **outbox** supaya invoice atau kwitansi terbit otomatis, lalu PDF-nya diemail ke peserta.
> - Satu-satunya efek baru di jalur uang adalah satu `INSERT` baris `fms_outbox` di transaksi yang sama dengan baris buku pembayaran. **Tidak ada HTTP, email, atau antrean** di webhook, callback, dan sinkron; kegagalan hook tidak pernah menahan uang.
> - Pengiriman ke FMS (HMAC `FMS1-HMAC-SHA256`, kunci idempotensi `wp:<externalId>`, backoff, sakelar sirkuit) dan email dikerjakan command terjadwal; cron `schedule:run` wajib tiap menit.
> - Fitur **mati secara bawaan** (`FMS_ENABLED=false`, `FMS_GO_LIVE_DATE` kosong): perilaku situs dan semua tes lama tidak boleh berubah. Konfigurasi FMS **tidak** masuk `REQUIRED_PRODUCTION_CONFIG`.
> - Status keputusan pemilik per 23 Des 2026 ada di bagian 2 (D1 mengikuti syarat #104, #122, #132, bukan tanggal; D2 sampai D14 sudah diputuskan; D15 jawaban hosting terjawab 23 Des 2026).
>
> Fase 2 (pelunasan, refund, void, pembatalan) dan fase 3 (rekonsiliasi pencairan) **tidak dibangun** di PR ini. Kode wajib kompatibel PHP 8.1 dan SQL portabel MySQL/MariaDB. Jangan push ke `main`.
