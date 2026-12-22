# Checklist deploy: Integrasi FMS (invoice otomatis dari pembayaran Midtrans)

Instruksi sumber: `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md`. Satu PR (cabang `claude/fms-integration-ypdl2e`, dari `main` commit `dd449f0`).
Kontrak: `docs/INTEGRASI-WEB-UTAMA.md` **v1.2** di repositori FMS, dibaca pada commit `edc593f9086f53b15ff2cbfb6b6aec64db682004` (khusus panduan uji: §17 termasuk skenario 18a sampai 18e; prasyarat go-live: §11; tugas web: §9 butir 13 dan 14). v1.2 aditif terhadap v1.1: bidang opsional `payment.midtrans.fraudStatus` (keputusan CEO #113) dan dua alasan penolakan baru (`FRAUD_NOT_ACCEPTED`, `TAX_PROFILE_MISMATCH`; katalog 18).
Server: cPanel, MySQL/MariaDB, `QUEUE_CONNECTION=sync`, cron `* * * * * php artisan schedule:run` (wajib tiap menit untuk integrasi ini).

**Fitur ini MATI secara bawaan** (`FMS_ENABLED=false`, `FMS_EMAIL_ENABLED=false`, `FMS_GO_LIVE_DATE` kosong). Dengan bawaan itu
situs, webhook Midtrans, dan semua halaman admin berperilaku seperti sebelum integrasi ada: tanpa kolom, menu, atau badge
baru dan tanpa query tambahan di daftar pendaftar dan sidebar (hook outbox kembali seketika, nol baris `fms_outbox`). Dua pengecualian
jumlah query: halaman detail pesanan tetap menjalankan satu query `SELECT` ke `fms_outbox` walau fitur mati (`FmsPanel::muatBaris`
dipanggil sebelum pengecekan sakelar; tidak ada panel yang tampil), dan jalur pencatatan pembayaran Midtrans menambah dua query
`information_schema` (bagian 11 butir 12). Konfigurasi FMS **tidak** masuk daftar rahasia wajib produksi: kredensial kosong
berarti fitur mati, bukan situs mati.

Tanda **[perlu persetujuan]** menandai keputusan yang masih default pengembang dan belum disetujui pemilik (daftar lengkap di bagian 12). Butir yang punya nomor di `docs/BUSINESS-DECISIONS.md` (**#104 sampai #117**, jawaban CEO 21 Des 2026) ditandai **[resmi #nnn]**; hanya yang bernomor yang boleh disebut resmi. Teks email peserta (D3) dan jawaban hosting (D15) **belum** ada nomornya.

> **Perlu rekonsiliasi (21 Des 2026):** dokumen ini memuat dua sumber yang berbeda. (1) **Resmi:** keputusan CEO #104 sampai #117 di `docs/BUSINESS-DECISIONS.md` repositori FMS. (2) **Jawaban pemilik pada sisi web (K-U1, K-U2, K-U3)** yang dimasukkan sesi lain pada hari yang sama dan **belum bernomor resmi**. Keduanya berbeda pada dua hal: (a) *waktu go-live*: #104 = setelah tutup buku akrual Januari 2027 selesai dan PR #6 terpasang di produksi (paling cepat Februari 2027), sedangkan K-U1 = 2027-02-01 dengan tutup buku Januari paling cepat 20 Februari 2027 (K-U3), yaitu go-live lebih dulu daripada tutup buku Januari; (b) *tanggal saldo awal akun Midtrans*: #104 = >= 1 Jan 2027 (di luar pembekuan), sedangkan K-U1/Paket 0-B = <= 2026-12-31. Sampai CEO menetapkan mana yang berlaku dan FMS mencatatnya dengan nomor, **yang resmi hanya #104 sampai #117**; penyebutan 2027-02-01, K-U1, K-U2, dan K-U3 di dokumen ini adalah rujukan sisi web, bukan keputusan resmi.

## Status keputusan pemilik per 21 Des 2026

| Keputusan | Status | Catatan |
|---|---|---|
| D1 Tanggal go-live web | **Syarat waktu resmi (#104)**; tanggal pasti belum ditetapkan secara resmi | Sisi web merujuk **2027-02-01** (K-U1, belum bernomor resmi; bertentangan dengan #104 pada butir (a) banner di atas, perlu direkonsiliasi CEO). Apa pun tanggalnya: `FMS_GO_LIVE_DATE` = tanggal go-live kredensial di FMS, diisi paling akhir bersama `FMS_ENABLED=true`. Pesanan web sebelum go-live diproses manual dan tidak dikirim ke FMS; `--sejak` tidak dipakai sebelum tanggal go-live |
| D2 sampai D7 | Belum disetujui pemilik, kecuali yang bernomor resmi: D3 pengiriman email lewat web (#114, 3.5) dan D4 sebagian (#114, 3.3) | Teks email (D3) dan penyalaan email (D7) menahan `FMS_EMAIL_ENABLED=true`: tetap `false` sampai teks disetujui |
| D8 Retensi (payload dikosongkan setelah 365 hari) | Belum diputuskan | Berbeda dari retensi LMS 90 hari (K-U2, belum bernomor); nilai tidak diubah sebelum pemilik memutuskan |
| D9 sampai D15 | Belum disetujui pemilik, kecuali D14 (#116) | D15 (jawaban hosting) menahan uji staging |
| Aturan mundur | Usulan (pemilik dapat mengubah) | Rujukan sisi web: bila uji staging (G-W3) belum lulus pada 28 Januari 2027, go-live mundur ke 2027-03-01; developer tidak menggeser tanggal sendiri. Ikut direkonsiliasi dengan #104 |

Rincian per keputusan ada di bagian 12.

---

## 0. Ringkasan: apa yang ditambahkan

| Area | Isi |
|---|---|
| Buku pembayaran | Dua kolom nullable baru di `pembayaran_pesanan`: `midtrans_transaction_id` dan `midtrans_transaction_status` (D13). Diisi hanya untuk pembayaran Midtrans baru, dan hanya bila kolomnya sudah ada. |
| Outbox | Tabel baru `fms_outbox` (satu baris per pembayaran Midtrans yang dilaporkan, payload JSON beku) dan `fms_outbox_percobaan` (riwayat panggilan, tanpa data pribadi). Satu `INSERT` di transaksi yang SAMA dengan baris buku (`PembayaranService::catatDariMidtrans`); tidak ada HTTP atau email di jalur webhook/callback; kegagalan hook tidak pernah menahan uang. |
| Pengirim | `fms:kirim-outbox` tiap menit: POST bertanda tangan HMAC ke FMS, kunci idempotensi `wp:midtrans:<uuid>` yang stabil, backoff 1 mnt, 5 mnt, 15 mnt, 1 jam, lalu 6 jam, sakelar sirkuit agar IP tidak terkunci FMS. |
| Pemeriksa dan perawatan | `fms:periksa-status` (30 menit; baris menunggu Finance otomatis `SENT` setelah "Proses ulang"), `fms:cocokkan-outbox` (tiap jam; menutup celah), `fms:prune` (harian; retensi data pribadi). |
| Email peserta | Mailable `App\Mail\InvoicePesertaMail` (Markdown, tema dan logo `resources/views/vendor/mail` yang sudah ada) dengan dua templat: **INVOICE** (umumnya DP) dan **KWITANSI** (umumnya lunas). Templat dipilih menurut `documentType` pada PDF dari FMS, bukan menurut jenis pembayaran di web. |
| Lampiran | PDF **diambil ulang dari FMS saat email dikirim** (selalu versi terkini), diverifikasi (base64 ketat, sha256, awalan `%PDF`, maksimal 8 MB), dilampirkan dari memori. **PDF tidak disimpan** di database maupun disk; yang tercatat hanya nomor dokumen, jenis, ukuran, dan sha256 di riwayat percobaan. |
| Command email | `fms:kirim-email` tiap menit (`withoutOverlapping`), batas `FMS_EMAIL_BATCH` (10) per putaran dan `FMS_ANGGARAN_DETIK` (40 dtk). Hanya berjalan bila `FMS_ENABLED` **dan** `FMS_EMAIL_ENABLED` menyala. |
| Pencegah email ganda | Klaim atomik (`UPDATE` bersyarat, tanpa `SKIP LOCKED`) dan `email_sent_at`. Sifatnya **at-least-once**: bila proses mati tepat setelah SMTP menerima email dan sebelum `email_sent_at` tertulis, email dikirim sekali lagi (celah ini diterima dan dicatat di docblock `FmsPengirimEmail`). |
| Kegagalan email | Backoff sendiri (1 mnt, 5 mnt, 15 mnt, 1 jam, lalu 6 jam) maksimal 8 percobaan, lalu `status_email = NEEDS_ADMIN`. **Tidak pernah menyentuh `status_sinkron`**: invoice di FMS tidak ikut gagal karena email peserta bermasalah. |
| UI admin | Kolom lencana **FMS** dan filter `?fms=` di daftar pendaftar PBK dan webinar; panel **Sinkron FMS** di detail pesanan; halaman **Pembayaran > Sinkron FMS** (perlu tindakan); badge jumlah di sidebar. |
| Tindakan admin | Kirim ulang, Kirim ulang email, Bangun ulang & kirim, Tandai ditangani manual, Perbaiki email peserta; semuanya tercatat di Log Aktivitas dengan 5 event baru berlabel Indonesia. |
| Kontrak v1.2 (21 Des 2026) | Payload membawa `payment.midtrans.fraudStatus` (nilai `fraud_status` Midtrans apa adanya; **tanpa kolom baru di buku**, dibaca dari objek transaksi). `capture` yang fraud status-nya tidak diketahui **tidak dikirim dan tidak ditebak**: `Perlu tindakan` dengan alasan lokal `FRAUD_STATUS_TIDAK_DIKETAHUI`, dipulihkan **Bangun ulang & kirim** lewat Midtrans. Dua alasan FMS baru: `FRAUD_NOT_ACCEPTED` dan `TAX_PROFILE_MISMATCH` (keduanya permanen, tanpa coba lagi otomatis). Tidak ada migrasi baru. |

Yang **tidak** berubah: arti kolom pesanan, status pembayaran (tetap hanya lewat `MidtransPaymentService`/`PembayaranService`), perilaku webhook,
callback, dan sinkron Midtrans, checkout publik, pesanan gratis dan manual (tidak pernah dilaporkan), dan semua tes lama.

**Belum dibangun (fase 2 dan 3):** pelunasan, refund, void, dan pembatalan tidak diteruskan ke FMS; rekonsiliasi pencairan Midtrans belum ada.
Lihat bagian 8 (SOP) dan bagian 11.

---

## 1. Prasyarat sisi FMS (dikerjakan tim FMS dan Finance SEBELUM go-live)

Rujukan: kontrak §11. Centang semua sebelum `FMS_ENABLED=true` di web. Beberapa butir **tidak dapat diperbaiki setelah invoice pertama terbit**.

- [ ] **Server FMS:** `INTEGRATION_MASTER_KEY` terpasang; `TRUST_PROXY` benar bila FMS di belakang proxy (IP allowlist membaca IP klien dari proxy; salah = `FORBIDDEN_IP` atau semua permintaan dianggap satu IP); jam server FMS akurat (NTP).
- [ ] **Akun penerima Midtrans [resmi #108, #104]:** akun bagan akun aset "Midtrans (dalam penyelesaian)" (tidak dapat dipilih pada pencatatan kas manual), lalu akun kas/bank dengan **saldo awal 0** dan **tanggal saldo awal SEBELUM tanggal go-live** (ketat; bukan di periode yang sudah ditutup). Menurut #104 tanggal saldo awal akun **>= 1 Jan 2027**, di luar pembekuan 23 Des 2026 sampai 5 Jan 2027 (menggantikan usulan lama "dibuat sebelum Desember 2026 ditutup"). Menurut #108 pembayaran web **wajib** masuk akun penampung ini (FMS menolak rekening bank biasa sebagai akun penerima; penolakan itu paket R7-C4 di sisi FMS); pencairan ke BCA dicatat Finance sebagai Transfer.
- [ ] **Profil pajak FMS non-PKP [resmi #110]:** Pajak > Ubah profil pajak, kotak "Perusahaan adalah Pengusaha Kena Pajak (PKP)" **tidak dicentang**. Bila dicentang, setiap pesanan web baru ditolak `TAX_PROFILE_MISMATCH` dan menumpuk di Pengecualian FMS (pengaturan ini tidak tampil di checklist kesiapan FMS; periksa manual).
- [ ] **Pencocokan harian pembayaran web dengan laporan settlement Midtrans berjalan [resmi #113, #107]:** pelaksana Alfina Nur Atika, cadangan Elva Aditya (#117). **Prasyarat go-live; belum ada di FMS pada kontrak v1.2** (paket R7-C2). Tanpa ini integrasi tidak go-live.
- [ ] **Syarat #107 lainnya:** Finance Manager meninjau daftar invoice otomatis **mingguan**, dan kotak **Pengecualian integrasi bersih** sebelum tutup buku; peninjau harian kotak Pengecualian: Alfina Nur Atika, cadangan Elva Aditya (#117). Bila salah satu syarat belum berjalan, integrasi tidak go-live.
- [ ] **Waktu go-live [resmi #104]:** tutup buku akrual **Januari 2027 selesai** dan **PR #6 terpasang di produksi** (paling cepat Februari 2027). Sebelum itu `FMS_ENABLED=false` dan `FMS_GO_LIVE_DATE` kosong.
- [ ] *Catatan sisi web (K-U1/Paket 0-B, belum bernomor):* dokumen sebelumnya menulis tanggal saldo awal akun Midtrans paling lambat 2026-12-31. Itu **bertentangan dengan #104** (>= 1 Jan 2027, di luar pembekuan) dan tidak dipakai sampai CEO merekonsiliasi (lihat banner di atas).
- [ ] **Penomoran invoice dikonfirmasi** oleh Administrator (kalau tidak, setiap event ditolak `NUMBERING_NOT_CONFIRMED`).
- [ ] **Logo, cap, dan tanda tangan tersimpan SEBELUM invoice otomatis pertama** (Pengaturan > Perusahaan & dokumen). Gambar dan teks ini diambil sebagai **snapshot saat invoice terbit** dan invoice yang sudah terbit **tidak dapat diperbaiki**: invoice otomatis pertama tanpa cap atau tanda tangan akan selamanya tanpa keduanya. Periksa PDF contoh dulu. Pastikan juga rekening bank default yang aktif sudah benar (tercetak di blok "Transfer Via").
- [ ] **Kredensial dibuat** (Pengaturan > Integrasi): scope `participant-payments:write` **dan** `participant-payments:read`, **IP allowlist = IP keluar server web** (bagian 2, butir IP), akun penerima = akun Midtrans di atas, **tanggal go-live**. Salin **Key ID** (`fmsk_` + 20 heksa) dan **Rahasia** (tampil sekali; simpan di pengelola rahasia, jangan di chat atau repositori).
- [ ] **Buku belum ditutup** untuk tanggal go-live (2027-02-01) dan sesudahnya. Tutup buku Januari 2027 paling cepat 20 Februari 2027 (K-U3, pengecualian satu kali); buku Februari 2027 tidak ditutup sebelum kotak masuk Pengecualian bersih.
- [ ] **Finance dan Administrator tahu menangani Pengecualian integrasi** ("Proses ulang") dan sudah membaca bagian 9.

---

## 2. Prasyarat sisi web

- [ ] **Backup database** sebelum `migrate`. Akun database aplikasi punya hak `CREATE`, `ALTER`, `REFERENCES` (tabel baru dan kunci asing ke `pesan_programs`, `pembayaran_pesanan`, `users`).
- [ ] **Versi PHP >= 8.1** dan versi MySQL/MariaDB diketahui (pertanyaan D15, bagian 13). Tidak ada paket Composer baru.
- [ ] **Cron `schedule:run` tiap menit** benar-benar berjalan (bukan 5 atau 15 menit); bila tidak, invoice dan email terlambat sebanding.
- [ ] **IP keluar server web** diketahui dan tetap (shared hosting sering memakai IP keluar yang berbeda dari IP masuk). Cara memastikan: dari server, `curl -s https://api.ipify.org` atau tanyakan hosting. Daftarkan IP ini di allowlist kredensial FMS. Bila di belakang Cloudflare atau proxy, `TRUSTED_PROXIES` mengatur IP pengunjung, **bukan** IP keluar.
- [ ] **Jam server web sinkron NTP** (FMS menolak selisih jam lebih dari 5 menit dan `paidAt` lebih dari 5 menit di depan).
- [ ] **`APP_URL`** berisi alamat publik situs (https), karena logo di email diambil dari sana.
- [ ] **SMTP produksi** benar (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_FROM_ADDRESS`), SPF, DKIM, dan DMARC domain pengirim beres.
- [ ] **Teks email disetujui pemilik** (bagian 6) **[perlu persetujuan]**: tanpa ini `FMS_EMAIL_ENABLED` tetap `false`.
- [ ] **Jawaban pertanyaan hosting D15** (bagian 13).
- [ ] **Bukti webhook server Midtrans di staging [resmi #105]**, disaksikan Administrator (Alfina Nur Atika), sebelum go-live: prosedurnya di bagian 4 ("Bukti webhook server"). Hasil periksa kode apa adanya: web **sudah memakai webhook server** (`POST /api/payments/midtrans/notification`, signature `signature_key` diperiksa, status diambil ulang dari API Midtrans), tetapi **belum ada bukti staging** dan dari kode tidak dapat diketahui apakah Notification URL di dasbor Midtrans sudah benar.
- [ ] **Penanggung jawab sisi website [resmi #106]:** CEO (perbaikan, uji bersama, bukti #105).

---

## 3. Urutan deploy dan go-live (langkah demi langkah)

### A. Pasang kode dengan fitur mati (aman, bisa kapan saja)

1. **Backup database.**
2. **`php artisan migrate --force` SEBELUM kode baru aktif** (urutan wajib repositori ini: hook menulis ke tabel baru; lihat juga README "Checklist rilis"). Dua migrasi aditif dan idempoten (melewati tabel/kolom yang sudah ada):
   `2026_12_20_100000_add_midtrans_transaksi_to_pembayaran_pesanan_table` dan `2026_12_20_100100_create_fms_outbox_tables`.
   Bila kode terlanjur aktif sebelum `migrate`, uang tetap aman (bagian 7, "Jendela sebelum migrate"), tetapi jalankan `migrate` segera.
3. `composer install --no-dev --optimize-autoloader`, lalu bersihkan cache karena ada rute dan view baru: `php artisan config:clear && php artisan route:clear && php artisan view:clear`, lalu `config:cache`, `route:cache`, `view:cache`.
4. Cocokkan `.env` dengan `.env.example`: blok `FMS_*` baru. **Biarkan** `FMS_ENABLED=false`, `FMS_EMAIL_ENABLED=false`, `FMS_GO_LIVE_DATE` kosong.
5. **Verifikasi fitur mati:** buka daftar pendaftar, detail pesanan, dan sidebar sebagai admin dan super-admin (tidak boleh ada kolom, filter, menu, atau panel FMS); lakukan satu pembayaran uji kecil dan pastikan `SELECT COUNT(*) FROM fms_outbox` tetap **0** dan pembayaran tercatat seperti biasa. `php artisan schedule:list` menampilkan lima tugas FMS walau sakelar mati (daftar itu hanya menunjukkan jadwal; sakelar diperiksa saat tugas jatuh tempo, dan dengan bawaan hanya `fms:prune` yang benar-benar berjalan).

### B. Isi kredensial (masih belum menyala)

6. Isi `FMS_BASE_URL` (origin FMS **tanpa path dan tanpa garis miring akhir**, `https://`; path ikut ditandatangani sehingga prefiks proxy merusak tanda tangan), `FMS_KEY_ID`, dan `FMS_SECRET`. Tetap `FMS_ENABLED=false`. `php artisan config:cache`.

### C. Uji staging end-to-end

7. Ikuti bagian 4 pada FMS **staging** (bukan produksi: invoice yang terbit tidak dapat dihapus dan nomornya tidak dipakai ulang).

### D. Go-live (semua checklist hijau, dilakukan paling akhir)

8. **Tetapkan tanggal go-live (D1) dalam batas #104 [syarat waktu resmi #104; tanggal pastinya belum ditetapkan secara resmi; sisi web merujuk 2027-02-01 (K-U1, belum bernomor), lihat banner rekonsiliasi di awal dokumen]:** hanya sesudah tutup buku akrual Januari 2027 selesai, PR #6 terpasang di produksi, dan seluruh prasyarat bagian 1 dan 2 (termasuk #105, #107, #113) terpenuhi; paling cepat Februari 2027. Satu tanggal yang SAMA dengan **tanggal go-live kredensial di FMS**. Web boleh lebih lambat dari FMS, **tidak boleh lebih awal**: pembayaran yang dibayar sebelum go-live FMS ditolak `BEFORE_GO_LIVE` (baris menjadi `IGNORED`). Pembayaran sebelum 00:00 WIB tanggal go-live web tidak pernah dilaporkan; pembayaran di antara kedua tanggal dicatat Finance manual di FMS. Pesanan web sebelum go-live (rujukan K-U1: Januari 2027) tetap diproses manual dan tidak dikirim ke FMS.
9. **Rekomendasi: samakan tanggal go-live dengan HARI mengisi `FMS_ENABLED=true`** (D11). Alasannya: pencocokan celah per jam akan membuat baris untuk SEMUA pembayaran Midtrans sejak tanggal go-live yang belum punya baris (dikirim ke FMS, **tanpa email**). Bila tanggalnya lebih tua dari hari menyala, pembayaran lama itu ikut terkirim pada putaran per jam pertama. Perintah `fms:cocokkan-outbox --dry-run` hanya dapat dijalankan setelah fitur menyala (saat mati, perintah itu keluar dengan "nonaktif").
10. Isi `FMS_GO_LIVE_DATE=YYYY-MM-DD` dan `FMS_ENABLED=true` (**keduanya diisi TERAKHIR**), lalu `php artisan config:cache`. `FMS_EMAIL_ENABLED` tetap `false` sampai pemilik menyetujui teks (D3) dan penyalaan (D7); tidak ada tenggat penyalaannya.
11. Satu menit kemudian: `php artisan fms:kirim-outbox` menjawab bukan "nonaktif" (konfigurasi terbaca lengkap) dan cron berjalan (`storage/logs` tanpa peringatan "konfigurasi belum lengkap"). Bila ada pembayaran lama yang mungkin terjaring, jalankan segera `php artisan fms:cocokkan-outbox --dry-run --sejak=YYYY-MM-DD` dan baca daftarnya. Jangan memakai `--sejak` dengan tanggal sebelum tanggal go-live: pesanan sebelum go-live diproses manual dan tidak boleh dikirim ke FMS.
12. **Pembayaran sungguhan pertama:** pantau sampai kolom FMS menampilkan `Invoice terbit`, nomor invoice muncul di panel, invoice ada di FMS (Pelanggan bersumber "Web utama", Invoice, Pembayaran di akun Midtrans), dan **Pembayaran > Sinkron FMS kosong**.
13. **Menyalakan email (terakhir):** Bukan bagian go-live 1 Februari 2027; dilakukan kapan pun sesudahnya, hanya bila pemilik telah menyetujui teks (D3) dan penyalaan (D7). Sampai saat itu `FMS_EMAIL_ENABLED=false`. Setelah teks disetujui dan uji email staging lulus (bagian 6), isi `FMS_EMAIL_ENABLED=true` dan `config:cache`. Baris yang sudah `SENT` sebelum sakelar menyala tidak diemail (`status_email` kosong); hanya pembayaran berikutnya.

**Aturan mundur (usulan, pemilik dapat mengubah):** bila G-W3 belum lulus pada 28 Januari 2027, go-live web mundur ke 2027-03-01 (hari pertama bulan berikutnya, tanpa backfill); `FMS_GO_LIVE_DATE` dan tanggal go-live kredensial di FMS diubah bersama. Pesanan web tetap manual sampai itu. Developer tidak menggeser tanggal sendiri.

---

## 4. Uji staging end-to-end (rujuk skenario di kontrak §17)

Tim FMS menyiapkan staging sesuai kontrak §17.1 (kredensial dengan scope tulis dan baca, akun penerima, tanggal go-live kemarin atau hari ini). Web memakai sandbox Midtrans. Sebelum menyalakan, uji tanda tangan dengan alat curl kontrak §17.2 terhadap `FMS_KEY_ID` yang sama (`/api/integration/v1/ping`) untuk memisahkan masalah kredensial dari masalah kode.

| # kontrak §17.6 | Skenario | Cara memicu dari web | Hasil yang diharapkan |
|---|---|---|---|
| 1 | DP | Daftar program DP, bayar di sandbox | Kolom FMS `Menunggu kirim` lalu `Invoice terbit` dalam 1 sampai 3 menit; di FMS invoice `ISSUED`, `PARTIAL`; email INVOICE (bila email menyala) |
| 5 | Penuh (QRIS) | Daftar program penuh, bayar QRIS | `KWITANSI`, `PAID`; email KWITANSI |
| 2 | Retry kunci sama | Putus jaringan keluar ke FMS (atau salahkan `FMS_BASE_URL` sementara) lalu pulihkan | `Mencoba lagi`, lalu `Invoice terbit` tanpa invoice ganda; kunci di riwayat tetap `wp:midtrans:<uuid>` |
| 3 | Kunci baru, isi sama | Tombol **Kirim ulang** hanya ada untuk baris yang berhenti; dicoba pada skenario 16 dan 17 di bawah | Kunci `wp:midtrans:<uuid>:r2`, FMS menjawab 200 (tidak ada pembayaran baru) dan baris menjadi `Invoice terbit` |
| 14 | Sebelum go-live | Set `FMS_GO_LIVE_DATE` web lebih awal dari go-live kredensial FMS lalu bayar | `BEFORE_GO_LIVE`, baris `Diabaikan` (tidak masuk Pengecualian FMS) |
| 16 | Akun belum diatur | Administrator FMS mengosongkan akun penerima, lalu bayar | `ACCOUNT_NOT_CONFIGURED`, baris `Perlu tindakan` dan badge sidebar +1; setelah diatur dan Finance menekan **Proses ulang**, baris otomatis `SENT` dalam sampai 30 menit (atau **Kirim ulang** dengan kunci `:r2` mendapat 200) |
| 17 | Buku ditutup | Finance menutup periode tanggal bayar, lalu bayar | `BOOKS_CLOSED`; buka periode, **Proses ulang**, baris selesai |
| 18 | Autentikasi | Rahasia salah atau jam server melenceng, lalu bayar | Sakelar sirkuit terbuka setelah satu respons 401: seluruh batch berhenti 15 menit, IP **tidak** terkunci; perbaiki, baris terkirim sendiri |
| 6, 8 sampai 13, 15 | DP kedua, pelunasan, jenis tidak cocok, kelebihan bayar, harga tak konsisten, data berubah, id dipakai ulang, waktu di masa depan | Tidak dipicu dari web (payload web selalu konsisten dan hanya mengirim `dp`/`penuh`); dikunci tes otomatis klasifikasi dan, bila perlu, dicoba dengan curl kontrak §17.3 | Baris `Perlu tindakan` dengan alasan dan penjelasan Indonesia |

**Era akrual (kontrak §17.6b skenario 19 sampai 28 dan §17.9).** Sebelum 2027-01-01 staging FMS berada di **era kas**. Uji staging web (G-W3) dijadwalkan 20 sampai 27 Januari 2027, sesudah tanggal itu; konfirmasi ke operator FMS apakah staging sudah di era akrual pada tanggal uji. Go-live 2027-02-01 sepenuhnya di era akrual: aturan periode program berlaku untuk semua pembayaran yang dilaporkan (perlu verifikasi terhadap kontrak FMS). Bila staging belum di era akrual, operator FMS (pemegang akses basis data staging) menyalakan buku akrual khusus di staging dengan SQL di kontrak §17.9 (**hanya staging**, tidak pernah di produksi) dan mengembalikannya sesudah uji. Skenario yang dapat dipicu dari web:

| # kontrak | Skenario | Cara memicu dari web | Hasil yang diharapkan di web |
|---|---|---|---|
| 19 | Jadwal sah | Program berjadwal (mulai dan selesai terisi, rentang <= 366 hari), bayar | Payload memuat `scheduleStart`/`scheduleEnd` sebagai tanggal WIB (cek di FMS: baris invoice berperiode); `Invoice terbit` |
| 20 | Tanpa jadwal | Program belajar mandiri (D14: dikirim tanpa jadwal) | `PROGRAM_PERIOD_REQUIRED`, `Perlu tindakan` (penjelasan: perbaiki jadwal di web, atau Finance menandai produk "diakui saat terbit") |
| 21 | Tandai produk lalu Proses ulang | Finance menandai produk `WEB-<id>` "diakui saat terbit" di FMS lalu menekan **Proses ulang** | Baris otomatis `SENT` dalam sampai 30 menit, atau **Kirim ulang** (kunci `:r2`) mendapat 200 |
| 22, 24 | Jadwal satu sisi atau rentang > 366 hari | Ubah jadwal program di web (satu sisi kosong, atau rentang lebih dari 366 hari) | Web **tidak mengirim jadwal** (D14), hasilnya sama dengan skenario 20 |
| 23 | Jadwal terbalik | Buat jadwal dengan tanggal selesai lebih awal dari mulai (hanya di staging) | `PROGRAM_PERIOD_INVALID`, `Perlu tindakan`; perbaiki jadwal di web lalu **Bangun ulang & kirim** (super-admin); **Proses ulang** di FMS tidak membantu |
| 26 | Pembayaran sesudah nota kredit | Finance menerbitkan nota kredit sebesar sisa tagihan di FMS, lalu pesanan itu dibayar lagi | `SETTLED_BY_CREDIT_NOTE`, `Perlu tindakan`; tidak ada kirim ulang otomatis |
| 27 | Buku ditutup (kas dan akrual) | Finance menutup periode tanggal bayar | `BOOKS_CLOSED`; buka periode, **Proses ulang** |
| 28 | Era kas tidak menolak karena periode | Kembalikan `accrualStartDate` ke bawaan 2027-01-01, bayar pesanan tanpa jadwal | `Invoice terbit` tanpa periode (tidak pernah `PROGRAM_PERIOD_*`) |

Skenario 25 (jadwal sah menang atas penanda "diakui saat terbit") murni sisi FMS; cukup dipastikan di web bahwa barisnya tetap `Invoice terbit`.

**Kontrak v1.2: fraud status dan profil pajak (kontrak §17.6 skenario 18a sampai 18e; keputusan #113 dan #110).**

| # kontrak | Skenario | Cara memicu dari web | Hasil yang diharapkan di web |
|---|---|---|---|
| 18c | Kartu `capture` + `accept` | Bayar dengan kartu uji sandbox Midtrans yang menghasilkan `capture` dan fraud status `accept` | Payload memuat `"transactionStatus":"capture","fraudStatus":"accept"`; `Invoice terbit` |
| (web) | Kartu `capture` + `challenge` | Bayar dengan kartu uji sandbox yang menghasilkan `challenge` (tinjauan fraud; lihat dokumentasi sandbox Midtrans) | Web **tidak mencatat lunas** (status pesanan tetap menunggu bayar), tidak ada baris FMS. Setelah transaksi disetujui di dasbor Midtrans dan statusnya menjadi `settlement`, pembayaran tercatat dan terkirim (skenario 18d) |
| 18a, 18b | `capture` yang ditolak FMS | Hanya dapat dipicu dengan curl kontrak §17.3 (payload web tidak pernah sengaja mengirim `capture` tanpa `accept`); dikunci tes otomatis `FmsFraudStatusTest` | `Perlu tindakan` dengan `FRAUD_NOT_ACCEPTED`; satu permintaan saja (tanpa coba lagi otomatis); **Proses ulang** di FMS tidak membantu; admin web: periksa Midtrans lalu **Bangun ulang & kirim** (super-admin) |
| (web) | `capture` tanpa `fraud_status` dari Midtrans | Tidak dipicu dari sandbox (Midtrans selalu mengirimnya untuk kartu); dikunci tes otomatis | Pembayaran tetap tercatat lunas di web, baris `Perlu tindakan` dengan `FRAUD_STATUS_TIDAK_DIKETAHUI`, **tidak dikirim**; **Bangun ulang & kirim** mengambil status dari Midtrans |
| 18e | Pengaman PKP | Administrator FMS mencentang PKP di Pajak > Ubah profil pajak (hanya staging), lalu bayar pesanan **baru** | `TAX_PROFILE_MISMATCH`, `Perlu tindakan` (satu permintaan, tanpa coba lagi otomatis); hapus centang PKP, Finance menekan **Proses ulang**, baris otomatis `SENT` dalam sampai 30 menit atau **Kirim ulang** (kunci `:r2`) mendapat 200. **Kembalikan profil ke non-PKP setelah uji** |

**Bukti webhook server Midtrans [resmi #105].** Prasyarat go-live: bukti di staging bahwa pembayaran tercatat oleh **webhook server Midtrans**, bukan hanya callback browser atau cron, disaksikan Administrator (Alfina Nur Atika). Hasil periksa kode apa adanya: endpoint webhook ada dan memeriksa tanda tangan; buku pembayaran **tidak** mencatat jalur pencatat, jadi buktinya diambil dari log dan dasbor Midtrans:

1. Di dasbor Midtrans sandbox, Settings > Payment > Notification URL = `https://<domain-staging>/api/payments/midtrans/notification` (Administrator memotret layarnya).
2. Buat pesanan di staging dan bayar lewat simulator sandbox, lalu **jangan kembali ke halaman situs** (tutup tab sebelum halaman sukses memanggil `POST /pay-success/...`, supaya callback browser tidak terjadi).
3. Dalam beberapa detik, di `storage/logs/laravel-*.log` harus ada baris `Midtrans notification diproses` untuk order itu dengan `result` = `paid` (hasil `paid`, bukan `already_paid`, berarti notifikasi itu sendiri yang mencatat pembayaran; cron `payments:sync-pending` baru berjalan tiap 10 menit). Di dasbor Midtrans, riwayat **HTTP Notification** untuk transaksi itu menunjukkan pengiriman dengan jawaban 200.
4. Pesanan tampil lunas di admin dan (dengan FMS menyala di staging) baris FMS muncul tanpa ada tindakan di browser peserta.
5. Ulangi dengan notifikasi yang tanda tangannya salah (curl ke endpoint dengan `signature_key` acak): harus dijawab 403 dan tidak mengubah pesanan.
6. Administrator mencatat tanggal, order, dan potongan log sebagai bukti sebelum `FMS_ENABLED` dinyalakan di produksi.

Skenario khusus web (tidak ada di kontrak):

1. **Email peserta tidak sah:** pesanan uji beremail tidak sah (mis. 201 karakter) menjadi `Perlu tindakan` dengan `EMAIL_TIDAK_VALID` tanpa pernah memanggil FMS. Super-admin: **Perbaiki email peserta**, lalu **Bangun ulang & kirim**; baris hilang dari daftar setelah terbit. Pastikan admin biasa tidak melihat tombol itu dan mendapat 403 bila memanggil URL-nya langsung.
2. **Program belajar mandiri:** pembayaran terkirim **tanpa** jadwal (D14), dan email tidak menampilkan baris Jadwal. Pada go-live 2027-02-01 (era akrual) ini menjadi `PROGRAM_PERIOD_REQUIRED` (bagian 5).
3. **Void sebelum terkirim:** void pembayaran segera setelah settlement, sebelum menit berikutnya: baris `Diabaikan` (`PEMBAYARAN_DIBATALKAN`), tidak ada invoice.
4. **Peringatan D6:** void, refund, atau pelunasan manual pada pesanan yang sudah `Invoice terbit` memunculkan peringatan "FMS belum diberi tahu: hubungi Finance" di panel, dan tidak mengubah baris FMS.
5. **Email:** nyalakan `FMS_EMAIL_ENABLED=true` di staging, tunggu satu menit, periksa email ke alamat sendiri (lampiran PDF, tampilan ponsel, logo). Ulangi **Kirim ulang email** dan pastikan konfirmasi diminta bila email sudah pernah terkirim. Matikan SMTP sementara dan pastikan email `Mencoba lagi` sementara status FMS tetap `Invoice terbit`.
6. **Celah:** matikan `FMS_ENABLED`, lakukan pembayaran, nyalakan lagi: dalam satu jam `fms:cocokkan-outbox` membuat baris susulan yang terkirim ke FMS dan **tidak diemail**.
7. **Atomik:** webhook ganda dan callback browser untuk pesanan yang sama tetap menghasilkan satu baris `fms_outbox` dan satu invoice.

---

## 5. Peringatan era akrual dan tanggal go-live (2027-02-01)

Berdasarkan pemetaan dampak buku akrual FMS (tahap sebelumnya; dasar angka tahun 2027). Waktu go-live kini **resmi (#104)** (rujukan sisi web 2027-02-01, K-U1, belum bernomor: lihat banner rekonsiliasi); ketetapan teknis jadwal dan pengakuan pendapatan **resmi (#115, #116)**; kebijakan pengakuan per produk tetap keputusan akuntan.

- Buku akrual FMS dimulai **2027-01-01** (`accrualStartDate`). Invoice bertanggal pada atau sesudah itu **wajib punya periode pelaksanaan program** (`scheduleStart`/`scheduleEnd`); tanpa itu FMS menolak `PROGRAM_PERIOD_REQUIRED` (baris `Perlu tindakan`, permanen sampai diperbaiki). Web mengirim jadwal bila program berjadwal sah (D14); program **belajar mandiri** dikirim tanpa jadwal sehingga akan menjadi `PROGRAM_PERIOD_REQUIRED` di era akrual sampai Finance memutuskan kebijakan pengakuan pendapatan per produk (Admin atau Finance Manager FMS menandai produk `WEB-<id>` sebagai "diakui saat terbit", lalu **Proses ulang**). Itu keputusan akuntansi, bukan keputusan kode; **putuskan sebelum go-live** agar tidak membanjiri Pengecualian.
- **Waktu go-live [resmi #104]:** setelah **tutup buku akrual Januari 2027 selesai** dan **PR #6 terpasang di produksi** (paling cepat Februari 2027), tidak bersamaan dengan bulan pertama buku akrual. Akun kas Midtrans dibuat dengan tanggal saldo awal **>= 1 Jan 2027**, di luar pembekuan 23 Des 2026 sampai 5 Jan 2027. Ini **menggantikan** rekomendasi lama di dokumen ini ("go-live >= 2027-01-01 dengan akun dibuat sebelum Desember 2026 ditutup, tanggal saldo awal <= 2026-12-31"). Karena go-live jatuh sesudah buku akrual berjalan, semua invoice web berada di era akrual: **jadwal program wajib** (D14, #115 dan #116).
- *Catatan sisi web (belum bernomor):* bila go-live 2027-02-01 (K-U1) yang dipakai, SETIAP pesanan program self-paced (termasuk program kategori LMS yang dibuat webhook LMS, jadwal "Self-Paced") ditolak `PROGRAM_PERIOD_REQUIRED` sejak hari pertama, kecuali (a) pengalihan e-learning murni ke checkout LMS (W-2 pada nomor sisi web, K-U1) selesai sebelum 1 Februari 2027, atau (b) Finance menandai produk `WEB-<id>` "diakui saat terbit". Program BNSP tetap di web. Keputusan (b) milik Finance dan pemilik, bukan developer. Rujukan K-U3: tutup buku Januari 2027 paling cepat 20 Februari 2027 (belum bernomor; lihat banner).
- Perubahan jadwal oleh web **setelah** invoice terbit tidak diteruskan (fase 2); Finance memakai "Ubah jadwal" di FMS.
- `PROGRAM_PERIOD_INVALID` (jadwal terbalik di web) diperbaiki dengan memperbaiki jadwal program di web lalu **Bangun ulang & kirim** (**Proses ulang** di FMS tidak membantu). `PROGRAM_PERIOD_REQUIRED` untuk program berjadwal diperbaiki dengan cara yang sama; untuk program tanpa jadwal Finance menandai produknya "diakui saat terbit" di FMS lalu menekan **Proses ulang**. `SETTLED_BY_CREDIT_NOTE` berarti invoice pesanan itu sudah punya nota kredit sehingga tidak ada sisa tagihan: Finance Manager membatalkan nota kredit bila keliru lalu **Proses ulang**; bila benar, uang peserta dikembalikan (refund) lalu baris ditandai **ditangani manual**. Ketiganya berhenti di `Perlu tindakan` sampai diperbaiki dan kirim ulang memakai kunci baru.

### Komunikasi ke Finance (kirim sebelum go-live)

Sampaikan secara tertulis: (1) mulai 1 Februari 2027 pembayaran peserta lewat web muncul otomatis di FMS sebagai invoice (DP) atau kwitansi (lunas) dan uangnya di akun "Midtrans (dalam penyelesaian)"; pembayaran web Januari 2027 tetap dicatat manual oleh Finance seperti sekarang dan tidak dikirim otomatis; (2) **di era akrual, laporan resmi adalah akrual**: uang yang masuk dari web **bukan pendapatan** sampai program berjalan (diakui bertahap menurut periode program; sebelum itu tercatat sebagai uang muka/liabilitas), sehingga laba kas dan laba akrual akan berbeda; (3) pelunasan manual, refund, void, dan pembatalan di web **tidak otomatis** sampai FMS, jadi admin web wajib memberi tahu Finance (SOP bagian 8); (4) kotak masuk **Pengecualian integrasi** di FMS harus dibersihkan tiap hari; (5) kontak bila web tidak menjawab: sertakan `X-Request-Id` dari panel.

---

## 6. Teks email peserta: DRAF, perlu persetujuan pemilik (keputusan D3 dan D7)

> **Default yang dipakai, perlu persetujuan.** Teks di bawah ditulis oleh pengembang sebagai draf. Email memuat data keuangan
> peserta, jadi **jangan menyalakan `FMS_EMAIL_ENABLED=true` sebelum pemilik menyetujui (atau mengubah) teks ini.**
> Perubahan teks dilakukan di `resources/views/emails/fms/` (`invoice-peserta`, `kwitansi-peserta`, `teks-peserta`, `partials/`).

| Hal | Default yang dipakai, perlu persetujuan |
|---|---|
| Pengirim | `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` di `.env` (bawaan Laravel) |
| Reply-To | `CONTACT_EMAIL` (`config/contact.php`, bawaan `info@trilogikaedutama.id`) |
| BCC ke Finance | **Tidak ada** |
| Penerima | Alamat email pada pesanan **saat email dikirim** (jadi email yang sudah diperbaiki admin yang dipakai, bukan email lama pada data beku) |
| Kapan dikirim | Otomatis untuk **DP (INVOICE) dan pembayaran penuh (KWITANSI)** (D7), 1 sampai 3 menit setelah invoice tercatat di FMS (cron tiap menit, tanpa pengiriman segera: D9) |
| Pesanan lama / susulan | Baris susulan hasil `fms:cocokkan-outbox` **tidak pernah** diemail otomatis (`status_email = DILEWATI`); admin dapat memakai "Kirim ulang email" |

### Subjek

- Invoice: `Invoice {nomor} - {judul program}` (tanpa nomor: `Invoice pembayaran - {judul program}`)
- Kwitansi: `Kwitansi {nomor} - {judul program}`

Judul program dipotong 70 karakter di subjek.

### Isi templat INVOICE

> **Invoice pembayaran Anda**
>
> Yth. {nama peserta},
>
> Terima kasih telah mendaftar di {nama aplikasi}. Kami telah menerima pembayaran Anda untuk program {judul program}.
>
> Invoice terlampir pada email ini dalam format PDF. Mohon simpan sebagai arsip Anda.
>
> | Rincian | |
> |---|---|
> | Program | {judul program} |
> | Jadwal | {tanggal mulai} sampai {tanggal selesai} (baris ini **hilang** untuk program belajar mandiri/self-paced) |
> | Nomor invoice | {nomor dari FMS} |
> | Jenis pembayaran | Pembayaran DP / Pembayaran Penuh |
> | Nominal pembayaran | Rp {nominal} |
> | Biaya layanan | Rp {biaya layanan} (baris ini dan "Total dibayar" hanya bila biaya layanan > 0) |
> | Total dibayar | Rp {nominal + biaya layanan} |
> | Tanggal pembayaran | {tanggal, jam} WIB |
>
> Bila ada data yang tidak sesuai atau Anda membutuhkan informasi lebih lanjut, silakan hubungi kami melalui:
> Email: {CONTACT_EMAIL} / WhatsApp: {nomor} / Telepon: {nomor}
>
> Salam, {nama aplikasi}

### Isi templat KWITANSI

Sama dengan di atas, dengan perbedaan: judul **Kwitansi pembayaran Anda**; kalimat kedua "Terima kasih. Kami telah menerima pembayaran
Anda untuk program {judul program}."; kalimat ketiga "Kwitansi terlampir pada email ini dalam format PDF. Mohon simpan sebagai bukti
pembayaran Anda."; baris tabel "Nomor kwitansi".

### Sengaja TIDAK ada di teks (agar tidak menjanjikan yang belum tentu benar)

Sisa tagihan, tanggal pelunasan, akses belajar atau LMS, sertifikat, jadwal pengiriman materi, dan tautan masuk. Angka yang tampil
hanya yang sudah tercatat di web (nominal, biaya layanan, tanggal bayar); isi resmi ada pada PDF dari FMS.

### Keamanan templat

Nama peserta dan judul program berasal dari pengguna/admin dan **di-escape**; keduanya ditaruh di blok HTML (bukan teks Markdown),
sehingga nama seperti `[Klik](https://...)` tidak menjadi tautan di email resmi. Dijaga tes `FmsEmailTest`.

### Sebelum menyalakan email

1. Pemilik menyetujui atau merevisi teks di atas (catat tanggal persetujuan di bawah).
2. SPF, DKIM, dan DMARC domain pengirim sudah benar; batas kirim email per jam di hosting diketahui (pertanyaan D15).
3. Uji ke alamat sendiri di staging: buat pembayaran uji, tunggu invoice tercatat, nyalakan `FMS_EMAIL_ENABLED=true`, jalankan
   `php artisan config:clear` (atau `config:cache`), tunggu satu menit, periksa email, lampiran PDF, dan tampilan di ponsel.
4. Pastikan `MAIL_MAILER`, `MAIL_HOST`, dan `MAIL_FROM_ADDRESS` produksi terisi (bawaan `.env.example` adalah contoh).
5. Pastikan `APP_URL` berisi alamat publik situs (https). Email dikirim dari command terjadwal (tanpa permintaan web), jadi alamat logo di
   header email diambil dari `APP_URL`; bila masih `http://localhost`, logo tidak tampil di email peserta.
6. Setelah mengubah `.env`: `php artisan config:cache`.

Persetujuan teks email: **belum** (tanggal: ____ , oleh: ____ ).

---

## 7. UI admin: akses, perilaku, dan keputusan

### Akses per peran (keputusan D2: default yang dipakai, perlu persetujuan)

| Tindakan | admin | super-admin | Catatan |
|---|:--:|:--:|---|
| Melihat kolom FMS, filter, panel, halaman Sinkron FMS, badge | ya | ya | menu di grup **Pembayaran** |
| Kirim ulang (kunci idempotensi baru, data beku yang sama) | ya | ya | hanya bila data pengiriman sudah terbentuk |
| Kirim ulang email | ya | ya | wajib mencentang konfirmasi bila email sudah pernah terkirim |
| Bangun ulang & kirim (data dibangun dari data pesanan terkini) | tidak | ya | untuk baris yang datanya belum lolos (email tidak sah, jadwal, harga) |
| Tandai ditangani manual (alasan wajib, minimal 5 karakter) | tidak | ya | sinkron macet menjadi `DISMISSED`; email macet menjadi `DILEWATI` |
| Perbaiki email peserta (D4) | tidak | ya | hanya mengubah email di pesanan itu; akun alumni/LMS tidak ikut berubah |

Wewenang diperiksa di route, Form Request, dan layanan `FmsPenanganan` (tiga lapis). Tombol yang pasti ditolak tidak ditampilkan.

### Perilaku yang perlu diketahui admin

- **Kolom FMS** di daftar pendaftar: `Menunggu kirim`, `Mencoba lagi`, `Invoice terbit`, `Perlu tindakan`, `Diabaikan`,
  `Ditangani manual`, atau `-` (gratis, manual, atau sebelum go-live). Lencana menaut ke panel di detail pesanan. Filter
  `?fms=perlu_tindakan` (juga `mencoba_lagi`, `menunggu`, `terkirim`) mengikuti pola `?ada_sisa=1`.
- **Perlu tindakan** = sinkron berhenti di `NEEDS_ADMIN`, **atau** invoice sudah terbit tetapi email ke peserta berhenti di
  `NEEDS_ADMIN` (email tidak sah atau SMTP gagal 8 kali). Definisi ini satu untuk filter, halaman daftar, dan badge sidebar.
- **Pemberitahuan (D10, default yang dipakai, perlu persetujuan):** hanya badge sidebar dan filter daftar. Tidak ada email atau
  WhatsApp otomatis ke admin pada fase 1.
- **Peringatan baca-saja (D6, default yang dipakai, perlu persetujuan):** pelunasan manual, refund, void, atau "anggap lunas" pada
  pesanan yang invoicenya sudah terbit **tidak diblokir** dan **tidak diteruskan ke FMS** (fase 1). Panel menampilkan peringatan
  "FMS belum diberi tahu: hubungi Finance". **SOP:** admin yang melakukan tindakan itu memberi tahu Finance agar invoice di FMS disesuaikan.
- **Memperbaiki email yang tidak sah (D4):** (1) super-admin memakai "Perbaiki email peserta"; (2) bila yang macet pengiriman ke FMS
  pilih "Bangun ulang & kirim", bila yang macet email ke peserta pilih "Kirim ulang email". Email lama dan baru tercatat di Log Aktivitas.
- **Jendela sebelum `migrate`:** bila kode baru terpasang tetapi tabel `fms_outbox` belum ada, halaman admin tetap terbuka (kolom, menu,
  dan badge FMS disembunyikan), dan pencatatan pembayaran Midtrans tetap berjalan: kolom id/status transaksi Midtrans di
  `pembayaran_pesanan` hanya ditulis bila sudah ada, dan kegagalan outbox tidak pernah menahan uang. Namun id transaksi dari
  pembayaran yang dicatat selama jendela itu tidak tersimpan di buku (payload FMS tetap utuh karena hook membacanya dari objek
  transaksi), dan `fms:prune` harian gagal sampai tabelnya ada. **Jalankan `migrate` segera sesudah kode terpasang (urutan
  wajib repositori ini: migrate sebelum kode baru aktif), dan selalu sebelum menyalakan fitur.**

### Log Aktivitas (5 event baru)

`fms_kirim_ulang` (Sinkron FMS dikirim ulang), `fms_payload_dibangun_ulang` (Data sinkron FMS dibangun ulang),
`fms_ditandai_selesai` (Sinkron FMS ditandai ditangani manual), `fms_email_dikirim_ulang` (Email invoice FMS dikirim ulang),
`fms_email_peserta_diperbaiki` (Email peserta diperbaiki). Properti memuat uuid pesanan, id event, status sebelumnya, dan alasan
penanganan; **tidak** memuat rahasia, tanda tangan, maupun isi PDF. Objek baris FMS tampil hanya sebagai `FmsOutbox #id`.

---

## 8. Operasional harian

### Status yang akan terlihat

| `status_sinkron` | Arti | Perlu orang? |
|---|---|:--:|
| `PENDING`, `SENDING` | Menunggu atau sedang dikirim (maksimal beberapa menit) | tidak |
| `FAILED_RETRYABLE` | Gangguan sementara (jaringan, FMS sibuk); dicoba lagi otomatis hingga 7 hari | tidak |
| `SENT` | Invoice atau kwitansi sudah tercatat di FMS | tidak |
| `NEEDS_ADMIN` | Ditolak permanen atau data tidak lolos; alasan dan siapa yang memperbaiki tampil di panel | **ya** |
| `IGNORED` | Sengaja tidak dikirim: `BEFORE_GO_LIVE`, atau pembayaran sumber di-void atau di-refund penuh sebelum terkirim | tidak (periksa bila tak terduga) |
| `DISMISSED` | Ditandai ditangani manual oleh super-admin (alasan tercatat) | tidak |

Status email (`status_email`): kosong (belum relevan atau sakelar email mati), `PENDING`, `SENDING`, `SENT`, `FAILED_RETRYABLE`, `NEEDS_ADMIN`, `DILEWATI`.

### SOP admin

1. Pagi hari: buka **Pembayaran > Sinkron FMS** (atau lihat badge sidebar). Kosong = tidak ada yang perlu dilakukan.
2. Per baris, baca **alasan** dan **siapa yang memperbaiki** di panel:
   - **FMS** (mis. `ACCOUNT_NOT_CONFIGURED`, `NUMBERING_NOT_CONFIRMED`, `BOOKS_CLOSED`, `ACCOUNT_OPENING_DATE`, `INVOICE_NUMBER_COLLISION`, `SETTLED_BY_CREDIT_NOTE`, `CLIENT_INACTIVE`, **`TAX_PROFILE_MISMATCH`**): Finance atau Administrator memperbaikinya di FMS lalu menekan **Proses ulang** di Pengecualian integrasi. Web memeriksa tiap 30 menit dan menandai `SENT` sendiri; atau tekan **Kirim ulang**. `TAX_PROFILE_MISMATCH` berarti profil pajak FMS tercentang PKP: Administrator FMS memeriksa Pajak > Ubah profil pajak (lembaga non-PKP, #110); bila lembaga memang PKP, hentikan pengiriman, tangani pesanan manual lalu **Tandai ditangani manual**, dan minta keputusan baru (integrasi belum mendukung PPN).
   - **Web** (mis. `EMAIL_TIDAK_VALID`, `NAMA_TIDAK_VALID`, `DATA_TIDAK_LENGKAP`, `HARGA_TIDAK_VALID`, `PRICE_MISMATCH`, `PROGRAM_PERIOD_INVALID`, `PAYLOAD_RUSAK`): perbaiki datanya (email lewat **Perbaiki email peserta**), lalu **Bangun ulang & kirim** (super-admin). **`FRAUD_STATUS_TIDAK_DIKETAHUI`** (kartu `capture` yang fraud status-nya tidak diketahui, tidak dikirim) dan **`FRAUD_NOT_ACCEPTED`** (FMS menolak `capture` yang bukan `accept`): jangan dicatat manual dulu; periksa transaksinya di dasbor Midtrans. Bila sudah `accept` atau `settlement`, super-admin memilih **Bangun ulang & kirim** (web mengambil status terbaru dari Midtrans). **Proses ulang** di FMS tidak membantu untuk `FRAUD_NOT_ACCEPTED`. Bila Midtrans menolak (`deny`) atau pembayaran batal, Finance menekan **Tandai selesai** di FMS dan super-admin **Tandai ditangani manual** di web (alasan wajib). `PROGRAM_PERIOD_REQUIRED` bisa diperbaiki di web (jadwal program berjadwal, lalu **Bangun ulang & kirim**) atau di FMS (program tanpa jadwal: produk ditandai "diakui saat terbit", lalu **Proses ulang**). Untuk `REGISTRATION_MISMATCH`, `KIND_MISMATCH`, `PAID_AT_IN_FUTURE`, dan `RETRY_HABIS` data yang dikirim sudah benar (tidak perlu dibangun ulang): periksa penyebabnya (data pesanan di web, jam server, atau gangguan FMS yang sudah pulih), lalu **Kirim ulang**; bila data web memang benar dan FMS berbeda pendapat, Finance menanganinya manual.
   - **Manual** (mis. `OVERPAYMENT`, `INVOICE_CANCELLED`, `KIND_NOT_SUPPORTED`, `JENIS_TIDAK_DIDUKUNG`; `PEMBAYARAN_DIBATALKAN` dan `PEMBAYARAN_DIREFUND` pada baris `Diabaikan` hanya informasi): Finance menangani di luar jalur otomatis; setelah itu super-admin **Tandai ditangani manual** dengan alasan.
   - **Teknis** (`RESPONS_TIDAK_DIKENAL`, `KUNCI_TIDAK_VALID`, `ID_TIDAK_VALID`, `EXTERNAL_ID_REUSED`, `VALIDATION` tanpa alasan): kemungkinan bug; laporkan ke pengembang bersama `X-Request-Id` dari panel.
3. Pembayaran yang di-void, di-refund, dilunasi manual, atau "anggap lunas" **sesudah** invoice terbit: **beri tahu Finance** (D6). Web tidak melakukannya otomatis.
4. Peserta mengaku tidak menerima email: periksa panel (status email), pastikan alamat benar (**Perbaiki email peserta** bila salah), lalu **Kirim ulang email**.

### Perintah artisan (untuk pengembang atau teknisi)

| Perintah | Kegunaan |
|---|---|
| `php artisan schedule:list` | Pastikan tugas FMS terjadwal |
| `php artisan fms:kirim-outbox --limit=1` | Kirim satu baris sekarang (tanpa menunggu cron) |
| `php artisan fms:kirim-email --limit=1` | Kirim satu email sekarang |
| `php artisan fms:periksa-status` | Periksa baris yang menunggu Finance sekarang |
| `php artisan fms:cocokkan-outbox --dry-run [--sejak=YYYY-MM-DD]` | Daftarkan pembayaran yang belum punya baris tanpa menulis apa pun (hanya bila fitur menyala); `--sejak` tidak boleh sebelum 2027-02-01 |
| `php artisan fms:prune --dry-run` | Hitung data yang akan dipangkas |

### Peringatan di log aplikasi

`storage/logs/laravel-*.log` menyimpan 14 hari. Pesan FMS tidak pernah memuat rahasia, badan, nama, atau email; hanya uuid pesanan, id buku, status HTTP, `reason`, dan `X-Request-Id`. Pesan yang perlu ditindak: "FMS: konfigurasi belum lengkap" (satu per jam, hanya menyebut NAMA kunci), "FMS: baris outbox gagal ditulis" (hook gagal; uang tetap tercatat dan pencocok akan menutup celahnya), dan peringatan sirkuit terbuka (cek rahasia, jam server, IP allowlist).

---

## 9. Pegangan untuk Finance (ringkas)

Pengecualian integrasi di FMS adalah tempat pembayaran web yang ditolak otomatis. Setelah memperbaiki penyebabnya di FMS (akun penerima, penomoran, buku yang ditutup, dan sebagainya), tekan **Proses ulang**; web mendeteksinya dalam sampai 30 menit. Pembayaran era akrual tidak langsung menjadi pendapatan (bagian 5). Pelunasan, refund, void, dan pembatalan di web belum sampai ke FMS (fase 2): admin web akan memberi tahu, dan Finance menyesuaikannya manual.

---

## 10. Rollback

- **Hentikan email saja:** `FMS_EMAIL_ENABLED=false`, lalu `php artisan config:cache`. Email yang sedang menunggu tidak dikirim; baris tetap aman.
- **Hentikan seluruh integrasi:** `FMS_ENABLED=false`, lalu `php artisan config:cache`. Hook outbox berhenti menulis, command pengirim berhenti,
  UI daftar/sidebar hilang; panel di detail pesanan tetap menampilkan riwayat bagi pesanan yang sudah punya baris. Pembayaran tetap tercatat seperti
  biasa. Saat dinyalakan kembali, `fms:cocokkan-outbox` membuat baris untuk pembayaran yang terjadi selama mati (tanpa email), selama dibayar sesudah `FMS_GO_LIVE_DATE`.
- **Kembalikan kode:** aman. Migrasi bersifat aditif: kode lama mengabaikan tabel dan kolom baru, jadi tidak perlu `migrate:rollback`. Biarkan tabel `fms_outbox` apa adanya (riwayat audit).
- **`migrate:rollback` hanya bila benar-benar perlu:** menghapus `fms_outbox_percobaan` dan `fms_outbox` (seluruh antrean dan riwayat) serta dua kolom transaksi di buku (nilainya hilang). **Backup dulu.** Setelah itu, pembayaran yang belum terkirim hanya dapat dibangun ulang dengan `fms:cocokkan-outbox`, dan id transaksi diambil dari API Midtrans.
- **Invoice yang sudah terbit di FMS tidak ditarik oleh rollback web**; Finance menanganinya di FMS.

---

## 11. Yang sudah diuji dan yang belum, risiko MySQL/MariaDB

**Sudah diuji otomatis (SQLite, API Midtrans dan FMS dipalsukan; suite penuh setelah kontrak v1.2: 4419 lulus, 0 gagal, 2 peringatan lama; sebelumnya 4359 lulus):** lihat `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` bagian 6 untuk daftar berkas dan hasil
verifikasi penuh. Payload web juga diperiksa terhadap skema zod FMS yang sebenarnya (commit kontrak `edc593f9086f53b15ff2cbfb6b6aec64db682004`): delapan skenario lolos, empat kontrol negatif ditolak. Migrasi dijalankan dari nol pada SQLite sementara (`migrate:fresh`: seluruh migrasi repositori termasuk dua migrasi baru lulus), diulang (`migrate` kedua: "Nothing to migrate"), di-rollback dua langkah lalu dimigrasi lagi, dan skemanya diperiksa (enam index dan empat FK `fms_outbox` bernama eksplisit, dua index dan dua FK `fms_outbox_percobaan`, dua kolom nullable di `pembayaran_pesanan`, nol baris).

**Belum diuji (butuh lingkungan nyata):** MySQL/MariaDB sungguhan (versi produksi belum diketahui), pengiriman SMTP sungguhan dan tampilan email di klien email,
FMS staging sungguhan (tanda tangan diverifikasi terhadap vektor emas kontrak, bukan terhadap server), IP allowlist dan IP keluar hosting, cron tiap menit di hosting,
beban (banyak pembayaran bersamaan).

**Risiko dan catatan untuk MySQL/MariaDB:**

1. **Panjang kunci indeks:** `fms_outbox.event_id` unik `varchar(200)` utf8mb4 = 800 byte (kolom `midtrans_order_id` di buku sudah unik `varchar(255)` = 1020 byte). Aman di MySQL >= 5.7.7 dan MariaDB >= 10.2 (batas 3072 byte, format baris DYNAMIC); pada versi lama dengan format COMPACT (batas 767 byte) `migrate` gagal dengan error 1071. Bila itu terjadi, tidak ada data berubah (tabel belum terbentuk); jawab pertanyaan D15 nomor 2 dulu.
2. **Kunci asing:** semua kolom FK bertipe `unsignedBigInteger`, sama dengan `id()` tabel induk (syarat MySQL); nama FK dan index eksplisit dan <= 64 karakter.
3. **Jumlah baris "berubah" vs "cocok":** MySQL/MariaDB melaporkan baris yang BERUBAH, bukan yang cocok (SQLite: yang cocok). Hampir semua `UPDATE` bersyarat (klaim dan pelepasan) mengubah status atau menaikkan hitungan, jadi keduanya sama. Satu pengecualian diketahui: `kirimUlangEmail` pada baris yang sudah `PENDING` dengan nilai yang identik (mis. `email_next_attempt_at` sama persis) tidak mengubah nilai apa pun, sehingga MySQL/MariaDB mengembalikan 0 baris berubah (SQLite menghitungnya berubah) dan `FmsPenanganan` menolaknya dengan pesan "Keadaan baris berubah saat diproses". Dampak produksinya hampir nol (hanya bila tombol ditekan pada baris yang sudah identik di detik yang sama); kodenya belum diubah.
4. **SQL portabel:** tidak ada `SKIP LOCKED`, `->change()`, doctrine, atau fungsi khusus satu mesin; hanya `UPDATE ... WHERE`, `whereNotExists`, `column + 1`, dan `(payload is not null)`. `FOR UPDATE` dipakai pada kirim ulang (InnoDB).
5. **Kolom waktu:** `dateTime` (tanpa zona); seluruh perbandingan dilakukan dalam zona aplikasi `Asia/Jakarta`.
6. **Ukuran baris:** jauh di bawah 65.535 byte (kolom teks besar `payload` bertipe `text`, disimpan di luar baris).
7. **Kolasi:** `event_id` unik pada kolasi utf8mb4 tidak peka huruf besar; isinya selalu `midtrans:<uuid huruf kecil>`, jadi tidak berdampak.
8. **Rollback `fms_outbox` menghapus antrean dan riwayat** (bagian 10).
9. **Tipe kolom induk:** `pesan_programs.id`, `pembayaran_pesanan.id`, dan `users.id` semuanya `id()` (`bigint unsigned`), sama dengan kolom FK baru; tidak ada FK `int` ke `bigint` (yang membuat MySQL menolak dengan errno 150 dan tidak terlihat di SQLite). Tabel induk harus InnoDB (sudah, karena FK buku pembayaran ke `pesan_programs` berjalan di produksi).
10. **Tanpa subquery pada tabel yang sedang diubah:** setiap `UPDATE` dan `DELETE` pemangkas memakai daftar id hasil `pluck` per kelompok 1000 (bukan `WHERE id IN (SELECT ... FROM tabel yang sama)`), jadi tidak terkena error MySQL 1093 atau batasan `LIMIT` dalam subquery. Klaim baris memakai `UPDATE ... WHERE` bersyarat.
11. **Deadlock:** hook menulis `fms_outbox` setelah pesanan dikunci `lockForUpdate` oleh transaksi yang sama, jadi `INSERT` outbox (FK ke `pesan_programs`) tidak menambah penguncian yang bersaing dengan webhook lain untuk pesanan yang sama. Bila MySQL tetap menjatuhkan deadlock (error 1213), hook melempar ulang supaya seluruh transaksi dibatalkan dengan bersih (sama dengan tanpa integrasi: pembayaran dicatat pada pengulangan notifikasi Midtrans, callback, atau cron `payments:sync-pending`); galat lain ditelan di savepoint dan uang tetap tercatat.
12. **Pemeriksaan skema di jalur pembayaran:** `PembayaranService` memeriksa `Schema::hasColumn` untuk dua kolom transaksi sekali per instans (dua `SELECT` ke `information_schema`, hasilnya diingat), supaya kode yang terpasang sebelum `migrate` tidak menggagalkan `INSERT` buku. Hanya membaca; membutuhkan akun database yang boleh membaca `information_schema` (bawaan MySQL/MariaDB). Dengan fitur mati inilah satu-satunya query tambahan di jalur pembayaran (tidak ada query ke `fms_outbox`).

---

## 12. Keputusan pemilik (D1 sampai D15): hanya yang bernomor resmi (#104 sampai #117) yang disetujui; selebihnya default yang dipakai, perlu persetujuan

Semua nilai di bawah adalah **default konservatif yang dipakai pengembang**; belum disetujui pemilik kecuali ditulis **resmi** dengan nomor keputusan di `docs/BUSINESS-DECISIONS.md` (#104 sampai #117, jawaban CEO 21 Des 2026). Butir tanpa nomor tidak boleh dianggap disetujui.

| Id | Keputusan | Default yang dipakai, perlu persetujuan | Status implementasi |
|---|---|---|---|
| D1 | Tanggal go-live web | `FMS_GO_LIVE_DATE` = tanggal yang sama dengan go-live kredensial di FMS, diisi bersamaan **terakhir** setelah semua checklist hijau; sebelum itu hook tidak menulis. **Syarat waktu resmi #104** (setelah tutup buku akrual Januari 2027 selesai dan PR #6 terpasang di produksi; paling cepat Februari 2027; bagian 5) | dikerjakan (konfigurasi dan prosedur bagian 3); **syarat waktu resmi (#104)**, tanggal pastinya belum ditetapkan secara resmi (rujukan sisi web 2027-02-01, K-U1, belum bernomor; lihat banner rekonsiliasi) |
| D2 | Izin tombol | Tabel di bagian 7 | dikerjakan |
| D3 | Templat email | Bagian 6: pengirim `MAIL_FROM_ADDRESS`, Reply-To `CONTACT_EMAIL`, dua templat, tanpa BCC, sakelar `FMS_EMAIL_ENABLED=false` | dikerjakan; email ke peserta dikirim website dengan templat yang disetujui pemilik = **resmi (#114, 3.5)**; **teks templat menunggu persetujuan pemilik (belum ada)** |
| D4 | Perbaiki email yang tidak sah | Aksi super-admin "Perbaiki email peserta" (tercatat di Log Aktivitas) lalu "Bangun ulang & kirim" | dikerjakan; email kosong atau tidak sah tidak dikirim dan ditandai perlu tindakan admin = **resmi (#114, 3.3)**; bentuk aksinya perlu persetujuan |
| D5 | Nama peserta | Lebih dari 150 karakter: lipat spasi lalu potong 150; kurang dari 2 karakter: perlu tindakan admin | dikerjakan pada pembangun payload |
| D6 | Ledger berubah setelah invoice terbit | Tidak diblokir; peringatan baca-saja di panel; SOP memberi tahu Finance | dikerjakan |
| D7 | Email otomatis | Untuk DP (invoice) dan pembayaran penuh (kwitansi) | dikerjakan |
| D8 | Retensi | Riwayat percobaan 90 hari; payload beku dikosongkan setelah 365 hari. Berbeda dari retensi payload LMS 90 hari (K-U2). **Belum diputuskan pemilik**: nilai tidak diubah sebelum pemilik memutuskan disamakan atau tidak | dikerjakan pada `fms:prune` |
| D9 | Latensi | Cukup cron per menit (invoice dan email 1 sampai 3 menit setelah bayar), tanpa pengiriman segera | dikerjakan |
| D10 | Pemberitahuan perlu tindakan | Badge sidebar dan filter daftar saja | dikerjakan |
| D11 | Pembayaran antara go-live FMS dan deploy web | `fms:cocokkan-outbox --dry-run --sejak=YYYY-MM-DD`; baris susulan **tidak** diemail. Dengan K-U1, go-live dan hari menyala sama (2027-02-01), jadi jendela ini kosong; `--sejak` tidak dipakai sebelum 2027-02-01 (bagian 3 butir 9) | dikerjakan pada pencocok |
| D12 | Penamaan dan menu | Tabel `fms_outbox`; item "Sinkron FMS" di grup Pembayaran, terlihat admin dan super-admin | dikerjakan |
| D13 | ID transaksi Midtrans | Disimpan permanen di buku pembayaran (kolom nullable baru); baris lama memakai fallback ke API Midtrans (hanya pencocok dan "Bangun ulang", tidak pernah webhook) | dikerjakan pada pencatatan |
| D14 | Jadwal self-paced | Tanggal jadwal dihilangkan (dikirim tanpa jadwal) | dikerjakan pada pembangun payload dan email; **resmi (#116)**: rentang > 366 hari = tanpa jadwal, jadwal satu sisi = tidak lengkap; akibat di FMS **#115** |
| D15 | Pertanyaan hosting | Daftar di bagian 13; belum dijawab | **perlu dijawab sebelum staging** (rujukan sisi web: uji staging 20 sampai 27 Januari 2027, G-W3, belum bernomor) |

---

## 13. D15: pertanyaan untuk penyedia hosting (belum dijawab)

1. Apakah **IP keluar** server web tetap dan dapat didaftarkan di allowlist IP FMS (shared hosting sering memakai IP keluar berbeda dari IP masuk)?
2. Versi **PHP** dan **MySQL/MariaDB** produksi (kode dijaga kompatibel PHP 8.1 dan SQL portabel; indeks `event_id` 800 byte butuh MySQL >= 5.7.7 atau MariaDB >= 10.2, bagian 11)?
3. Apakah cron dapat berjalan **tiap menit** (bukan 5 atau 15 menit)? Bila tidak, latensi invoice dan email naik sebanding.
4. **Batas email per jam** dan kualitas SMTP (SPF, DKIM, DMARC)?
5. Apakah fungsi `exec`/proses latar belakang diizinkan (untuk `runInBackground` bila tugas terjadwal terasa lambat)?
6. Apakah jam server disinkronkan NTP (FMS menolak selisih jam lebih dari 5 menit)?
7. Berapa `max_execution_time` dan `memory_limit` untuk proses CLI (command mengambil PDF base64 sampai 8 MB ke memori)?
