# Checklist deploy: Integrasi FMS (invoice otomatis dari pembayaran Midtrans)

Instruksi sumber: `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` (PR integrasi #66, sudah di-merge ke `main` commit `aaf04a0`) dan `docs/TUGAS-DEVELOPER-FMS-LANJUTAN.md` (PR lanjutan F-1 sampai F-6, #68). PR #66 dan #68 sudah terpasang di produksi dengan fitur mati pada 24 Des 2026 (`6bf53d9`; lihat `docs/LOG-DEPLOY-PRODUKSI.md`). Langkah deploy PR lanjutan ada di bagian **Deploy FMS lanjutan** (sesudah bagian 3).
Kontrak: `docs/INTEGRASI-WEB-UTAMA.md` **v1.2** di repositori FMS, dibaca pada commit `edc593f9086f53b15ff2cbfb6b6aec64db682004` (khusus panduan uji: §17 termasuk skenario 18a sampai 18e; prasyarat go-live: §11; tugas web: §9 butir 13 dan 14). v1.2 aditif terhadap v1.1: bidang opsional `payment.midtrans.fraudStatus` (keputusan CEO #113) dan dua alasan penolakan baru (`FRAUD_NOT_ACCEPTED`, `TAX_PROFILE_MISMATCH`; katalog 18).
Server: cPanel, MySQL/MariaDB, `QUEUE_CONNECTION=sync`, cron `* * * * * cd ~/public_html && php artisan schedule:run >> /dev/null 2>&1` (wajib tiap menit untuk integrasi ini; `proc_open` boleh mati untuk PHP CLI, lihat bagian Deploy FMS lanjutan).

**Fitur ini MATI secara bawaan** (`FMS_ENABLED=false`, `FMS_EMAIL_ENABLED=false`, `FMS_GO_LIVE_DATE` kosong). Dengan bawaan itu
hook outbox kembali seketika (nol baris `fms_outbox`, nol query di hook), tidak ada kolom, filter, menu, atau badge FMS di daftar
pendaftar dan sidebar dan tidak ada query tambahan di keduanya, dan command pengirim, email, pemeriksa status, dan pencocok tidak
berjalan. Konfigurasi FMS **tidak** masuk daftar rahasia wajib produksi: kredensial kosong berarti fitur mati, bukan situs mati.

Fitur mati **bukan** berarti nol jejak. Yang tetap ada saat mati (terukur dari kode, semuanya disengaja):

1. Pencatatan pembayaran Midtrans menyimpan id dan status transaksi di dua kolom buku dan memeriksa skemanya dengan dua query
   `SELECT` ke `information_schema` (sekali per instans layanan; bagian 11 butir 12).
2. Halaman detail pesanan menjalankan satu query `SELECT` ke `fms_outbox` (`FmsPanel::untuk` membaca baris sebelum memeriksa
   sakelar); panel tampil hanya bila pesanan itu sudah punya baris.
3. `fms:prune` terjadwal harian (02:40 WIB) tetap membaca dan memangkas tabel FMS untuk retensi.
4. Halaman Pembayaran > Sinkron FMS yang dibuka lewat alamat langsung tetap membaca tabel (menunya tersembunyi; halaman
   menerangkan bahwa integrasi dimatikan, di atas daftar baris yang sudah ada).
5. JSON DataTable daftar pendaftar memuat kunci `fms` berisi string kosong.
6. Penjadwal (F-1): setiap command terjadwal yang berhasil menulis satu kunci cache `jadwal:terakhir:{nama}` untuk
   `app:cek-jadwal`. Berlaku untuk semua command terjadwal, bukan hanya FMS.

Keputusan K5 (CEO, 24 Des 2026): jejak di atas **dibiarkan** (opsi (a)). Tidak ada PR yang menyentuh jalur uang (`PembayaranService`) untuk merapikannya, jadi butir 1 tetap berlaku dan pernyataan "fitur mati bukan berarti nol jejak" tetap benar.

Dua hal yang semula menunggu keputusan pemilik sudah diputuskan CEO pada 24 Des 2026 dan ditulis dengan rujukan (usulan K3) atau (usulan K2) di dokumen ini: kebijakan pengakuan produk self-paced
(K3 Opsi A: diterima tanpa kode; bagian 5 dan gerbang go-live bagian 1) dan perlakuan pesanan web antara 1 Jan 2027 dan go-live (K2 Opsi 2 bersyarat, dua jalur; bagian 3 butir 8, 9, dan 11, serta D1 dan D11), keduanya di `docs/USULAN-KEPUTUSAN-WEB-2026-12-23.md`. Keputusan itu menetapkan aturan, bukan tanggal: tanggal go-live tetap diisi pemilik. Keputusan D1 sampai D14 sudah diputuskan pemilik (tabel di
bawah dan bagian 12) dan jawaban hosting D15 sudah masuk (23 Des 2026, bagian 13), kecuali dua butir yang masih terbuka (IP keluar tetap; batas email per jam dan SPF, DKIM, DMARC). Butir yang punya nomor di `docs/BUSINESS-DECISIONS.md` repositori FMS (**#104 sampai #117**, jawaban CEO 21 Des 2026; **#122** dan **#132**, termasuk keputusan 23 Des 2026) ditandai **[resmi #nnn]**; hanya yang bernomor yang boleh disebut resmi. Persetujuan pemilik sisi web pada 22 Des 2026 ditulis "disetujui 22 Des 2026".

> **Riwayat (DICABUT oleh #132, 23 Des 2026):** K-U1, K-U3, tanggal saldo awal akun Midtrans <= 31 Des, dan aturan mundur 28 Jan/1 Mar pernah ditulis di dokumen ini sebagai jawaban pemilik sisi web (belum bernomor). Semuanya **DICABUT** dan tidak berlaku. Yang berlaku: go-live mengikuti syarat #104, #122, dan #132 (bagian 3 langkah D dan bagian 5), bukan tanggal.

## Status keputusan pemilik per 24 Des 2026

| Keputusan | Status | Catatan |
|---|---|---|
| D1 Tanggal go-live web | **Syarat, bukan tanggal** (#104, #122, #132) | Go-live web mengikuti FMS #104, #122, dan #132: setelah tutup buku akrual Januari 2027 selesai dan PR #6 FMS terpasang di produksi, dan hanya bila syarat #105 (bukti webhook di staging), #107, dan #113 terpenuhi. Syarat, bukan tanggal. `FMS_GO_LIVE_DATE` diisi pemilik bersamaan dengan go-live kredensial di FMS, paling akhir. Perkiraan awal Maret 2027 hanya perkiraan, bukan janji. Perlakuan pesanan web antara 1 Jan 2027 dan tanggal go-live: diputuskan CEO 24 Des 2026 (usulan K2 Opsi 2 bersyarat; dua jalur di bagian 3 butir 9); tanggalnya tetap diisi pemilik dan tidak ditulis di dokumen ini |
| D2, D4, D5, D6, D9 sampai D14 | **Disetujui** (22 Des 2026) | Default PR #66 disetujui apa adanya (izin tombol, perbaikan email, nama peserta, perubahan buku setelah invoice terbit tidak diblokir, latensi per menit, pemberitahuan lewat badge dan filter, pencocokan celah, penamaan dan menu, id transaksi Midtrans, jadwal self-paced); D4 (sebagian) dan D14 juga bernomor resmi: #114 butir 3.3 (email kosong atau tidak sah tidak dikirim dan ditandai perlu tindakan admin) dan #116 (rentang program > 366 hari = tanpa jadwal, jadwal satu sisi = tidak lengkap) |
| D3 Teks email dan D7 Email otomatis | **Disetujui** (22 Des 2026), dengan tambahan F-3 | Invoice DP memuat sisa pembayaran, batas pelunasan, dan tombol WhatsApp; kwitansi memuat langkah berikutnya (LMS atau WhatsApp); tanpa promosi atau diskon (bagian 6). Dinyalakan sejak go-live (syarat #132), tetapi `FMS_EMAIL_ENABLED` **tetap `false` sampai uji staging lulus** (G-W3 dan UAT #140). Email ke peserta dikirim website dengan templat yang disetujui = resmi (#114, butir 3.5) |
| D8 Retensi payload | **Diputuskan 90 hari** (22 Des 2026) | 90 hari **sejak dibuat** (`created_at`) pada baris berstatus akhir (`SENT`, `DISMISSED`, `IGNORED`), turun dari 365 hari di PR #66; sama dengan LMS (K-U2). Riwayat percobaan 90 hari sejak dicatat. Baris belum selesai tidak pernah dipangkas. Pemilik memilih "sejak dibuat" (usulan K4a (a), diputuskan CEO 24 Des 2026), bukan "setelah status akhir" (yang menahan data pribadi lebih lama). `.env` hasil salinan `.env.example` lama berisi 365 dan harus diubah (bagian Deploy FMS lanjutan butir 4) |
| R-3 Email peserta di Log Aktivitas | **Disamarkan** (22 Des 2026) | `b***@domain`, bagian 7 |
| R-8 Eskalasi galat program | **Wajib sebelum go-live** (22 Des 2026) | Dikerjakan di F-2: alasan `GALAT_PROGRAM` setelah 3 galat berturut-turut pada satu baris, bagian 8 |
| D15 Jawaban hosting | **Terjawab** (23 Des 2026) | MariaDB 10.11.20 dengan `innodb_default_row_format` = dynamic (syarat indeks `event_id` terpenuhi), PHP CLI 8.2.37, `proc_open` CLI mati, `memory_limit` 256M dan `max_execution_time` CLI 0, jam server sinkron. Dua butir hosting masih terbuka (bagian 13; `docs/LOG-DEPLOY-PRODUKSI.md`): konfirmasi ke hosting bahwa IP keluar `103.247.8.79` tetap, serta batas email per jam dan kualitas SMTP (SPF, DKIM, DMARC), yang belum tercatat di log deploy dan wajib sebelum email dinyalakan |
| Di luar cakupan | Ditunda pemilik | Pelunasan online lewat Midtrans, FMS fase 2 (pelunasan manual, refund, void), dan pengalihan e-learning (W-2; program self-paced ditangani Finance dengan menandai produk `WEB-<id>` "diakui saat terbit", bagian 5) |
| Pesanan web 1 Jan 2027 sampai tanggal go-live | **Diputuskan CEO 24 Des 2026: K2 Opsi 2 bersyarat** (usulan K2) | Dua jalur (bagian 3 butir 9): (a) semua syarat K2 terkonfirmasi tertulis oleh tim FMS: otomatis untuk bulan yang belum ditutup; (b) ada syarat yang belum terkonfirmasi pada hari integrasi dinyalakan: manual oleh Finance. Tanggal web dan tanggal kredensial FMS wajib sama pada kedua jalur. Tidak ada tanggal atau nilai `--sejak` yang ditulis di dokumen ini; pemilik mengisinya saat go-live |
| Program tanpa jadwal (self-paced) | **Diputuskan CEO 24 Des 2026: K3 Opsi A** (usulan K3) | Diterima tanpa kode: pesanan pertama tiap program tanpa jadwal tertahan di Pengecualian FMS sampai Finance menandai produk `WEB-<id>` "diakui saat terbit" lalu menekan "Proses ulang" (bagian 5). Daftar program dari kueri K3 diserahkan ke Finance sebelum go-live (gerbang go-live bagian 1) |
| K4a, K4b, K5, dan Lampiran | **Diputuskan CEO 24 Des 2026** (usulan K4a, K4b, K5, dan Lampiran) | K4a (a): payload dikosongkan 90 hari sejak baris dibuat (bagian 8, Retensi). K4b (a): galat fatal di mode dalam-proses dipulihkan manual dengan `php artisan schedule:clear-cache` (bagian Deploy FMS lanjutan, "Catatan `proc_open`"). K5 (a): jejak saat fitur mati dibiarkan; tidak ada PR yang menyentuh jalur uang untuk ini. Lampiran: nilai bawaan yang sudah dipakai diterima semua. Semuanya disahkan tanpa perubahan perilaku |
| Kartu `capture` dengan fraud status `challenge` atau `deny` | **Diputuskan CEO 24 Des 2026: K6 Opsi 2** (usulan K6) | Ditahan di web, sesuai kontrak §7: `NEEDS_ADMIN` dengan alasan lokal `FRAUD_BELUM_ACCEPT`, tanpa payload, nol permintaan ke FMS. Dikerjakan di PR #67; jalur uang tidak berubah (bagian 7 butir 1 dan SOP butir 9) |

Rincian per keputusan ada di bagian 12.

---

## 0. Ringkasan: apa yang ditambahkan

| Area | Isi |
|---|---|
| Buku pembayaran | Dua kolom nullable baru di `pembayaran_pesanan`: `midtrans_transaction_id` dan `midtrans_transaction_status` (D13). Diisi hanya untuk pembayaran Midtrans baru, dan hanya bila kolomnya sudah ada. |
| Outbox | Tabel baru `fms_outbox` (satu baris per pembayaran Midtrans yang dilaporkan, payload JSON beku) dan `fms_outbox_percobaan` (riwayat panggilan, tanpa data pribadi). Satu `INSERT` di transaksi yang SAMA dengan baris buku (`PembayaranService::catatDariMidtrans`); hook outbox tidak melakukan HTTP atau email di jalur webhook/callback (pemanggilan API Midtrans oleh `sync()` jalur uang lama tidak berubah); kegagalan hook tidak pernah menahan uang. |
| Pengirim | `fms:kirim-outbox` tiap menit: POST bertanda tangan HMAC ke FMS, kunci idempotensi `wp:midtrans:<uuid>` yang stabil, backoff 1 mnt, 5 mnt, 15 mnt, 1 jam, lalu 6 jam, sakelar sirkuit agar IP tidak terkunci FMS. |
| Galat program (R-8, F-2) | Galat tak terduga pada **satu** baris tidak lagi menghentikan putaran: putaran lanjut ke baris berikutnya. Setelah 3 galat berturut-turut pada baris yang sama, baris menjadi `NEEDS_ADMIN` dengan alasan `GALAT_PROGRAM` (masuk "Perlu tindakan", badge sidebar, dan filter). Berlaku untuk pengirim sinkron, pengirim email, dan pemeriksa status (bagian 8). Tanpa migrasi. |
| Jadwal cron (F-1) | Semua command terjadwal didaftarkan lewat `Kernel::jadwalkan()`. Bila `proc_open` mati untuk PHP CLI (cPanel), command dijalankan di dalam proses `schedule:run` lewat `Artisan::call`. `php artisan app:cek-jadwal` menampilkan mode dan waktu terakhir tiap command berhasil (bagian Deploy FMS lanjutan). |
| Pemeriksa dan perawatan | `fms:periksa-status` (30 menit; baris menunggu Finance otomatis `SENT` setelah "Proses ulang"), `fms:cocokkan-outbox` (tiap jam; menutup celah), `fms:prune` (harian; retensi data pribadi: riwayat percobaan 90 hari sejak dicatat, payload 90 hari sejak dibuat pada baris status akhir, D8). |
| Email peserta | Mailable `App\Mail\InvoicePesertaMail` (view HTML Blade dengan tata letak sendiri `resources/views/emails/fms/layout`, bukan komponen Markdown; logo di header dan footer) dengan dua templat: **INVOICE** (umumnya DP; memuat sisa pembayaran, batas pelunasan, dan tombol WhatsApp bila pesanan masih punya sisa) dan **KWITANSI** (umumnya lunas; memuat "Langkah berikutnya"). Templat dipilih menurut `documentType` pada PDF dari FMS, bukan menurut jenis pembayaran di web. Teks "Pendaftaran Anda terkonfirmasi" disetujui pemilik 31 Des 2026 (bagian 6). |
| Lampiran | PDF **diambil ulang dari FMS saat email dikirim** (selalu versi terkini), diverifikasi (base64 ketat, sha256, awalan `%PDF`, maksimal 8 MB), dilampirkan dari memori. **PDF tidak disimpan** di database maupun disk; yang tercatat hanya nomor dokumen, jenis, ukuran, dan sha256 di riwayat percobaan. |
| Command email | `fms:kirim-email` tiap menit (`withoutOverlapping`), batas `FMS_EMAIL_BATCH` (10) per putaran dan `FMS_ANGGARAN_DETIK` (40 dtk). Hanya berjalan bila `FMS_ENABLED` **dan** `FMS_EMAIL_ENABLED` menyala. |
| Pencegah email ganda | Klaim atomik (`UPDATE` bersyarat, tanpa `SKIP LOCKED`) dan `email_sent_at`. Sifatnya **at-least-once**: bila proses mati tepat setelah SMTP menerima email dan sebelum `email_sent_at` tertulis, email dikirim sekali lagi (celah ini diterima dan dicatat di docblock `FmsPengirimEmail`). |
| Kegagalan email | Backoff sendiri (1 mnt, 5 mnt, 15 mnt, 1 jam, lalu 6 jam) maksimal 8 percobaan, lalu `status_email = NEEDS_ADMIN`. Galat program tak terduga memakai batas 3 berturut-turut (bagian 8). **Tidak pernah menyentuh `status_sinkron`**: invoice di FMS tidak ikut gagal karena email peserta bermasalah. |
| UI admin | Kolom lencana **FMS** dan filter `?fms=` di daftar pendaftar PBK dan webinar; panel **Sinkron FMS** di detail pesanan; halaman **Pembayaran > Sinkron FMS** (perlu tindakan); badge jumlah di sidebar. |
| Tindakan admin | Kirim ulang, Kirim ulang email, Bangun ulang & kirim, Tandai ditangani manual (dengan peringatan "tidak bisa dibatalkan"), Perbaiki email peserta; semuanya tercatat di Log Aktivitas dengan 5 event baru berlabel Indonesia. Alamat email peserta di Log Aktivitas **tersamar** (`b***@domain`, bagian 7). |
| Kontrak v1.2 (21 Des 2026) | Payload membawa `payment.midtrans.fraudStatus` (nilai `fraud_status` Midtrans apa adanya; **tanpa kolom baru di buku**, dibaca dari objek transaksi). `capture` yang fraud status-nya tidak diketahui **tidak dikirim dan tidak ditebak**: `Perlu tindakan` dengan alasan lokal `FRAUD_STATUS_TIDAK_DIKETAHUI`, dipulihkan **Bangun ulang & kirim** lewat Midtrans. `capture` dengan fraud status `challenge` atau `deny` juga **ditahan** (keputusan CEO K6, 24 Des 2026; sesuai kontrak §7): `Perlu tindakan` dengan alasan lokal `FRAUD_BELUM_ACCEPT`, tanpa payload dan tanpa permintaan ke FMS (bagian 7 dan SOP butir 9). Dua alasan FMS baru: `FRAUD_NOT_ACCEPTED` (kini jaring pengaman: web tidak lagi mengirim `capture` yang bukan `accept`) dan `TAX_PROFILE_MISMATCH` (keduanya permanen, tanpa coba lagi otomatis). Tidak ada migrasi baru. |

Yang **tidak** berubah: arti kolom pesanan, status pembayaran (tetap hanya lewat `MidtransPaymentService`/`PembayaranService`), perilaku webhook,
callback, dan sinkron Midtrans, checkout publik, pesanan gratis dan manual (tidak pernah dilaporkan). PR lanjutan tidak menyentuh
`PembayaranService` maupun alur Enroll dan tidak menambah migrasi. Tes lama tetap berjalan; asersi tiga berkas tes lama disesuaikan
dengan keputusan 22 Des 2026 (bagian 11).

**Belum dibangun (fase 2 dan 3):** pelunasan, refund, void, dan pembatalan tidak diteruskan ke FMS; rekonsiliasi pencairan Midtrans belum ada.
Lihat bagian 8 (SOP) dan bagian 11.

---

## 1. Prasyarat sisi FMS (dikerjakan tim FMS dan Finance SEBELUM go-live)

Rujukan: kontrak §11. Centang semua sebelum `FMS_ENABLED=true` di web. Beberapa butir **tidak dapat diperbaiki setelah invoice pertama terbit**.

### Gerbang go-live (syarat, bukan tanggal; #104, #122, #132)

Go-live web hanya boleh dijadwalkan bila SEMUA gerbang berikut terpenuhi. Rincian tiap gerbang ada di daftar bagian 1 dan 2 di bawah; urutan di sini bukan urutan kerja.

- [ ] **Tutup buku akrual Januari 2027 selesai dan PR #6 FMS terpasang di produksi** (#104, #122, #132). Perkiraan awal Maret 2027 hanya perkiraan, bukan janji.
- [ ] **PR #7 FMS sudah di-merge dan di-deploy ke produksi lebih dulu**, dan **UAT integrasi web di staging FMS lulus** (#140).
- [ ] **Bukti webhook server Midtrans di staging**, disaksikan Administrator (#105; prosedur di bagian 4).
- [ ] **Profil pajak FMS non-PKP** (#110) dan **saklar status PKP** (#129) diperiksa.
- [ ] **Akun penampung "Midtrans (dalam penyelesaian)" ada** (#108), dengan tanggal saldo awal >= 1 Jan 2027 (#104).
- [ ] **Pencocokan settlement Midtrans harian berjalan dan penanggungnya ditunjuk** (#113: Alfina Nur Atika, cadangan Elva Aditya), **tinjauan mingguan** oleh Finance Manager berjalan, dan **kotak Pengecualian integrasi bersih** (#107).
- [ ] **Kredensial HMAC web dibuat di FMS** (scope `participant-payments:write`; scope baca untuk pemeriksa status dan PDF, lihat butir "Kredensial dibuat" di bawah), dan **akun penerima = akun penampung** di atas.
- [ ] **Lima syarat K2 dikonfirmasi tertulis oleh tim FMS (atau diputuskan jalur manual).** Keputusan CEO 24 Des 2026 (usulan K2 Opsi 2 bersyarat). Kelima hal itu ada di `docs/USULAN-KEPUTUSAN-WEB-2026-12-23.md`, bagian K2 (ii): (1) tanggal go-live kredensial HMAC web di FMS dan kesamaannya dengan `FMS_GO_LIVE_DATE`; (2) `BEFORE_GO_LIVE` di FMS diukur dari tanggal **bayar**; (3) perlakuan pesanan yang didaftarkan di bulan tertutup tetapi dibayar di bulan terbuka; (4) FMS menerima pembayaran bertanggal mundur ke bulan yang belum ditutup, dan tanggal saldo awal akun penampung tidak lebih lambat daripada pembayaran paling awal yang akan dikirim; (5) perlakuan laporan settlement harian (#113) terhadap transaksi sebelum tanggal go-live. Bila ada yang belum terkonfirmasi pada hari integrasi dinyalakan, berlaku jalur manual (bagian 3 butir 9 (b)). Repositori ini tidak memuat konfirmasinya; kelimanya tetap tidak terverifikasi dari sisi web.
- [ ] **Daftar program tanpa jadwal (kueri K3) diserahkan ke Finance sebelum go-live.** Keputusan CEO 24 Des 2026 (usulan K3 Opsi A: diterima tanpa kode). Kueri Q-K3 ada di `docs/USULAN-KEPUTUSAN-WEB-2026-12-23.md` (hanya `SELECT`, tanpa data pribadi peserta; dijalankan Administrator atau hosting di produksi dan dijalankan ulang menjelang go-live).

Catatan K3 (**rekomendasi developer** di usulan K3, bukan syarat keputusan CEO dan bukan butir gerbang di atas): sebaiknya Finance juga menunjuk siapa yang menandai produk `WEB-<id>` "diakui saat terbit"; pesanan pertama tiap program tanpa jadwal tetap tertahan di Pengecualian FMS sampai produknya ditandai (bagian 5).

Perlakuan pesanan web antara 1 Jan 2027 dan tanggal go-live (otomatis atau manual) **sudah diputuskan CEO pada 24 Des 2026** (usulan K2 Opsi 2 bersyarat; dua jalur di bagian 3 butir 9). Keputusan itu menetapkan aturan, **bukan tanggal**: developer tidak menuliskan tanggal go-live maupun nilai `--sejak` yang bernilai di dokumen ini, dan tanggalnya diisi pemilik saat go-live.

### Daftar rinci sisi FMS dan Finance

- [ ] **Server FMS:** `INTEGRATION_MASTER_KEY` terpasang; `TRUST_PROXY` benar bila FMS di belakang proxy (IP allowlist membaca IP klien dari proxy; salah = `FORBIDDEN_IP` atau semua permintaan dianggap satu IP); jam server FMS akurat (NTP).
- [ ] **Akun penerima Midtrans [resmi #108, #104]:** akun bagan akun aset "Midtrans (dalam penyelesaian)" (tidak dapat dipilih pada pencatatan kas manual), lalu akun kas/bank dengan **saldo awal 0** dan **tanggal saldo awal SEBELUM tanggal go-live** (ketat; bukan di periode yang sudah ditutup). Menurut #104 tanggal saldo awal akun **>= 1 Jan 2027**, di luar pembekuan 23 Des 2026 sampai 5 Jan 2027. Menurut #108 pembayaran web **wajib** masuk akun penampung ini (FMS menolak rekening bank biasa sebagai akun penerima; penolakan itu paket R7-C4 di sisi FMS); pencairan ke BCA dicatat Finance sebagai Transfer. Pada jalur K2 (a) "tanggal go-live" di butir ini adalah hari pertama bulan terbuka paling awal (bagian 3 butir 9), jadi tanggal saldo awal diperiksa terhadap tanggal itu; ini bagian dari konfirmasi syarat K2 butir (4) di gerbang go-live.
- [ ] **Profil pajak FMS non-PKP [resmi #110] dan saklar status PKP [#129]:** Pajak > Ubah profil pajak, kotak "Perusahaan adalah Pengusaha Kena Pajak (PKP)" **tidak dicentang**; saklar status PKP (#129) diperiksa bersamaan. Bila dicentang, setiap pesanan web baru ditolak `TAX_PROFILE_MISMATCH` dan menumpuk di Pengecualian FMS (pengaturan ini tidak tampil di checklist kesiapan FMS; periksa manual).
- [ ] **Pencocokan harian pembayaran web dengan laporan settlement Midtrans berjalan [resmi #113, #107]:** pelaksana Alfina Nur Atika, cadangan Elva Aditya (#117). **Prasyarat go-live; belum ada di FMS pada kontrak v1.2** (paket R7-C2). Tanpa ini integrasi tidak go-live.
- [ ] **Syarat #107 lainnya:** Finance Manager meninjau daftar invoice otomatis **mingguan**, dan kotak **Pengecualian integrasi bersih** sebelum tutup buku; peninjau harian kotak Pengecualian: Alfina Nur Atika, cadangan Elva Aditya (#117). Bila salah satu syarat belum berjalan, integrasi tidak go-live.
- [ ] **Waktu go-live [resmi #104, #122, #132]:** tutup buku akrual **Januari 2027 selesai** dan **PR #6 FMS terpasang di produksi**; syarat, bukan tanggal (perkiraan awal Maret 2027, bukan janji). Sebelum itu `FMS_ENABLED=false` dan `FMS_GO_LIVE_DATE` kosong.
- [ ] **PR #7 FMS di-merge dan di-deploy ke produksi lebih dulu; UAT integrasi web di staging FMS lulus [#140].** Uji end-to-end memakai bagian 4.
- [ ] **Penomoran invoice dikonfirmasi** oleh Administrator (kalau tidak, setiap event ditolak `NUMBERING_NOT_CONFIRMED`).
- [ ] **Logo, cap, dan tanda tangan tersimpan SEBELUM invoice otomatis pertama** (Pengaturan > Perusahaan & dokumen). Gambar dan teks ini diambil sebagai **snapshot saat invoice terbit** dan invoice yang sudah terbit **tidak dapat diperbaiki**: invoice otomatis pertama tanpa cap atau tanda tangan akan selamanya tanpa keduanya. Periksa PDF contoh dulu. Pastikan juga rekening bank default yang aktif sudah benar (tercetak di blok "Transfer Via").
- [ ] **Kredensial dibuat** (Pengaturan > Integrasi): scope `participant-payments:write` **dan** `participant-payments:read`, **IP allowlist = IP keluar server web** (bagian 2, butir IP), akun penerima = akun Midtrans di atas, **tanggal go-live** (sama dengan `FMS_GO_LIVE_DATE` menurut jalur K2 yang berlaku, bagian 3 butir 9). Salin **Key ID** (`fmsk_` + 20 heksa) dan **Rahasia** (tampil sekali; simpan di pengelola rahasia, jangan di chat atau repositori).
- [ ] **Buku belum ditutup** untuk tanggal go-live dan sesudahnya. Buku bulan go-live tidak ditutup sebelum kotak masuk Pengecualian bersih (#107).
- [ ] **Finance dan Administrator tahu menangani Pengecualian integrasi** ("Proses ulang") dan sudah membaca bagian 9.

---

## 2. Prasyarat sisi web

- [ ] **Backup database** sebelum `migrate`. Akun database aplikasi punya hak `CREATE`, `ALTER`, `REFERENCES` (tabel baru dan kunci asing ke `pesan_programs`, `pembayaran_pesanan`, `users`).
- [ ] **Versi PHP >= 8.1** dan versi MySQL/MariaDB diketahui: PHP CLI 8.2.37 dan MariaDB 10.11.20 (D15 terjawab 23 Des 2026, bagian 13); versi PHP untuk web (bukan CLI) belum dicatat. Tidak ada paket Composer baru.
- [ ] **Cron `schedule:run` tiap menit** benar-benar berjalan (bukan 5 atau 15 menit); bila tidak, invoice dan email terlambat sebanding. Cron yang berjalan tetapi `proc_open` mati untuk PHP CLI tidak menjalankan satu command pun sebelum F-1; sesudah F-1 command berjalan di dalam proses. Buktikan dengan `php artisan app:cek-jadwal` (bagian Deploy FMS lanjutan butir 3), jangan menganggap "cron ada" sama dengan "cron bekerja".
- [ ] **IP keluar server web** diketahui dan tetap (shared hosting sering memakai IP keluar yang berbeda dari IP masuk). Cara memastikan: dari server, `curl -s https://api.ipify.org` atau tanyakan hosting. Daftarkan IP ini di allowlist kredensial FMS. Bila di belakang Cloudflare atau proxy, `TRUSTED_PROXIES` mengatur IP pengunjung, **bukan** IP keluar.
- [ ] **Jam server web sinkron NTP** (FMS menolak selisih jam lebih dari 5 menit dan `paidAt` lebih dari 5 menit di depan).
- [ ] **`APP_URL`** berisi alamat publik situs (https), karena logo di email diambil dari sana.
- [ ] **SMTP produksi** benar (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_FROM_ADDRESS`), SPF, DKIM, dan DMARC domain pengirim beres. `MAIL_MAILER` produksi **bukan `log`**: mailer `log` menulis seluruh email, termasuk alamat tujuan dan lampiran PDF, ke `laravel.log` (batas di luar kode FMS yang tidak bisa dijaga tes; `.env.example` sudah `smtp`).
- [ ] **Isi email terisi di produksi** (bagian 6): `CONTACT_WHATSAPP` (tombol "Lunasi via WhatsApp" dan tautan WhatsApp admin), `LMS_LOGIN_URL` atau `LMS_API_URL` (baris "Akses kelas online Anda di ..." pada kwitansi program LMS), dan `FMS_EMAIL_PELUNASAN_HARI` (bawaan **1** = H-1 sejak keputusan CEO 1 Jan 2027; baris lama `=7` di `.env` produksi harus diubah menjadi 1 atau dihapus). Bila kosong, bagian terkait hilang dan email tetap terkirim.
- [ ] **Teks email disetujui pemilik** (bagian 6): sudah disetujui 22 Des 2026 dengan tambahan F-3. `FMS_EMAIL_ENABLED` tetap `false` sampai uji staging lulus.
- [ ] **Jawaban pertanyaan hosting D15** (bagian 13): sudah masuk 23 Des 2026, dengan dua butir masih terbuka: konfirmasi ke hosting bahwa IP keluar tetap (butir 1), serta batas email per jam dan SPF, DKIM, DMARC (butir 4; wajib sebelum email dinyalakan).
- [ ] **Bukti webhook server Midtrans di staging [resmi #105]**, disaksikan Administrator (Alfina Nur Atika), sebelum go-live: prosedurnya di bagian 4 ("Bukti webhook server"; baca prasyarat `LOG_LEVEL` di sana lebih dulu, karena baris log buktinya tidak tercatat pada `LOG_LEVEL=warning`). Hasil periksa kode apa adanya: web **sudah memakai webhook server** (`POST /api/payments/midtrans/notification`, signature `signature_key` diperiksa, status diambil ulang dari API Midtrans), tetapi **belum ada bukti staging** dan dari kode tidak dapat diketahui apakah Notification URL di dasbor Midtrans sudah benar.
- [ ] **Penanggung jawab sisi website [resmi #106]:** CEO (perbaikan, uji bersama, bukti #105).

---

## 3. Urutan deploy dan go-live (langkah demi langkah)

### A-0. Pra-deploy kode dengan fitur mati: hosting, `.env`, dan cron (dikerjakan SEBELUM langkah A.1)

Berlaku sebagai prosedur baku untuk setiap deploy ke lingkungan baru (hosting pengganti, staging, pemulihan dari cadangan) dan untuk deploy berikutnya di produksi. Produksi sudah melewati deploy ini sekali: PR #66 dan #68 dipasang 24 Des 2026 sekitar 05:30 WIB (`6bf53d9`, fitur mati). Keadaan nyatanya dibaca dari `docs/LOG-DEPLOY-PRODUKSI.md`, bukan dari asumsi bahwa deploy itu belum terjadi (rencana perbaikan 23 Des 2026 ditulis sebelum deploy 24 Des); karena itu tiap butir di bawah memuat prosedur baku **dan** langkah "verifikasi sesudah kejadian" untuk deploy 24 Des. Butir yang tidak tercatat di log deploy ditandai **belum terverifikasi di produksi** atau **tidak tercatat di log**, dan tidak ditulis seolah-olah sudah aman.

**Koreksi versi PHP.** PHP CLI produksi menurut pemeriksaan D15 (23 Des 2026) adalah **8.2.37**. Baris cron memakai biner `/usr/local/bin/ea-php82`, tetapi log deploy tidak menyatakan bahwa itu biner yang sama dengan yang diukur D15, jadi kesamaannya belum terverifikasi (lihat A-0.4; cocokkan dengan `/usr/local/bin/ea-php82 -v`). Versi PHP yang melayani **web** (bukan CLI) belum dicatat. "PHP 8.1" di dokumen ini hanya batas minimal kompatibilitas kode (bagian 2 dan 11), bukan versi produksi.

#### A-0.1 Pemeriksaan hosting (D15) sebelum `migrate`

**Mengapa.** Migrasi `2026_12_20_100100_create_fms_outbox_tables` membuat indeks unik `fms_outbox.event_id` (`varchar(200)`, utf8mb4 = 800 byte). Batas panjang kunci indeks 3072 byte hanya berlaku pada format baris **DYNAMIC** (MySQL >= 5.7.7, MariaDB >= 10.2). Pada **COMPACT** batasnya 767 byte dan `migrate` gagal dengan galat 1709 ("Index column size too large") atau 1071 ("Specified key was too long"), terbukti di PR #66. Reproduksi ulang 24 Des 2026 di MariaDB 10.11.14 lokal: dengan `innodb_default_row_format` = `compact`, `CREATE TABLE` berindeks unik `varchar(200)` utf8mb4 menjawab `ERROR 1709`; dengan `dynamic` berhasil. Bila gagal tidak ada data yang berubah (tabel belum terbentuk), tetapi deploy berhenti di tengah, jadi periksa **sebelum** `migrate`.

**Kueri pemeriksaan (hanya baca; jalankan di phpMyAdmin atau klien `mysql` dengan akun aplikasi; tidak mengubah apa pun):**

```sql
SELECT VERSION() AS versi_server;

SHOW VARIABLES LIKE 'innodb_default_row_format';

SELECT TABLE_NAME, ENGINE, ROW_FORMAT, TABLE_ROWS
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('fms_outbox', 'fms_outbox_percobaan', 'pesan_programs', 'pembayaran_pesanan', 'users', 'activity_log')
ORDER BY TABLE_NAME;
```

| Hasil | Lulus bila | Bila tidak lulus |
|---|---|---|
| `versi_server` | MySQL >= 5.7.7, atau MariaDB >= 10.2 (contoh produksi: MariaDB 10.11.20) | Jangan `migrate`; minta hosting menaikkan versi |
| `innodb_default_row_format` | `dynamic` (baris kosong berarti server lama tanpa variabel itu: anggap tidak lulus sampai dibuktikan lain) | Jangan `migrate`; tanyakan hosting (jangan mengubah format tabel lama sendiri) |
| `ENGINE` tabel induk | `pesan_programs`, `pembayaran_pesanan`, dan `users` berstatus `InnoDB` (kunci asing migrasi) | Jangan `migrate`; laporkan |
| `ROW_FORMAT` tabel lama | Informasi saja, dicatat. Hanya tabel baru `fms_outbox` dan `fms_outbox_percobaan` yang membuat indeks 800 byte, dan format tabel baru ditentukan variabel di atas | Catat |
| `ROW_FORMAT` `fms_outbox` dan `fms_outbox_percobaan` (kueri ketiga, **sesudah** `migrate`) | `Dynamic` | Laporkan ke developer |

Administrator mencatat hasilnya di entri deploy `docs/LOG-DEPLOY-PRODUKSI.md`. Kueri ini divalidasi pada MariaDB 10.11.14 lokal (DB sementara, sudah dihapus) setelah `php artisan migrate`, juga dengan `sql_mode` ketat (`ONLY_FULL_GROUP_BY`, `STRICT_ALL_TABLES`).

**Keadaan produksi (log deploy).** Sudah tercatat: PHP CLI 8.2.37, MariaDB **10.11.20**, `innodb_default_row_format` = **dynamic** (pemeriksaan 23 Des 2026), dan migrasi `create_fms_outbox_tables` berhasil (62 ms) pada deploy 24 Des. **Tidak tercatat di log:** hasil kueri `ROW_FORMAT` untuk `fms_outbox` sesudah migrasi (migrasi tanpa galat berarti syaratnya terpenuhi); jalankan kueri ketiga sekali lagi untuk mencatatnya.

#### A-0.2 `.env` produksi: `FMS_PAYLOAD_RETENSI_HARI` harus 90 (atau barisnya dihapus)

**Mengapa.** `.env.example` PR #66 sempat berisi `FMS_PAYLOAD_RETENSI_HARI=365`. `.env` yang pernah disalin dari versi itu **menimpa** bawaan kode (90, `config/fms.php`) dan keputusan D8 (90 hari). `.env.example` sekarang berisi 90 (diperiksa 24 Des 2026), tetapi `.env` produksi tidak ikut berubah dengan sendirinya.

```bash
cd ~/public_html
grep -n '^FMS_PAYLOAD_RETENSI_HARI' .env            # hanya satu baris ini; jangan membuka isi .env yang lain
php artisan config:show fms.payload_retensi_hari    # HARUS menjawab 90
```

Lulus bila `config:show` menjawab **90** (baris `.env` bernilai 90, atau barisnya tidak ada). Bila menjawab 365 atau angka lain: ubah baris menjadi `FMS_PAYLOAD_RETENSI_HARI=90` (atau hapus barisnya), jalankan `php artisan config:cache`, lalu ulangi `config:show`. Selama konfigurasi masih ter-cache, nilai baru di `.env` belum terbaca. Efek bila 365 dibiarkan: payload beku (nama, email, telepon peserta) bertahan lebih lama dari keputusan D8; belum ada dampak nyata selama fitur mati karena `fms_outbox` kosong, tetapi harus benar sebelum go-live.

**Keadaan produksi.** Log deploy 24 Des **tidak mencatat** nilai `FMS_PAYLOAD_RETENSI_HARI` di `.env` produksi: **belum terverifikasi di produksi**. Lakukan dua perintah di atas sekarang dan catat jawabannya di `docs/LOG-DEPLOY-PRODUKSI.md`.

#### A-0.3 Pertama kali cron berjalan di produksi (F-1): `payments:sync-pending`

Sebelum 24 Des 2026 **tidak ada** command terjadwal web utama yang pernah berjalan, karena cron `schedule:run` web utama **belum pernah terpasang** (log deploy: hanya antrean LMS). Penyebabnya ketiadaan cron, bukan `proc_open`; `proc_open` mati untuk PHP CLI adalah hal terpisah yang baru relevan sesudah cron dipasang: dengan kode sebelum F-1, cron yang terpasang pun tidak dapat menjalankan satu command pun (A-0.4 dan catatan `proc_open` di bawah). Command lama `payments:sync-pending` (jaring pengaman webhook Midtrans) berjalan **untuk pertama kalinya** lewat `schedule:run`, dan perilakunya berikut sudah diverifikasi dari kode:

| Hal | Nilai | Sumber |
|---|---|---|
| Jadwal | Tiap 10 menit (menit 0, 10, 20, dan seterusnya), `withoutOverlapping(30)`, tanpa argumen | `app/Console/Kernel.php` |
| Jendela | Pesanan yang **dibuat** dalam `midtrans.reconcile_lookback_hours` jam terakhir. Bawaan **72**; dapat diganti lewat `MIDTRANS_RECONCILE_LOOKBACK_HOURS` di `.env` (`.env.example` memuat 72). Nilai `.env` produksi tidak tercatat di log: belum terverifikasi | `config/midtrans.php`, `app/Console/Commands/SyncPendingPayments.php` |
| Batas | `--limit=200` pesanan per eksekusi; yang paling lama belum disinkronkan didahulukan, sisanya diambil putaran 10 menit berikutnya | `SyncPendingPayments` |
| Seleksi | Status `process_full` atau `process_dp`, `order_id` terisi, bukan `free` atau `manual`, belum punya baris buku Midtrans, belum dihapus-lunak | `SyncPendingPayments`, `MidtransPaymentService::PENDING_STATUSES` |
| Mode uji | **Tidak ada `--dry-run`.** Opsinya hanya `--hours` dan `--limit`, dan keduanya tetap menulis | `SyncPendingPayments::$signature` |
| Efek per pesanan | Menanyakan status ke API Midtrans lalu, **bila Midtrans menjawab** (termasuk 404 "belum ada transaksi"), `MidtransPaymentService::apply`: menulis `payment_synced_at` (serta `midtrans_status` dan `payment_type` bila Midtrans menjawab transaksinya). **Bila panggilan API gagal** (jaringan putus, kunci server salah, IP ditolak: kegagalan yang paling mungkin pada cron pertama; `Log::warning` "Midtrans sync gagal menghubungi API"), pesanan itu **tidak ditulis sama sekali**: `payment_synced_at` tetap kosong, jadi ia tetap paling depan antrean dan dicoba lagi tiap 10 menit (kasus ekstrem: bila 200 pesanan atau lebih terus-menerus galat satu per satu, bukan gangguan total, pesanan di belakang antrean tidak terjangkau sampai galatnya hilang). `settlement`, atau `capture` dengan `fraud_status` accept (atau kunci `fraud_status` tidak ada, bagian 7), membuat **baris pembayaran di buku**, mengubah status pesanan menjadi **lunas** (`paid_full` atau `paid_dp`), dan menghitung kuota kode promo atau referral. `deny`, `cancel`, `expire`, atau `failure` mengubah status pesanan menjadi **`canceled`**. Pesanan yang uangnya sudah dibukukan tidak berubah. Dengan `FMS_ENABLED=false` tidak ada baris outbox | `MidtransPaymentService::apply`, `markPaid`, `markFailed`; `PesanProgramObserver::saved` |
| Jejak | Log Aktivitas: `pembayaran_dicatat` (lunas) dan `updated` pada pesanan (status), dengan **IP dan user agent kosong** karena dijalankan dari konsol. `laravel.log` **tidak** memuat ringkasan "Dicek: N pesanan" (keluaran command tidak dicatat), dan baris "Midtrans notification diproses" hanya milik webhook (level `info`: tidak tercatat sama sekali pada `LOG_LEVEL=warning`, bawaan `.env.example`) | `App\Support\AuditLog::ip()`, `App\Support\JadwalCron`, `MidtransNotificationController` |

Catatan: efek di atas hanya yang terbaca di `MidtransPaymentService` dan `PembayaranService`; efek lain di luar kedua berkas itu tidak ditelusuri.

**Prosedur baku** (saat pertama kali memasang cron di lingkungan mana pun):

1. **(a) Catat jumlah pesanan yang menunggu dalam jendela SEBELUM cron dipasang.** Jalankan kueri berikut (hanya baca; seleksinya sama dengan command), simpan angka dan daftar `order_id` di catatan deploy:

   ```sql
   SET @jendela_jam = 72;                                          -- samakan dengan MIDTRANS_RECONCILE_LOOKBACK_HOURS bila diubah di .env
   SET @sekarang_wib = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 HOUR);  -- Laravel menyimpan waktu dalam WIB, bukan zona sesi database

   SELECT COALESCE(p.status, '(semua)')        AS status,
          COUNT(*)                             AS jumlah,
          MIN(p.created_at)                    AS pesanan_terlama,
          MAX(p.created_at)                    AS pesanan_terbaru,
          SUM(p.payment_synced_at IS NULL)     AS belum_pernah_disinkronkan
   FROM pesan_programs p
   WHERE p.deleted_at IS NULL
     AND p.status IN ('process_full', 'process_dp')
     AND p.order_id IS NOT NULL
     AND (p.payment_type IS NULL OR p.payment_type NOT IN ('free', 'manual'))
     AND p.created_at >= DATE_SUB(@sekarang_wib, INTERVAL @jendela_jam HOUR)
     AND NOT EXISTS (SELECT 1 FROM pembayaran_pesanan b WHERE b.pesan_program_id = p.id AND b.sumber = 'midtrans')
   GROUP BY p.status WITH ROLLUP;

   -- Daftar rinci untuk dicocokkan dengan dasbor Midtrans (tanpa nama atau email peserta).
   SELECT p.id AS pesanan_id, p.order_id, p.status, p.created_at, p.payment_synced_at, p.harga, p.admin_fee
   FROM pesan_programs p
   WHERE p.deleted_at IS NULL
     AND p.status IN ('process_full', 'process_dp')
     AND p.order_id IS NOT NULL
     AND (p.payment_type IS NULL OR p.payment_type NOT IN ('free', 'manual'))
     AND p.created_at >= DATE_SUB(@sekarang_wib, INTERVAL @jendela_jam HOUR)
     AND NOT EXISTS (SELECT 1 FROM pembayaran_pesanan b WHERE b.pesan_program_id = p.id AND b.sumber = 'midtrans')
   ORDER BY p.payment_synced_at IS NOT NULL, p.payment_synced_at, p.created_at;
   ```

   **Bila tidak ada pesanan yang menunggu dalam jendela, kueri ringkasan tidak mengeluarkan baris sama sekali** (bukan satu baris berisi 0: `GROUP BY ... WITH ROLLUP` pada himpunan kosong menghasilkan nol baris). Itu artinya 0 pesanan menunggu: catat "0" di catatan deploy, itu bukan kueri yang gagal. Kueri rinci di bawahnya juga kosong dalam kasus itu.

   Kueri ini divalidasi di MariaDB 10.11.14 lokal terhadap `SyncPendingPayments` yang sebenarnya (data uji lewat kode asli, `fetchStatus` dipalsukan): daftar kueri sama persis dengan pesanan yang ditanyakan command (14 pesanan terdaftar sebelum cron dan 12 ditanyakan command: 2 dari 14 dilunasi webhook di antara kueri dan cron, sehingga sudah punya baris buku; dari 21 pesanan uji, pesanan gratis, manual, di luar jendela, terhapus-lunak, tanpa `order_id`, berstatus bukan menunggu, dan yang sudah punya baris buku Midtrans tidak ikut). Pada skema tanpa pesanan menunggu, kedua kueri mengeluarkan nol baris.
2. **(b) Pasang cron di jam sepi**, bukan saat penjualan puncak atau segera sesudah promosi atau pengumuman kelas. Putaran pertama dapat memproses sampai 200 pesanan sekaligus; bila lebih banyak, sisanya diselesaikan putaran 10 menit berikutnya (yang paling lama belum disinkronkan lebih dulu).
3. **(c) Sesudah putaran pertama** (menit kelipatan 10 berikutnya, tambah satu menit): jalankan `php artisan app:cek-jadwal` (`payments:sync-pending berjalan X menit lalu` dengan X <= 10), lalu baca `storage/logs/laravel-*.log` untuk baris: `Midtrans sync gagal menghubungi API` (jaringan atau kunci server Midtrans), `Midtrans: nominal pembayaran tidak sesuai tagihan`, `Midtrans: uang masuk tidak bisa dibukukan otomatis, perlu ditinjau admin`, dan `Perintah terjadwal`. `app:cek-jadwal` hanya membuktikan command **berhasil berjalan**, bukan apa yang diubahnya, dan log tidak merangkum hasilnya; karena itu langkah (d) wajib.
4. **(d) Bandingkan dengan dasbor Midtrans.** Jalankan kueri di bawah (atur `@mulai` ke waktu cron dipasang, WIB) dan cocokkan dengan dasbor Midtrans (Transactions, rentang tanggal jendela):
   - Tiap baris **(d1)** harus punya transaksi `settlement` atau `capture` (fraud status `accept`) di dasbor dengan nominal dan waktu yang sama; tiap baris **(d2)** harus berstatus `expire`, `cancel`, `deny`, atau `failure` di dasbor; tiap baris **(d4)** (jalur lama harga 0, hanya biaya layanan dibayar) harus berstatus `settlement` di dasbor dengan nominal sama dengan `admin_fee` pesanan itu.
   - Hitung transaksi lunas di dasbor untuk pesanan dalam jendela, bandingkan dengan jumlah pesanan lunas di web ditambah (d1) dan (d4). Selisihnya harus dapat dijelaskan. **(d3)** menunjuk pesanan yang **masih menunggu di web** padahal Midtrans terakhir menjawab `settlement` atau `capture`, dan dua jawaban itu berbeda artinya: `settlement` berarti lunas di Midtrans tetapi belum tercatat di web (selisih nominal atau perlu ditinjau); `capture` **belum tentu lunas**: `MidtransPaymentService::apply` hanya menganggap `capture` lunas bila `fraud_status` = `accept` (atau kuncinya tidak ada), sedangkan `capture` dengan `challenge` atau string kosong sengaja tetap menunggu dan menyimpan `midtrans_status = 'capture'`. Untuk baris `capture`, lihat kolom Fraud status di dasbor Midtrans sebelum menyimpulkan apa pun: kartu `challenge` masih dalam tinjauan fraud dan **bukan** uang sah yang gagal dibukukan, jadi jangan mencatatnya manual.
   - Bila ada selisih yang tidak terjelaskan, beri tanda komentar pada baris crontab `schedule:run` web utama (cron antrean LMS tidak diubah) dan selidiki dulu. **Konsekuensinya:** cron itu satu-satunya penggerak seluruh jadwal web utama (`payments:sync-pending`, `audit:prune-auth`, `activitylog:clean`, `auth:clear-resets`, `fms:prune`, dan semua command FMS), jadi mengomentarinya mematikan semuanya, termasuk jaring pengaman webhook ini sendiri: pembayaran yang webhooknya terlewat tidak disusul selama cron mati. Matikan hanya sampai selisih dijelaskan, catat waktunya, lalu pasang kembali dan jalankan `php artisan app:cek-jadwal`. **Perintah ini tidak punya `--dry-run`, jadi langkah (a) dan (d) adalah satu-satunya pengaman.**

   ```sql
   SET @mulai = '2026-12-24 05:30:00';   -- WIB; untuk deploy lain, isi waktu cron dipasang

   -- (d1) Pembayaran Midtrans yang dicatat dari KONSOL (bukan permintaan web) sejak @mulai.
   SELECT a.created_at AS dicatat_at,
          p.id AS pesanan_id, p.order_id, p.status AS status_sekarang,
          b.id AS pembayaran_id, b.jenis, b.nominal, b.admin_fee, b.metode,
          b.midtrans_transaction_id, b.dibayar_at,
          TIMESTAMPDIFF(MINUTE, b.dibayar_at, a.created_at) AS menit_sejak_dibayar
   FROM activity_log a
   JOIN pembayaran_pesanan b ON b.id = a.subject_id
   JOIN pesan_programs p ON p.id = b.pesan_program_id
   WHERE a.event = 'pembayaran_dicatat'
     AND a.subject_type LIKE '%PembayaranPesanan'
     AND a.ip_address IS NULL
     AND a.causer_id IS NULL
     AND b.sumber = 'midtrans'
     AND a.created_at >= @mulai
   ORDER BY a.created_at;

   -- (d2) Pesanan yang menjadi `canceled` dari KONSOL sejak @mulai (Midtrans menjawab deny, cancel, expire, atau failure).
   SELECT a.created_at AS diubah_at,
          p.id AS pesanan_id, p.order_id, p.status AS status_sekarang, p.midtrans_status, p.created_at AS pesanan_dibuat
   FROM activity_log a
   JOIN pesan_programs p ON p.id = a.subject_id
   WHERE a.log_name = 'data'
     AND a.event = 'updated'
     AND a.subject_type LIKE '%PesanProgram'
     AND a.ip_address IS NULL
     AND a.causer_id IS NULL
     AND a.created_at >= @mulai
     AND JSON_UNQUOTE(JSON_EXTRACT(a.properties, '$.attributes.status')) = 'canceled'
   ORDER BY a.created_at;

   -- (d3) Pesanan masih menunggu di web, tetapi jawaban Midtrans terakhir settlement atau capture.
   -- settlement = lunas di Midtrans yang belum tercatat. capture = BELUM tentu lunas (fraud_status challenge atau
   -- kosong tetap menunggu secara sengaja): periksa Fraud status di dasbor Midtrans sebelum mencatat apa pun.
   SELECT p.id AS pesanan_id, p.order_id, p.status, p.midtrans_status,
          CASE WHEN p.midtrans_status = 'settlement'
               THEN 'settlement: lunas di Midtrans, belum tercatat (selisih nominal atau perlu ditinjau)'
               ELSE 'capture: periksa Fraud status di dasbor; challenge atau kosong BUKAN lunas'
          END AS makna,
          p.payment_synced_at, p.harga, p.admin_fee,
          (p.harga + COALESCE(p.admin_fee, 0)) AS tagihan_midtrans_menurut_web
   FROM pesan_programs p
   WHERE p.deleted_at IS NULL
     AND p.status IN ('process_full', 'process_dp')
     AND p.midtrans_status IN ('settlement', 'capture')
   ORDER BY p.payment_synced_at;

   -- (d4) Pesanan yang menjadi lunas dari KONSOL lewat jalur lama harga 0 (hanya biaya layanan dibayar) sejak @mulai.
   -- Jalur ini tidak membuat baris pembayaran_pesanan dan mencatat event pada PesanProgram, jadi tidak muncul di (d1).
   SELECT a.created_at AS dicatat_at,
          p.id AS pesanan_id, p.order_id, p.status AS status_sekarang, p.harga, p.admin_fee, p.paid_at
   FROM activity_log a
   JOIN pesan_programs p ON p.id = a.subject_id
   WHERE a.event = 'pembayaran_dicatat'
     AND a.subject_type LIKE '%PesanProgram'
     AND a.ip_address IS NULL
     AND a.causer_id IS NULL
     AND a.created_at >= @mulai
   ORDER BY a.created_at;
   ```

   **Batas kueri ini (jujur).** Penanda "dari konsol" adalah `activity_log.ip_address IS NULL` dan `causer_id IS NULL`: `AuditLog::ip()` mengembalikan null untuk proses konsol (bukan permintaan web), sedangkan webhook dan halaman sukses selalu membawa IP. Itu **indikator kuat, bukan bukti**: command artisan lain yang dijalankan lewat SSH (mis. admin menjalankan `payments:sync-pending` sendiri) juga tampil sama, dan penanda ini mensyaratkan `APP_ENV` bukan `testing` (di produksi `production`, benar). Tidak ada kolom di buku yang menyimpan jalur pencatatan. **Celah yang diketahui:** pembayaran lunas dengan harga pesanan 0 (hanya biaya layanan; `PembayaranService::tandaiLunasTanpaNominal`, jalur lama) tidak membuat baris `pembayaran_pesanan` dan mencatat `pembayaran_dicatat` pada `PesanProgram`, bukan `PembayaranPesanan`, sehingga luput dari (d1), (d2), dan (d3); itu sebabnya ada (d4) dan perbandingan dasbor di atas memakai "lunas di web + (d1) + (d4)". (d3) memuat `capture` yang bukan lunas (lihat penjelasannya di atas). Kasus harga 0 langka dan tidak ada tes yang mengunci event itu; jangan menganggap (d1) sampai (d4) menangkap semua kemungkinan. Divalidasi (24 Des 2026) di MariaDB 10.11.14 lokal dengan data uji lewat kode asli (`payments:sync-pending` dan `MidtransNotificationController` asli, `fetchStatus` dipalsukan; SQL diambil langsung dari berkas ini): 3 pembayaran lewat cron (1 DP, 1 penuh, 1 kartu `capture` tanpa kunci `fraud_status`) muncul di (d1) dan 1 pembayaran lewat webhook (konteks HTTP) tidak muncul; 1 pesanan kedaluwarsa muncul di (d2); 3 pesanan muncul di (d3): 1 `settlement` selisih nominal (`makna` = settlement) serta 1 kartu `capture` + `challenge` dan 1 kartu `capture` dengan `fraud_status` string kosong (keduanya `makna` = capture, bukan lunas); 1 pesanan harga 0 yang dilunasi cron muncul di (d4) saja, sedangkan pesanan harga 0 yang dilunasi webhook tidak muncul di (d1) maupun (d4).

**Verifikasi sesudah kejadian: deploy 24 Des 2026 (PR #66 dan #68).** Cron web utama dipasang sekitar 05:30 WIB; `app:cek-jadwal` pukul 05:41 WIB menunjukkan mode `in-process` dan `payments:sync-pending` berhasil terakhir 05:40:04 WIB (log deploy). Putaran pertama bisa saja 05:30 atau 05:40; log tidak mencatatnya.

| Langkah | Tercatat di log deploy? | Tindakan |
|---|---|---|
| (a) Jumlah pesanan menunggu sebelum cron dipasang | **Tidak tercatat di log: lakukan sekarang secara retrospektif.** Potret status pesanan pada saat itu tidak tersimpan (Log Aktivitas hanya mencatat perubahan status), jadi yang mungkin hanya perkiraan batas atas (kueri di bawah) ditambah (d1), (d2), dan pesanan yang masih menunggu | Jalankan kueri batas atas di bawah dan kueri (a) di atas, catat hasilnya |
| (b) Jam sepi | Cron dipasang sekitar 05:30 WIB (dini hari). Tingkat penjualan saat itu tidak tercatat | Catat bila Administrator tahu |
| (c) `app:cek-jadwal` dan `laravel.log` sesudah putaran pertama | `app:cek-jadwal` dibaca 05:41 WIB (hasil di atas). **Pembacaan `laravel.log` tidak tercatat.** Cek ulang sesudah 02:40 WIB masih terbuka (tindak lanjut di log) | Baca `laravel.log` 24 Des dengan pola di langkah (c). Log harian hanya disimpan 14 hari (bagian 8), sekitar sampai 7 Jan 2027 |
| (d) Banding dengan dasbor Midtrans | **Tidak tercatat di log: lakukan sekarang secara retrospektif** | Jalankan (d1) sampai (d4) dengan `@mulai = '2026-12-24 05:30:00'` dan cocokkan dengan dasbor. Catat juga bila hasilnya nol baris |

```sql
-- (a, retrospektif) BATAS ATAS jumlah pesanan yang berada dalam jendela pada putaran pertama (24 Des 2026).
-- Bukan hitungan sebenarnya: pesanan yang sudah dibatalkan webhook atau kedaluwarsa sebelum putaran itu ikut terhitung.
SET @putaran_pertama = '2026-12-24 05:30:00';   -- WIB; putaran 05:40 memakai jendela 10 menit lebih lebar
SET @jendela_jam = 72;

SELECT COUNT(*) AS batas_atas_pesanan_dalam_jendela
FROM pesan_programs p
WHERE p.deleted_at IS NULL
  AND p.order_id IS NOT NULL
  AND (p.payment_type IS NULL OR p.payment_type NOT IN ('free', 'manual'))
  AND p.created_at >= DATE_SUB(@putaran_pertama, INTERVAL @jendela_jam HOUR)
  AND p.created_at <= @putaran_pertama
  AND NOT EXISTS (SELECT 1 FROM pembayaran_pesanan b
                  WHERE b.pesan_program_id = p.id AND b.sumber = 'midtrans' AND b.created_at < @putaran_pertama);
```

Dokumen ini **tidak menyatakan bahwa putaran pertama 24 Des aman**: hasilnya belum ada di repositori. Jalankan langkah-langkah retrospektif di atas dan catat hasilnya (termasuk "nol baris") di `docs/LOG-DEPLOY-PRODUKSI.md`.

#### A-0.4 Cron wajib, mode dalam-proses, dan cara deploy

- **Baris crontab baku** (tiap menit, bukan 5 atau 15 menit): `* * * * * cd ~/public_html && php artisan schedule:run >> /dev/null 2>&1`.
- **Baris crontab produksi nyata** (log deploy 24 Des 2026; cron LMS tidak diubah). Jalur absolut dan biner PHP eksplisit (`ea-php82`) dipakai di baris itu; **alasannya tidak tercatat di log deploy**. Dugaan yang wajar (belum terverifikasi): supaya yang menjalankan cron pasti PHP 8.2, bukan `php` bawaan PATH cron. Log juga tidak menyatakan bahwa "PHP CLI 8.2.37" hasil D15 adalah biner yang sama dengan `ea-php82`; cocokkan dengan `/usr/local/bin/ea-php82 -v` bila perlu:

  ```
  * * * * * cd /home/trij1168/public_html && /usr/local/bin/ea-php82 artisan schedule:run >> /dev/null 2>&1
  ```

- **Semua command terjadwal berjalan berurutan dalam satu proses** `schedule:run` (mode `in-process`, karena `proc_open` mati untuk PHP CLI). **Galat fatal PHP** (kehabisan memori, `exit()`) di satu command mematikan seluruh putaran menit itu, dan kunci `withoutOverlapping` milik command yang mati tertahan sampai kedaluwarsa (10 sampai 30 menit). Pemulihan: perbaiki penyebabnya, lalu `php artisan schedule:clear-cache` (rincian di "Catatan `proc_open` (F-1)" di bawah). Pemulihan manual ini disahkan CEO pada 24 Des 2026 (usulan K4b (a)); kode jadwal tidak diubah untuk melepas kunci otomatis.
- **Deploy standar memakai `composer install --no-dev --optimize-autoloader --no-scripts` lalu `php artisan package:discover --ansi`**, karena `proc_open` dimatikan untuk PHP CLI di hosting ini sehingga skrip Composer (termasuk `package:discover` otomatis) gagal; terbukti pada deploy 15 Des 2026 (web sempat 503). Perintah deploy lengkap ada di `docs/LOG-DEPLOY-PRODUKSI.md`; butir 1 sampai 3 bagian A dan butir 1 "Deploy FMS lanjutan" di bawah mengikuti perintah itu (urutan, `--ff-only`, `down` dan `up`, `view:clear`, `cache:clear`).

### A. Pasang kode dengan fitur mati (aman, bisa kapan saja)

Selesaikan **A-0** (pemeriksaan hosting D15, `.env`, dan rencana cron pertama) lebih dulu: `migrate` tidak boleh dijalankan sebelum A-0.1 lulus.

**Pakai perintah deploy standar di `docs/LOG-DEPLOY-PRODUKSI.md` apa adanya**; butir 1 sampai 3 di bawah hanya menguraikannya dalam urutan yang sama: `php artisan down`, `git pull --ff-only`, `composer install --no-dev --optimize-autoloader --no-scripts`, `php artisan package:discover --ansi`, `php artisan migrate --force`, `route:cache`, `config:cache`, `view:clear`, `cache:clear`, `php artisan up`. Butir 4 (`.env`) harus selesai **sebelum** `config:cache`, jadi kerjakan di sela butir 2 dan 3.

1. **Backup database.**
2. **Kode dan dependensi, selagi situs dalam mode pemeliharaan.** `php artisan down`, lalu `git pull --ff-only` (bila gagal, ada file yang diedit langsung di server: jangan dipaksa, periksa `git status` dulu), lalu `composer install --no-dev --optimize-autoloader --no-scripts`, lalu `php artisan package:discover --ansi` (`proc_open` mati untuk PHP CLI: skrip Composer gagal, A-0.4). Urutannya begini karena `migrate` memerlukan dependensi dan kode baru sudah terpasang.
3. **`php artisan migrate --force` SEBELUM `php artisan up`** (urutan wajib repositori ini: hook menulis ke tabel baru, jadi tabelnya harus ada sebelum kode baru melayani permintaan; mode pemeliharaan dari butir 2 yang menjaganya). Dua migrasi aditif dan idempoten (melewati tabel/kolom yang sudah ada):
   `2026_12_20_100000_add_midtrans_transaksi_to_pembayaran_pesanan_table` dan `2026_12_20_100100_create_fms_outbox_tables`.
   Bila kode terlanjur aktif sebelum `migrate` (mis. tanpa `down`), uang tetap aman (bagian 7, "Jendela sebelum migrate"), tetapi jalankan `migrate` segera. Sesudahnya: `route:cache`, `config:cache`, `view:clear`, `cache:clear`, lalu `php artisan up`. `cache:clear` menghapus kunci cache `jadwal:terakhir:*`, jadi `php artisan app:cek-jadwal` menampilkan `belum pernah` sampai putaran terjadwal berikutnya selesai.
4. Cocokkan `.env` dengan `.env.example`: blok `FMS_*` baru. **Biarkan** `FMS_ENABLED=false`, `FMS_EMAIL_ENABLED=false`, `FMS_GO_LIVE_DATE` kosong. Nilai retensi dan batas pelunasan email: `FMS_PAYLOAD_RETENSI_HARI=90` dan `FMS_EMAIL_PELUNASAN_HARI=1` (bawaan sejak keputusan CEO 1 Jan 2027, sebelumnya 7; bagian Deploy FMS lanjutan butir 4; blok `FMS_*` dari `.env.example` PR #66 berisi 365).
5. **Verifikasi fitur mati:** buka daftar pendaftar, detail pesanan, dan sidebar sebagai admin dan super-admin (tidak boleh ada kolom, filter, menu, atau panel FMS); lakukan satu pembayaran uji kecil dan pastikan `SELECT COUNT(*) FROM fms_outbox` tetap **0** dan pembayaran tercatat seperti biasa. `php artisan schedule:list` menampilkan lima tugas FMS walau sakelar mati (daftar itu hanya menunjukkan jadwal; sakelar diperiksa saat tugas jatuh tempo, dan dengan bawaan hanya `fms:prune` yang benar-benar berjalan).

### B. Isi kredensial (masih belum menyala)

6. Isi `FMS_BASE_URL` (origin FMS **tanpa path dan tanpa garis miring akhir**, `https://`; path ikut ditandatangani sehingga prefiks proxy merusak tanda tangan), `FMS_KEY_ID`, dan `FMS_SECRET`. Tetap `FMS_ENABLED=false`. `php artisan config:cache`.

### C. Uji staging end-to-end

7. Ikuti bagian 4 pada FMS **staging** (bukan produksi: invoice yang terbit tidak dapat dihapus dan nomornya tidak dipakai ulang).

### D. Go-live (semua checklist hijau, dilakukan paling akhir)

8. **Tetapkan tanggal go-live (D1) menurut syarat #104, #122, dan #132 (syarat, bukan tanggal):** hanya sesudah tutup buku akrual Januari 2027 selesai, PR #6 FMS terpasang di produksi, dan syarat #105 (bukti webhook di staging), #107, dan #113 terpenuhi, bersama seluruh prasyarat bagian 1 dan 2. Perkiraan awal Maret 2027 hanya perkiraan, bukan janji; developer tidak mengisi tanggal sendiri. Satu tanggal yang SAMA dengan **tanggal go-live kredensial di FMS**, diisi pemilik. Selisih ke arah mana pun berbahaya dan diam-diam: web **lebih awal** dari FMS = pembayaran di selang itu ditolak `BEFORE_GO_LIVE` (baris menjadi `IGNORED`, tidak masuk kotak Pengecualian FMS); web **lebih lambat** dari FMS = pembayaran di selang itu tidak pernah dikirim web dan tidak dibuatkan baris (tanpa jejak di web maupun di FMS; baru terlihat di pencocokan settlement). Keputusan CEO 24 Des 2026 (usulan K2) mewajibkan kedua tanggal **sama** pada kedua jalur di butir 9, jadi selisih ke arah mana pun adalah kesalahan, bukan pilihan. Pembayaran sebelum 00:00 WIB tanggal go-live web tidak pernah dilaporkan oleh kode. Perlakuan pembayaran web di antara 1 Januari 2027 dan tanggal go-live sudah diputuskan CEO (K2 Opsi 2 bersyarat; dua jalur di butir 9).
9. **Pilih jalur K2 untuk pembayaran sebelum hari integrasi dinyalakan** (keputusan CEO 24 Des 2026: Opsi 2 bersyarat; keputusan D11). Alasannya: pencocokan celah per jam membuat baris untuk SEMUA pembayaran Midtrans sejak `FMS_GO_LIVE_DATE` yang belum punya baris (dikirim ke FMS, **tanpa email**), sehingga tanggal itu menentukan pembayaran lama mana yang ikut terkirim. **Tanggal di web dan tanggal go-live kredensial di FMS wajib sama pada kedua jalur** (butir 8). Tanggalnya diisi pemilik pada butir 10; dokumen ini tidak menuliskannya.
   - **Jalur (a): semua syarat K2 terkonfirmasi (otomatis untuk bulan yang belum ditutup; Opsi 2).** Kelima hal di usulan K2 bagian (ii) sudah dikonfirmasi tertulis oleh tim FMS (gerbang go-live, bagian 1) dan daftar `fms:cocokkan-outbox --dry-run` dibaca pada hari integrasi dinyalakan, dengan `--limit` besar karena tunggakan bisa melebihi 200 baris (butir 11). `FMS_GO_LIVE_DATE` = **hari pertama bulan terbuka paling awal** (bulan paling awal yang bukunya belum ditutup di FMS), sama dengan tanggal go-live kredensial di FMS. Pembayaran sejak tanggal itu sampai hari menyala **disusulkan pencocok per jam** (urut tanggal bayar, paling banyak 200 per putaran, dikirim ke FMS tanpa email). Pembayaran di bulan yang sudah ditutup tidak dikirim dan tetap dicatat Finance manual.
   - **Jalur (b): ada syarat yang belum terkonfirmasi pada hari itu (manual; Opsi 1).** `FMS_GO_LIVE_DATE` = **hari integrasi dinyalakan** (hari `FMS_ENABLED=true` diisi), sama dengan tanggal go-live kredensial di FMS. Pembayaran sebelum hari itu tidak pernah dikirim: **Finance mencatatnya manual** satu per satu, dan transaksinya tampil `TAK_DIKENAL` di pencocokan settlement sampai dicatat. Web tidak memberi pengingat untuk pembayaran ini. Pembayaran pada hari yang sama yang terjadi sebelum menyala tetap disusulkan pencocok.
   - **Aturan memilih:** satu saja syarat yang belum terkonfirmasi tertulis pada hari integrasi dinyalakan berarti jalur (b). Kredensial FMS dibuat sebelum hari menyala (bagian 1) dan tanggalnya wajib sama dengan web, jadi bila jalur yang berlaku pada hari menyala berbeda dari yang dipakai saat kredensial dibuat, tanggal salah satu sisi harus disesuaikan sebelum menyalakan. Apakah tanggal kredensial di FMS dapat diubah setelah dibuat **tidak terverifikasi** dari repositori ini.
10. Isi `FMS_GO_LIVE_DATE=YYYY-MM-DD` (tanggal dari pemilik, menurut jalur K2 di butir 9) dan `FMS_ENABLED=true` (**keduanya diisi TERAKHIR**), lalu `php artisan config:cache`. Kerjakan **segera sesudah menit ke-00** (mis. antara menit 01 dan 10), bukan menjelang menit ke-00 berikutnya, supaya daftar pencocok sempat dibaca sebelum pencocok per jam berikutnya berjalan (alasannya di butir 11). D3 dan D7 sudah disetujui pemilik (22 Des 2026) dan email dinyalakan sejak go-live: isi `FMS_EMAIL_ENABLED=true` pada langkah yang sama, **hanya bila uji staging lulus** (G-W3 dan UAT #140; uji email di bagian 4 skenario khusus web butir 5 dan 8). Baris yang sudah `SENT` sebelum sakelar email menyala tidak diemail (`status_email` kosong), jadi menyalakan sakelar email di hari yang sama menjamin pembayaran pertama ikut diemail. Bila uji staging belum lulus, kedua sakelar tetap `false`: go-live ditentukan oleh syarat, bukan tanggal, jadi tidak ada tanggal yang digeser.
11. **Baca daftar pencocok sebelum pencocok per jam berikutnya berjalan, lalu periksa pengiriman.** Segera setelah `config:cache` pada butir 10, jalankan `php artisan fms:cocokkan-outbox --dry-run --sejak=<FMS_GO_LIVE_DATE> --limit=<angka melebihi perkiraan jumlah pembayaran>` dan baca daftarnya (keputusan CEO K2: dibaca pada hari integrasi dinyalakan). `<FMS_GO_LIVE_DATE>` adalah **PLACEHOLDER**: isi dengan tanggal yang pemilik pasang pada butir 10; dokumen ini tidak memuat tanggal go-live maupun nilai `--sejak`. Bernilai sama dengan `FMS_GO_LIVE_DATE`, `--sejak` tidak mempersempit apa pun (ia hanya dapat mempersempit jendela dan tidak pernah dapat mengirim pembayaran sebelum `FMS_GO_LIVE_DATE`); ia menegaskan jendela yang dibaca. Daftar harus sesuai jalur di butir 9: pada jalur (a) berisi pembayaran sejak hari pertama bulan terbuka paling awal, pada jalur (b) hanya pembayaran sejak 00:00 WIB hari menyala.
   - **`--limit` bawaan 200, dan daftar terpotong olehnya.** Perintah hanya memeriksa 200 baris buku pertama (urut tanggal bayar, dan yang nanti dilewati ikut terhitung), sehingga daftar yang tercetak dan angka `kandidat=` di ringkasannya ikut terpotong pada batas itu; tanpa `--limit`, operator mengira daftar lengkap padahal putaran-putaran berikutnya akan mengirim sisanya yang tidak pernah terlihat. Untuk dry-run beri `--limit` jauh lebih besar dari perkiraan tunggakan (terutama pada jalur (a)); dry-run tidak menulis apa pun dan tidak memanggil Midtrans, jadi angka besar aman. Pencocok per jam yang sungguhan tetap memproses 200 baris per putaran (`--limit` bawaan), jadi tunggakan lebih dari 200 disusulkan bertahap, kira-kira satu putaran per jam.
   - **Waktunya sempit, dan urutan "dibaca dulu sebelum menyalakan" tidak dapat dipenuhi persis oleh kode.** Keputusan CEO menyebut daftar dibaca "pada hari integrasi dinyalakan" (terpenuhi), tetapi instruksi tugas developer (`docs/TUGAS-DEVELOPER-K6-DAN-KEPUTUSAN-CEO.md`, bagian 2 butir 2) menulis "dibaca dulu sebelum menyalakan", dan itu tidak mungkin dipenuhi persis: selama fitur belum menyala `fms:cocokkan-outbox` langsung keluar dengan "nonaktif" (`FmsPencocokOutbox::jalankan` memeriksa `FmsKonfigurasi::aktif()`, yang butuh `FMS_ENABLED=true` dan konfigurasi lengkap, termasuk `FMS_GO_LIVE_DATE`), jadi tidak ada daftar yang dapat dibaca sebelum menyalakan. Urutan yang dipakai: **nyalakan dulu, lalu baca dry-run sebelum menit ke-00 berikutnya; matikan lagi bila isinya tidak sesuai jalur.** Pencocok per jam dijadwalkan `hourly()` (menit ke-00, aktif bila `FMS_ENABLED=true`) dan langsung membuat baris susulan yang dikirim `fms:kirim-outbox` tiap menit. Karena itu butir 10 dikerjakan segera sesudah menit ke-00 (mis. menit 01 sampai 10), sehingga tersisa sekitar 50 menit untuk membaca daftar. Menyalakan menjelang menit ke-00 berikutnya menyisakan hanya beberapa menit dan tidak boleh dilakukan: tunggu sampai menit ke-00 lewat.
   - **Bila isinya tidak sesuai jalur yang dipilih,** kembalikan `FMS_ENABLED=false` lalu `php artisan config:cache` (bagian 10) sebelum menit ke-00 itu, dan perbaiki dulu.
   - **Sesudah daftar diterima,** satu menit kemudian `php artisan fms:kirim-outbox` menjawab bukan "nonaktif" (konfigurasi terbaca lengkap) dan cron berjalan (`storage/logs` tanpa peringatan "konfigurasi belum lengkap").
12. **Pembayaran sungguhan pertama:** pantau sampai kolom FMS menampilkan `Invoice terbit`, nomor invoice muncul di panel, invoice ada di FMS (Pelanggan bersumber "Web utama", Invoice, Pembayaran di akun Midtrans), dan **Pembayaran > Sinkron FMS kosong**.
13. **Email pada hari pertama (D3 dan D7, disetujui 22 Des 2026):** sakelar `FMS_EMAIL_ENABLED` dinyalakan pada butir 10, bukan sesudahnya. Satu sampai tiga menit setelah pembayaran sungguhan pertama menjadi `Invoice terbit`, periksa panel (status email `Email terkirim`) dan kotak surat penerima: lampiran PDF, sisa pembayaran dan batas pelunasan pada invoice DP, "Langkah berikutnya" pada kwitansi. Bila sakelar email baru dinyalakan sesudah pembayaran sudah berstatus `SENT`, baris itu tidak diemail otomatis; admin memakai "Kirim ulang email".

---

## Deploy FMS lanjutan (F-1 sampai F-6)

PR lanjutan (spesifikasi `docs/TUGAS-DEVELOPER-FMS-LANJUTAN.md`) dipasang **sebelum** uji staging dan go-live (syarat #104, #122, #132), dan sesudah kode PR #66 (bagian 3, langkah A) terpasang. Keadaan produksi: PR #66 dan #68 sudah terpasang bersamaan pada 24 Des 2026 dengan fitur mati (`docs/LOG-DEPLOY-PRODUKSI.md`). Selama seluruh bagian ini `FMS_ENABLED` dan `FMS_EMAIL_ENABLED` tetap `false`. Isinya: jadwal cron tanpa `proc_open` (F-1), eskalasi galat program (F-2), isi email invoice DP dan kwitansi (F-3), email tersamar di Log Aktivitas (F-4), retensi payload 90 hari (F-5), dan tes konfigurasi yang tahan isi `.env` (F-6, hanya tes).

1. **Deploy standar, tanpa migrasi.** Pakai perintah deploy standar di `docs/LOG-DEPLOY-PRODUKSI.md` apa adanya (`down`, `git pull --ff-only`, `composer install --no-dev --optimize-autoloader --no-scripts`, `package:discover --ansi`, `migrate --force`, `route:cache`, `config:cache`, `view:clear`, `cache:clear`, `up`; README "Checklist rilis" menunjuk perintah yang sama), sesudah backup database dan sesudah mencocokkan `.env` dengan `.env.example`. `view:clear` perlu karena ada view email baru. PR ini **tidak menambah migrasi**: `migrate` harus menjawab "Nothing to migrate". F-2 tidak butuh kolom baru karena hitungan galat beruntun disimpan di kolom `alasan` (sinkron) dan di awal `email_pesan_terakhir` (email) yang sudah ada.
2. **Cek crontab.** `crontab -l` harus memuat `schedule:run` tiap menit:
   ```
   * * * * * cd ~/public_html && php artisan schedule:run >> /dev/null 2>&1
   ```
   Path aplikasi dan biner PHP boleh disesuaikan seperti di README bagian Cron (mis. `/usr/local/bin/php`); pakai PHP yang sama dengan yang dipakai cron, versi 8.1 atau lebih baru. Baris produksi nyata (jalur absolut dan `/usr/local/bin/ea-php82`) ada di A-0.4.
3. **Tunggu 15 menit, lalu `php artisan app:cek-jadwal`.** **Lulus** bila baris terakhirnya berbunyi `payments:sync-pending berjalan X menit lalu.` dengan X tidak lebih dari 10 (command itu dijadwalkan tiap 10 menit, pada menit 0, 10, 20, dan seterusnya, jadi setelah 15 menit pasti sudah ada satu putaran).
4. **Tambahkan ke `.env` produksi** `FMS_EMAIL_PELUNASAN_HARI=1` (semula 7; diubah keputusan CEO 1 Jan 2027: batas H-1 sebelum pelaksanaan diklat; baris lama `=7` harus diubah atau dihapus) dan `FMS_PAYLOAD_RETENSI_HARI=90`, lalu `php artisan config:cache`. **Perhatikan:** `.env` yang disalin dari `.env.example` PR #66 berisi `FMS_PAYLOAD_RETENSI_HARI=365`; nilai itu menimpa bawaan kode (90) dan **harus diubah** menjadi 90 (atau barisnya dihapus). Verifikasi nilai efektif sesudah `config:cache`: `php artisan config:show fms.payload_retensi_hari` harus menjawab 90 dan `php artisan config:show fms.email_pelunasan_hari` harus menjawab 1 (perintah ini hanya menampilkan satu kunci, tidak membuka rahasia FMS). `FMS_EMAIL_PELUNASAN_HARI` hanya menerima bilangan bulat 0 sampai 60 (batas pelunasan di email invoice DP = tanggal mulai jadwal dikurangi sekian hari, WIB); nilai kosong, bukan angka, pecahan (`3.5` tidak dibulatkan menjadi 3), notasi ilmiah (`1e1`), negatif, atau di atas 60 dibaca 1 tanpa galat. `FMS_PAYLOAD_RETENSI_HARI` dan `FMS_PERCOBAAN_RETENSI_HARI` hanya menerima bilangan bulat 1 ke atas: baris yang dikosongkan, `0`, negatif, atau bukan angka dibaca 90 (bukan 1 hari, karena penghapusan `fms:prune` tidak dapat dipulihkan).
5. **`FMS_ENABLED` dan `FMS_EMAIL_ENABLED` tetap `false`** sampai uji staging lulus dan syarat go-live terpenuhi (bagian 3, langkah D).

### Arti keluaran `php artisan app:cek-jadwal` (butir 3)

Perintah ini tidak menjalankan command terjadwal, tidak menulis waktu terakhir berhasil, dan tidak menampilkan nilai konfigurasi. Satu catatan: kolom `Lolos filter` untuk command ber-`withoutOverlapping` memakai pemeriksaan kunci milik Laravel, yang pada cache berkunci (`file`, `database`, `redis`) mengambil lalu langsung melepas kunci itu. Satu kali panggilan manual aman; jangan dijalankan dalam loop rapat, karena `schedule:run` yang kebetulan berpapasan pada saat itu melewati satu putaran command tersebut.

| Keluaran | Arti |
|---|---|
| `proc_open tersedia: ya` atau `tidak` | Hasil deteksi `function_exists('proc_open')` dan `disable_functions` di php.ini, untuk PHP yang menjalankan perintah ini |
| `mode jadwal: process` | `proc_open` tersedia: tiap command terjadwal berjalan di proses PHP sendiri (perilaku lama) |
| `mode jadwal: in-process` | `proc_open` mati: command dijalankan di dalam proses `schedule:run` lewat `Artisan::call`. Di cPanel yang mematikan `proc_open` untuk CLI yang tampil harus `tidak` dan `in-process`. `campuran (...)` tidak seharusnya muncul: laporkan ke pengembang |
| Tabel sembilan entri | Kolom: perintah, ekspresi cron, `Lolos filter`, `Terakhir berhasil (WIB)`. Waktu hanya dicatat bila command selesai dengan exit code 0; `belum pernah` berarti belum pernah berhasil sejak deploy (atau cache terhapus) |
| `Lolos filter: tidak` | Wajar untuk `fms:kirim-outbox`, `fms:kirim-email`, `fms:periksa-status`, dan `fms:cocokkan-outbox` selama `FMS_ENABLED=false` (`fms:kirim-email` juga selama `FMS_EMAIL_ENABLED=false`); waktu terakhir mereka `belum pernah` sampai FMS dinyalakan. `fms:prune` dan tiga command log tetap `ya`. `tidak` juga muncul bila command sedang berjalan (kunci `withoutOverlapping`) |
| `payments:sync-pending berjalan X menit lalu.` (hijau) | Cron bekerja. Lulus bila X <= 10 |
| `PERINGATAN: payments:sync-pending belum pernah tercatat berjalan.` atau `terakhir berjalan N menit lalu (batas 15 menit)` | Cron tidak berjalan, command gagal, atau cache tidak menyimpan. Peringatan baru muncul di atas 15 menit supaya satu putaran yang terlambat tidak langsung dianggap mati |
| `PERINGATAN: driver cache "array"` | `CACHE_DRIVER=array` tidak menyimpan data antar proses sehingga semua waktu `belum pernah`. Pakai `file` (bawaan `.env.example`), `database`, atau `redis`. Hindari `memcached` (nama kunci memuat spasi) |

Baris `proc_open` dan `mode jadwal` mencerminkan PHP yang menjalankan perintah ini (shell SSH), belum tentu PHP yang dipakai cron. Bukti bahwa cron bekerja adalah waktu `Terakhir berhasil`, yang hanya ditulis oleh `schedule:run`.

**Bila tidak lulus** (peringatan atau X > 10), lakukan berurutan dan jangan lanjut ke staging sebelum lulus (tanpa cron yang bekerja outbox tidak terkirim sama sekali):

1. `crontab -l`: baris persis seperti butir 2, tiap menit (bukan 5 atau 15 menit), folder aplikasi benar, PHP versi 8.1 atau lebih baru.
2. `php artisan config:show cache.default` harus `file`, `database`, atau `redis` (bukan `array`), dan `storage/framework/cache` dapat ditulis oleh pengguna cron.
3. Baca `storage/logs/laravel-*.log` hari ini: `Perintah terjadwal melempar galat; putaran schedule:run dilanjutkan.` (konteks: nama command dan kelas galat), `Perintah terjadwal selesai dengan exit code bukan 0.` (nama command dan kode; keluaran command sengaja tidak dicatat), atau `The Process class relies on proc_open` (kode lama masih aktif: deploy belum selesai atau cache config lama).
4. Jalankan `php artisan schedule:run` sendiri pada menit kelipatan 10 (mis. pukul 10:20 WIB), lalu `php artisan app:cek-jadwal` lagi. **Awas:** itu menjalankan `payments:sync-pending` **sungguhan** (menulis status pesanan; tidak ada `--dry-run`), dan di lingkungan yang cronnya memang belum pernah bekerja, putaran manual ini adalah "putaran pertama". Sebelum menjalankannya lakukan pengaman A-0.3 (catat jumlah pesanan menunggu dengan kueri (a)) dan sesudahnya bandingkan hasilnya dengan dasbor Midtrans (kueri (d1) sampai (d4)). Bila waktu kini tercatat, penyebabnya cron yang belum jalan (kembali ke langkah 1); bila tidak, lihat log (langkah 3).
5. `php artisan app:cek-jadwal --periksa` keluar dengan kode 1 untuk keadaan yang sama (belum pernah atau lebih dari 15 menit) dan 0 bila sehat; aman dipakai skrip pemantau. Tanpa `--periksa` kodenya selalu 0.

### Catatan `proc_open` (F-1): kenapa jadwal berjalan di dalam proses, dampaknya, dan cara memeriksa

- **Penyebab.** Di server produksi (cPanel) `proc_open` dimatikan untuk PHP CLI (terbukti saat deploy 15 Des: `composer install` gagal di `package:discover` dengan pesan "The Process class relies on proc_open, which is not available"). `$schedule->command()` menjalankan tiap command lewat Symfony Process, yang memakai `proc_open`. Akibatnya, sebelum F-1, `php artisan schedule:run` tidak bisa menjalankan satu pun command terjadwal: `payments:sync-pending`, `audit:prune-auth`, `activitylog:clean`, `auth:clear-resets`, dan semua command FMS. Pada uji dengan `proc_open` dimatikan (`-d disable_functions=proc_open`), kode lama bahkan tetap mencetak "DONE" dalam beberapa milidetik; galatnya hanya tercatat di `storage/logs`, sedangkan crontab membuang keluaran ke `/dev/null`. Itu sebabnya "cron ada" tidak cukup: buktikan dengan `app:cek-jadwal`.
- **Perbaikan.** Semua entri di `App\Console\Kernel` didaftarkan lewat `jadwalkan()`. Bila `proc_open` tersedia, perilaku sama seperti sebelumnya (satu proses PHP per command). Bila tidak, command dijalankan **di dalam proses `schedule:run` yang sama** lewat `Artisan::call`. Deteksinya otomatis dari php.ini; tidak ada konfigurasi atau env baru. Frekuensi, `withoutOverlapping`, dan `when()` tiap entri tidak berubah.
- **Dampak yang perlu diketahui.**
  - Command berjalan **berurutan dalam satu proses cron**, bukan paralel (tanpa `proc_open` tidak mungkin ada proses latar belakang; dengan `proc_open` pun kode ini tidak memakai `runInBackground`, jadi urutannya sama). Satu putaran bisa lebih dari semenit (anggaran `FMS_ANGGARAN_DETIK` 40 detik untuk pengirim sinkron dan 40 detik untuk pengirim email, ditambah command lain); putaran menit berikutnya tetap dimulai oleh cron dan command yang masih dipegang putaran sebelumnya dilewati oleh `withoutOverlapping` (kunci cache). Kunci dilepas bila command selesai, mengembalikan exit code bukan 0, atau melempar exception (`Event::finish()` berjalan di blok `finally`). Kunci TIDAK dilepas bila prosesnya mati mendadak: lihat butir galat fatal di bawah.
  - Satu command yang melempar galat tidak menghentikan command berikutnya di putaran yang sama: galat ditangkap dan dicatat di log hanya berupa nama command dan kelas galat (tanpa pesan, karena bisa memuat data peserta). Exit code bukan 0 dicatat sebagai peringatan (nama command dan kode saja).
  - Galat fatal PHP (kehabisan memori, `exit()`) di satu command mengakhiri **seluruh** putaran `schedule:run` menit itu: command lain yang jatuh tempo pada menit yang sama tidak jalan. Putaran menit berikutnya tetap dimulai cron, tetapi **kunci `withoutOverlapping` milik command yang mati tidak dilepas sampai kedaluwarsa** (30 menit untuk `payments:sync-pending`, `fms:periksa-status`, dan `fms:cocokkan-outbox`; 10 menit untuk `fms:kirim-outbox` dan `fms:kirim-email`). Selama itu command tersebut dilewati diam-diam tiap menit atau tiap putaran jadwalnya (`payments:sync-pending` kehilangan dua putaran, sekitar 20 menit; `app:cek-jadwal` menampilkan `Lolos filter: tidak` dan waktu terakhir berhasilnya menua), lalu bisa mati lagi bila penyebabnya belum diperbaiki. **Pemulihan:** perbaiki penyebabnya (mis. naikkan `memory_limit` CLI, lihat `storage/logs`), lalu lepas kunci yang menyangkut dengan `php artisan schedule:clear-cache` (hanya melepas kunci jadwal, tidak menyentuh cache lain) atau tunggu kedaluwarsanya. Exception biasa dan exit code bukan 0 TIDAK menyebabkan ini: kunci dilepas dan putaran berikutnya jalan. Pemulihan manual ini disahkan CEO pada 24 Des 2026 (usulan K4b (a)). Di mode process, galat fatal hanya mematikan proses anak command itu dan induknya melepas kuncinya, jadi dampak ini khusus mode in-process.
  - Memori dan waktu dipakai bersama sepanjang putaran: `fms:kirim-email` memuat PDF sampai 8 MB ke memori. `memory_limit` dan `max_execution_time` CLI (pertanyaan D15 nomor 7) berlaku untuk satu putaran penuh.
  - Entri jadwal baru di masa depan **wajib** lewat `jadwalkan()`; `$schedule->command()` langsung akan gagal diam-diam di produksi tanpa `proc_open`.
- **Cara memeriksa.** `php artisan app:cek-jadwal` (butir 3). Untuk melihat pengaturan PHP yang dipakai cron, jalankan dengan biner PHP yang sama: `php -r 'var_dump(function_exists("proc_open"), ini_get("disable_functions"));'`. Uji mode in-process di mesin yang punya `proc_open` dengan `php -d disable_functions=proc_open artisan schedule:run`, hanya di mesin yang dipasang dengan `composer install --no-dev` (pada mesin dengan paket dev, autoload `nunomaduro/collision` memuat `sebastian/version` yang menjalankan `git describe` lewat `proc_open` dan fatal sebelum aplikasi jalan; itu bukan bug F-1 dan tidak terjadi di produksi `--no-dev`).

### Efek yang diharapkan sesudah deploy

Di produksi tidak ada command terjadwal web utama yang pernah berjalan: cron `schedule:run` web utama belum pernah terpasang sebelum deploy 24 Des 2026 (log deploy), dan `proc_open` mati untuk PHP CLI (temuan 15 Des) akan menahan semuanya juga seandainya cron terpasang dengan kode lama. Cron dipasang bersamaan dengan kode F-1 (mode dalam-proses), jadi command terjadwal lama ikut **benar-benar berjalan untuk pertama kalinya** sejak 24 Des 2026 (lihat A-0.3 untuk prosedur dan verifikasi sesudah kejadiannya): `payments:sync-pending` (jaring pengaman webhook Midtrans, tiap 10 menit), `audit:prune-auth --days=180` dan `activitylog:clean --days=365 --force` (menghapus log lama; putaran pertama bisa menghapus banyak baris sekaligus, jadi pastikan backup butir 1), `auth:clear-resets invites` (token undangan kedaluwarsa), dan `fms:prune` (retensi FMS). Command FMS lain tetap tidak berjalan selama `FMS_ENABLED=false`.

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

**Era akrual (kontrak §17.6b skenario 19 sampai 28 dan §17.9).** Sebelum 2027-01-01 staging FMS berada di **era kas**. Uji staging web (G-W3, UAT #140) tidak punya tanggal tetap dan jalan setelah staging FMS tersedia; konfirmasi ke operator FMS apakah staging sudah di era akrual pada tanggal uji. Go-live (syarat #104, #122, #132) sepenuhnya di era akrual: aturan periode program berlaku untuk semua pembayaran yang dilaporkan (perlu verifikasi terhadap kontrak FMS). Bila staging belum di era akrual, operator FMS (pemegang akses basis data staging) menyalakan buku akrual khusus di staging dengan SQL di kontrak §17.9 (**hanya staging**, tidak pernah di produksi) dan mengembalikannya sesudah uji. Skenario yang dapat dipicu dari web:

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
| 18a, 18b | `capture` + `challenge` atau `deny` (K6) | Tidak dipicu dari sandbox: jalur webhook tidak pernah membukukan `capture` yang `challenge` atau `deny`, jadi kasus ini hanya terjangkau lewat "Bangun ulang & kirim" atau `fms:cocokkan-outbox` pada pembayaran yang sudah tercatat lunas lalu Midtrans kini menjawab `challenge` atau `deny`; dikunci tes otomatis `FmsFraudStatusTest`. Penolakan FMS atas skenario kontrak 18a dan 18b sendiri hanya dapat dipicu dengan curl kontrak §17.3 | Web **menahannya** (keputusan CEO K6, sesuai kontrak §7): `Perlu tindakan` dengan alasan lokal `FRAUD_BELUM_ACCEPT`, tanpa payload dan **tanpa permintaan ke FMS** (tidak ada entri di Pengecualian FMS). Admin web: periksa Midtrans; bila sudah `accept` atau `settlement`, super-admin **Bangun ulang & kirim**; bila tetap `deny` atau dibatalkan, koreksi status pesanan di web lalu **Tandai ditangani manual** (SOP butir 9). Bila FMS tetap menjawab `FRAUD_NOT_ACCEPTED` (misalnya pada uji curl), baris menjadi `Perlu tindakan` permanen: jaring pengaman, **Proses ulang** di FMS tidak membantu |
| (web) | `capture` tanpa `fraud_status` dari Midtrans | Tidak dipicu dari sandbox (Midtrans selalu mengirimnya untuk kartu); dikunci tes otomatis | Pembayaran tetap tercatat lunas di web, baris `Perlu tindakan` dengan `FRAUD_STATUS_TIDAK_DIKETAHUI`, **tidak dikirim**; **Bangun ulang & kirim** mengambil status dari Midtrans |
| 18e | Pengaman PKP | Administrator FMS mencentang PKP di Pajak > Ubah profil pajak (hanya staging), lalu bayar pesanan **baru** | `TAX_PROFILE_MISMATCH`, `Perlu tindakan` (satu permintaan, tanpa coba lagi otomatis); hapus centang PKP, Finance menekan **Proses ulang**, baris otomatis `SENT` dalam sampai 30 menit atau **Kirim ulang** (kunci `:r2`) mendapat 200. **Kembalikan profil ke non-PKP setelah uji** |

**Bukti webhook server Midtrans [resmi #105].** Prasyarat go-live: bukti di staging bahwa pembayaran tercatat oleh **webhook server Midtrans**, bukan hanya callback browser atau cron, disaksikan Administrator (Alfina Nur Atika). Hasil periksa kode apa adanya: endpoint webhook ada dan memeriksa tanda tangan; buku pembayaran **tidak** mencatat jalur pencatat, jadi buktinya diambil dari log aplikasi, Log Aktivitas, dan dasbor Midtrans.

**Prasyarat `LOG_LEVEL` (baca sebelum langkah 2).** Baris log `Midtrans notification diproses` ditulis dengan level `info` (`MidtransNotificationController`), sedangkan `.env.example` dan `docs/CHECKLIST-DEPLOY-FINAL.md` menetapkan `LOG_LEVEL=warning`, yang **tidak mencatat** baris level `info`. Pada staging yang `.env`-nya turunan `.env.example`, baris itu tidak akan pernah muncul walau webhook bekerja; tidak adanya baris itu **bukan** bukti webhook gagal. Cara yang disarankan: set `LOG_LEVEL=info` di `.env` staging dan jalankan `php artisan config:clear` (bila konfigurasi ter-cache, lanjutkan `php artisan config:cache`) **sebelum** langkah 2; sesudah bukti diambil, kembalikan ke `warning` dan ulangi perintah itu (jangan membiarkan `info` menyala, apalagi di produksi). Bila `LOG_LEVEL` tidak boleh diubah, bukti 3b dan 3c di bawah (tidak bergantung pada level log) menjadi bukti utama.

1. Di dasbor Midtrans sandbox, Settings > Payment > Notification URL = `https://<domain-staging>/api/payments/midtrans/notification` (Administrator memotret layarnya).
2. Buat pesanan di staging dan bayar lewat simulator sandbox, lalu **jangan kembali ke halaman situs** (tutup tab sebelum halaman sukses memanggil `POST /pay-success/...`, supaya callback browser tidak terjadi).
3. Dalam beberapa detik, kumpulkan tiga bukti untuk order itu:
   - **3a. Log aplikasi (hanya bila `LOG_LEVEL=info`, lihat prasyarat di atas):** di `storage/logs/laravel-*.log` harus ada baris `Midtrans notification diproses` untuk order itu dengan `result` = `paid` (hasil `paid`, bukan `already_paid`, berarti notifikasi itu sendiri yang mencatat pembayaran; cron `payments:sync-pending` baru berjalan tiap 10 menit).
   - **3b. Dasbor Midtrans (tidak bergantung pada level log):** riwayat **HTTP Notification** untuk transaksi itu menunjukkan pengiriman dengan jawaban 200. Administrator memotret layarnya.
   - **3c. Log Aktivitas (tidak bergantung pada level log):** jalankan kueri hanya-baca di bawah (ganti `ORDER_ID_UJI` dengan `order_id` pesanan uji). Harus ada satu baris `pembayaran_dicatat` dengan `ip_address` **terisi** dan `causer_id` **kosong**, dengan `dicatat_at` hanya beberapa detik setelah `dibayar_at`, dan `payment_synced_at` pesanan terisi. `ip_address` terisi menandakan pencatatan lewat permintaan web, bukan konsol (cron mencatat IP kosong, lihat A-0.3 butir (d)); karena tab sudah ditutup di langkah 2, permintaan web itu bukan callback browser peserta. Ini indikator kuat, bukan bukti tunggal: cocokkan dengan 3b.

   ```sql
   -- Bukti #105 (hanya baca): pencatatan pembayaran Midtrans untuk satu order uji.
   SELECT a.created_at AS dicatat_at, b.dibayar_at, a.ip_address, a.causer_id,
          p.order_id, p.status AS status_pesanan, p.payment_synced_at
   FROM activity_log a
   JOIN pembayaran_pesanan b ON b.id = a.subject_id
   JOIN pesan_programs p ON p.id = b.pesan_program_id
   WHERE a.event = 'pembayaran_dicatat'
     AND a.subject_type LIKE '%PembayaranPesanan'
     AND b.sumber = 'midtrans'
     AND p.order_id = 'ORDER_ID_UJI'
   ORDER BY a.created_at;
   ```
4. Pesanan tampil lunas di admin dan (dengan FMS menyala di staging) baris FMS muncul tanpa ada tindakan di browser peserta.
5. Ulangi dengan notifikasi yang tanda tangannya salah (curl ke endpoint dengan `signature_key` acak): harus dijawab 403 dan tidak mengubah pesanan.
6. Administrator mencatat tanggal, order, tangkapan layar dasbor (3b), hasil kueri (3c), dan potongan log (3a, bila `LOG_LEVEL=info` dipakai) sebagai bukti sebelum `FMS_ENABLED` dinyalakan di produksi.

Skenario khusus web (tidak ada di kontrak):

1. **Email peserta tidak sah:** pesanan uji beremail tidak sah (mis. 201 karakter) menjadi `Perlu tindakan` dengan `EMAIL_TIDAK_VALID` tanpa pernah memanggil FMS. Super-admin: **Perbaiki email peserta**, lalu **Bangun ulang & kirim**; baris hilang dari daftar setelah terbit. Pastikan admin biasa tidak melihat tombol itu dan mendapat 403 bila memanggil URL-nya langsung.
2. **Program belajar mandiri:** pembayaran terkirim **tanpa** jadwal (D14), dan email tidak menampilkan baris Jadwal. Pada go-live (era akrual) ini menjadi `PROGRAM_PERIOD_REQUIRED` (bagian 5).
3. **Void sebelum terkirim:** void pembayaran segera setelah settlement, sebelum menit berikutnya: baris `Diabaikan` (`PEMBAYARAN_DIBATALKAN`), tidak ada invoice.
4. **Peringatan D6:** void, refund, atau pelunasan manual pada pesanan yang sudah `Invoice terbit` memunculkan peringatan "FMS belum diberi tahu: hubungi Finance" di panel, dan tidak mengubah baris FMS.
5. **Email:** nyalakan `FMS_EMAIL_ENABLED=true` di staging, tunggu satu menit, periksa email ke alamat sendiri (lampiran PDF, tampilan ponsel, logo). Ulangi **Kirim ulang email** dan pastikan konfirmasi diminta bila email sudah pernah terkirim. Matikan SMTP sementara dan pastikan email `Mencoba lagi` sementara status FMS tetap `Invoice terbit`.
6. **Celah:** matikan `FMS_ENABLED`, lakukan pembayaran, nyalakan lagi: dalam satu jam `fms:cocokkan-outbox` membuat baris susulan yang terkirim ke FMS dan **tidak diemail**.
7. **Atomik:** webhook ganda dan callback browser untuk pesanan yang sama tetap menghasilkan satu baris `fms_outbox` dan satu invoice.
8. **Isi email F-3** (harus lulus sebelum `FMS_EMAIL_ENABLED=true` di produksi). Kirim satu invoice DP dan satu kwitansi LMS dan non-LMS ke kotak surat uji, lalu periksa: (a) sisa pembayaran dan batas pelunasan benar (tanggal mulai jadwal dikurangi `FMS_EMAIL_PELUNASAN_HARI` hari, bawaan 1; bunyinya "paling lambat {tanggal} (H-1 sebelum pelaksanaan diklat)", atau "(hari pelaksanaan diklat)" bila 0; "sebelum pelaksanaan diklat dimulai" untuk program tanpa jadwal atau self-paced atau batas yang sudah lewat); (b) tombol "Lunasi via WhatsApp" membuka chat admin dengan pesan "Halo Admin, saya {nama} ingin melunasi pembayaran program {judul} (No. {nomor})." terisi; (c) URL login LMS pada kwitansi program LMS dapat dibuka; (d) bagian `text/plain` memuat sisa, batas, dan tautan yang sama dengan HTML; (e) tidak ada kata "diskon" atau "promo" di kedua versi; (f) **teks dan tampilan 31 Des 2026**: subjek `Pendaftaran terkonfirmasi – {program} (Invoice|Kwitansi {nomor})`, judul "Pendaftaran Anda terkonfirmasi", baris "Status kepesertaan" benar (invoice DP: Terdaftar – menunggu pelunasan; kwitansi: Terkonfirmasi – lunas), **tidak ada** kalimat Uji Kompetensi pada email mana pun, logo di header dan footer termuat (butuh `APP_URL` https publik), alamat footer benar, serta tampilan di Gmail (web dan aplikasi), Outlook, dan ponsel, termasuk mode gelap; klaim keterbatasan Outlook dan mode gelap di bagian 6 adalah dugaan sampai diuji di klien itu.
9. **Email tersamar (F-4, R-3):** setelah "Perbaiki email peserta", buka Log Aktivitas: `email_lama` dan `email_baru` berbentuk `b***@domain` dan `email_diubah` bernilai `true`; tidak ada alamat utuh. Bila staging pernah menjalankan kode PR #66 lalu admin memakai "Perbaiki email peserta", baris Log Aktivitas lama berevent `fms_email_peserta_diperbaiki` masih memuat alamat utuh: hapus baris itu atau sunting propertinya sebelum go-live (produksi belum pernah menjalankan aksi ini karena FMS belum menyala).
10. **Galat program (F-2, R-8; opsional, sudah dikunci tes otomatis):** tidak ada tombol untuk memicunya. Hanya developer di staging yang dapat menyiapkan baris yang sengaja merusak pembangun atau penulisan riwayat; hasil yang diharapkan: baris lain di putaran yang sama tetap terkirim, baris rusak menjadi `NEEDS_ADMIN/GALAT_PROGRAM` setelah 3 putaran (sekitar 10 menit), tampil di halaman Sinkron FMS dengan badge sidebar +1, dan **Kirim ulang** sesudah penyebabnya diperbaiki mengirim baris itu dengan kunci baru dan hitungan mulai dari awal.
11. **Retensi (F-5, D8):** `php artisan fms:prune --dry-run` menghitung tanpa menulis; pada staging dengan baris `SENT` yang dibuat lebih dari 90 hari lalu, hanya baris status akhir (`SENT`, `DISMISSED`, `IGNORED`) yang payload-nya dihitung, dan baris `NEEDS_ADMIN` atau yang masih dikirim tidak pernah.

---

## 5. Peringatan era akrual dan waktu go-live (#104, #122, #132)

Berdasarkan pemetaan dampak buku akrual FMS (tahap sebelumnya; dasar angka tahun 2027). Waktu go-live **resmi (#104, #122, #132)** dan berupa syarat, bukan tanggal; ketetapan teknis jadwal dan pengakuan pendapatan **resmi (#115, #116)**; kebijakan pengakuan per produk tetap keputusan akuntan, dan penerimaan perlakuan ini sudah diputuskan CEO 24 Des 2026 (usulan K3 Opsi A).

- Buku akrual FMS dimulai **2027-01-01** (`accrualStartDate`). Invoice bertanggal pada atau sesudah itu **wajib punya periode pelaksanaan program** (`scheduleStart`/`scheduleEnd`); tanpa itu FMS menolak `PROGRAM_PERIOD_REQUIRED` (baris `Perlu tindakan`, permanen sampai diperbaiki). Web mengirim jadwal bila program berjadwal sah (D14); program **belajar mandiri** dikirim tanpa jadwal sehingga akan menjadi `PROGRAM_PERIOD_REQUIRED` di era akrual sampai Finance memutuskan kebijakan pengakuan pendapatan per produk (Admin atau Finance Manager FMS menandai produk `WEB-<id>` sebagai "diakui saat terbit", lalu **Proses ulang**). Itu keputusan akuntansi, bukan keputusan kode; **putuskan sebelum go-live** agar tidak membanjiri Pengecualian. Go-live jatuh sesudah buku akrual berjalan (#104), jadi seluruh invoice web berada di era akrual: SETIAP pesanan program self-paced (termasuk program kategori LMS yang dibuat webhook LMS, jadwal "Self-Paced") menjadi `PROGRAM_PERIOD_REQUIRED` sejak hari pertama go-live, kecuali (a) pengalihan e-learning murni ke checkout LMS (W-2) selesai sebelum go-live (W-2 **di luar cakupan** PR integrasi dan PR lanjutan; ditunda pemilik; belum dibangun), atau (b) Finance menandai produk `WEB-<id>` "diakui saat terbit". Produk `WEB-<id>` baru ada di FMS **setelah pesanan pertama program itu ditolak** (tidak dapat disiapkan lebih dulu; jawaban FMS atas audit web), jadi pesanan pertama tiap program tanpa jadwal tertahan di Pengecualian sampai Finance menandai produknya lalu menekan **Proses ulang**. Program BNSP tetap di web. Keputusan (b) milik Finance dan pemilik, bukan developer. CEO memutuskan pada 24 Des 2026 untuk menerima perlakuan ini tanpa kode (usulan K3 Opsi A): pesanan pertama tiap program tanpa jadwal tertahan sampai Finance menandai produknya, dan daftar program dari kueri K3 diserahkan ke Finance sebelum go-live (gerbang go-live, bagian 1).
- **Waktu go-live [resmi #104, #122, #132]:** setelah **tutup buku akrual Januari 2027 selesai** dan **PR #6 FMS terpasang di produksi**, dan hanya bila syarat #105, #107, dan #113 terpenuhi. Syarat, bukan tanggal; perkiraan awal Maret 2027 hanya perkiraan, bukan janji. Akun kas Midtrans dibuat dengan tanggal saldo awal **>= 1 Jan 2027**, di luar pembekuan 23 Des 2026 sampai 5 Jan 2027 (#104). Karena go-live jatuh sesudah buku akrual berjalan, semua invoice web berada di era akrual: **jadwal program wajib** (D14, #115 dan #116).
- Perubahan jadwal oleh web **setelah** invoice terbit tidak diteruskan (fase 2); Finance memakai "Ubah jadwal" di FMS.
- `PROGRAM_PERIOD_INVALID` (jadwal terbalik di web) diperbaiki dengan memperbaiki jadwal program di web lalu **Bangun ulang & kirim** (**Proses ulang** di FMS tidak membantu). `PROGRAM_PERIOD_REQUIRED` untuk program berjadwal diperbaiki dengan cara yang sama; untuk program tanpa jadwal Finance menandai produknya "diakui saat terbit" di FMS lalu menekan **Proses ulang**. `SETTLED_BY_CREDIT_NOTE` berarti invoice pesanan itu sudah punya nota kredit sehingga tidak ada sisa tagihan: Finance Manager membatalkan nota kredit bila keliru lalu **Proses ulang**; bila benar, uang peserta dikembalikan (refund) lalu baris ditandai **ditangani manual**. Ketiganya berhenti di `Perlu tindakan` sampai diperbaiki dan kirim ulang memakai kunci baru.

### Komunikasi ke Finance (kirim sebelum go-live)

Sampaikan secara tertulis: (1) mulai tanggal go-live (ditetapkan pemilik menurut syarat #132; Finance diberi tahu tertulis begitu tanggalnya ada) pembayaran peserta lewat web muncul otomatis di FMS sebagai invoice (DP) atau kwitansi (lunas) dan uangnya di akun "Midtrans (dalam penyelesaian)"; perlakuan pembayaran web antara 1 Jan 2027 dan tanggal go-live sudah diputuskan CEO 24 Des 2026 (usulan K2 Opsi 2 bersyarat): otomatis untuk bulan yang belum ditutup bila lima syarat K2 terkonfirmasi tertulis oleh tim FMS (jalur (a)), dan manual oleh Finance bila belum (jalur (b), bagian 3 butir 9); Finance diberi tahu tertulis jalur yang berlaku sebelum go-live, dan daftar program tanpa jadwal dari kueri K3 diserahkan bersamanya; (2) **di era akrual, laporan resmi adalah akrual**: uang yang masuk dari web **bukan pendapatan** sampai program berjalan (diakui bertahap menurut periode program; sebelum itu tercatat sebagai uang muka/liabilitas), sehingga laba kas dan laba akrual akan berbeda; (3) pelunasan manual, refund, void, dan pembatalan di web **tidak otomatis** sampai FMS, jadi admin web wajib memberi tahu Finance (SOP bagian 8); (4) kotak masuk **Pengecualian integrasi** di FMS harus dibersihkan tiap hari; (5) kontak bila web tidak menjawab: sertakan `X-Request-Id` dari panel.

---

## 6. Teks email peserta: disetujui pemilik 22 Des 2026 (keputusan D3 dan D7)

> **Status: disetujui** pemilik pada 22 Des 2026, dengan tambahan F-3 (sisa pembayaran dan cara pelunasan di invoice DP, langkah
> berikutnya di kwitansi, tanpa promosi atau diskon). Email memuat data keuangan peserta, jadi **`FMS_EMAIL_ENABLED` tetap `false`
> sampai uji staging lulus** dan dinyalakan sejak go-live (syarat #132; bagian 3, langkah D butir 10).
> **Diubah 31 Des 2026** (instruksi Developer Web utama, teks B1 dan B2 yang disetujui pemilik): email menjadi **"Pendaftaran Anda
> terkonfirmasi"** (judul, subjek, kalimat pembuka, dan baris "Status kepesertaan") dengan tata letak baru berlogo (lihat "Tata letak
> dan logo"). Sisa pembayaran, tombol WhatsApp, langkah berikutnya, kontak, alur pembayaran, outbox, dan PDF tidak berubah;
> `FMS_EMAIL_ENABLED` tetap `false`.
> **Diubah 1 Jan 2027 (keputusan CEO atas PR #80, tabel "Keputusan CEO 1 Jan 2027" di bawah):** tidak ada kalimat Uji Kompetensi;
> batas pelunasan di email DP berbunyi "paling lambat {tanggal} (H-1 sebelum pelaksanaan diklat)" (bawaan `FMS_EMAIL_PELUNASAN_HARI` 1,
> semula 7); alamat footer = alamat resmi Grha Trilogika.
> Teks ada di `resources/views/emails/fms/` (`layout`, `invoice-peserta`, `kwitansi-peserta`, `teks-peserta`, `partials/`) dan nilainya
> disusun di `App\Services\Fms\FmsEmailIsi`.

| Hal | Yang dipakai |
|---|---|
| Pengirim | `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` di `.env` (bawaan Laravel) |
| Reply-To | `CONTACT_EMAIL` (`config/contact.php`, bawaan `info@trilogikaedutama.id`) |
| BCC ke Finance | **Tidak ada** |
| Penerima | Alamat email pada pesanan **saat email dikirim** (jadi email yang sudah diperbaiki admin yang dipakai, bukan email lama pada data beku) |
| Kapan dikirim | Otomatis untuk **DP (INVOICE) dan pembayaran penuh (KWITANSI)** (D7), 1 sampai 3 menit setelah invoice tercatat di FMS (cron tiap menit, tanpa pengiriman segera: D9) |
| Pesanan lama / susulan | Baris susulan hasil `fms:cocokkan-outbox` **tidak pernah** diemail otomatis (`status_email = DILEWATI`); admin dapat memakai "Kirim ulang email" |
| Sakelar | `FMS_EMAIL_ENABLED` (bawaan `false`) |

### Subjek

- Invoice: `Pendaftaran terkonfirmasi – {judul program} (Invoice {nomor})`
- Kwitansi: `Pendaftaran terkonfirmasi – {judul program} (Kwitansi {nomor})`
- Nomor dokumen tidak terbaca: `Pendaftaran terkonfirmasi – {judul program}` (tanpa kurung).

Judul program dipotong 70 karakter di subjek (lalu "..."). Tanda pisah di subjek adalah tanda pisah panjang (U+2013).

### Isi templat INVOICE (B1, disetujui pemilik 31 Des 2026)

> **Pendaftaran Anda terkonfirmasi**
>
> Yth. {nama peserta},
>
> Terima kasih. Pembayaran DP Anda sudah kami terima dan tempat Anda di program **{judul program}** sudah kami catat.
> (Bila yang dibayar bukan DP, mis. FMS menerbitkan invoice untuk pembayaran penuh: "Pembayaran Anda sudah kami terima ..." tanpa kata DP.)
>
> | Rincian | |
> |---|---|
> | Program | {judul program} |
> | Jadwal | {tanggal mulai} sampai {tanggal selesai} (baris ini **hilang** untuk program belajar mandiri/self-paced) |
> | Status kepesertaan | **Terdaftar – menunggu pelunasan** (invoice DP yang masih punya sisa tagihan); **Terdaftar** untuk invoice lain (FMS masih invoice padahal web mencatat pembayaran penuh, atau sisa sudah 0) |
> | Nomor invoice | {nomor dari FMS} |
> | Jenis pembayaran | Pembayaran DP / Pembayaran Penuh |
> | Nominal pembayaran | Rp {nominal} |
> | Biaya layanan | Rp {biaya layanan} (baris ini dan "Total dibayar" hanya bila biaya layanan > 0) |
> | Total dibayar | Rp {nominal + biaya layanan} |
> | Tanggal pembayaran | {tanggal, jam} WIB |
>
> **Sisa pembayaran: Rp {sisa}**
> Mohon dilunasi paling lambat **{tanggal}** (H-1 sebelum pelaksanaan diklat).
> Untuk pelunasan, hubungi admin melalui WhatsApp: **[Lunasi via WhatsApp]**
> (blok sisa pembayaran ini hanya pada invoice DP yang pesanannya masih punya sisa, aturannya di bawah)
>
> Invoice terlampir pada email ini dalam format PDF. Mohon simpan sebagai arsip Anda.
>
> Bila ada data yang tidak sesuai atau Anda membutuhkan informasi lebih lanjut, silakan hubungi kami melalui:
> Email: {CONTACT_EMAIL} / WhatsApp: {nomor} / Telepon: {nomor}
>
> Salam, {nama aplikasi}

**Keputusan CEO 1 Jan 2027 atas PR #80** (spesifikasi: `docs/TUGAS-DEVELOPER-EMAIL-FMS-DAN-ALAMAT-RESMI.md` di branch `claude/epic-volta-mwvc1q`, belum ada di `main`):

| Butir | Keputusan |
|---|---|
| 1. Kalimat Uji Kompetensi | **Tidak perlu tampil sama sekali.** Kalimat, partial `uji-kompetensi`, `FmsEmailIsi::programBerujian()` dan propertinya dihapus; tidak ada kolom atau field baru di form program. Dijaga tes: frasa "Uji Kompetensi" tidak pernah muncul di email DP maupun kwitansi (HTML, teks polos, subjek, pratinjau), apa pun data program (termasuk `setifikasi = bnsp` dan skema terisi). Sebagai gantinya, batas pelunasan email DP berbunyi **H-1 sebelum pelaksanaan diklat** (butir di bawah). |
| 2. Penyimpangan dari teks B1 dan B2 | **Disetujui** apa adanya (paragraf "Penyimpangan" di bawah). |
| 3. Teks tambahan dari permintaan tampilan | **Disetujui** apa adanya (paragraf "Teks tambahan" di bawah). |
| 4. Alamat resmi | **Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291.** Bawaan `config/contact.php` (`CONTACT_ADDRESS`) sama persis dengan Kebijakan Privasi bagian 11 (dijaga tes). Penyeragaman di footer situs, halaman Kontak, profil lembaga, kop surat PDF, dan data SEO dikerjakan di PR terpisah (Bagian B). |

**Yang berubah di kode karena keputusan 1:** `FMS_EMAIL_PELUNASAN_HARI` bawaan **1** (semula 7; nilai 0 tetap sah = hari pelaksanaan), sehingga **baris `FMS_EMAIL_PELUNASAN_HARI=7` di `.env` produksi harus diubah menjadi 1 atau dihapus** (nilai di `.env` mengalahkan bawaan). Verifikasi sesudah `php artisan config:cache`: `php artisan config:show fms.email_pelunasan_hari` harus menjawab 1.

**Penyimpangan sadar dari teks B1 dan B2 (disetujui CEO 1 Jan 2027):** (1) baris **"Status kepesertaan"**: "Terdaftar – menunggu pelunasan" hanya untuk invoice DP yang masih punya sisa tagihan; invoice lain (mis. FMS menerbitkan invoice untuk pembayaran penuh, atau sisa sudah 0) memakai "Terdaftar", agar tidak bertentangan dengan angka di email; (2) kalimat pembuka menyebut **"Pembayaran DP Anda"** hanya bila pembayarannya DP, selain itu "Pembayaran Anda"; (3) baris **"Jenis pembayaran"** tidak diubah (tetap "Pembayaran DP" atau "Pembayaran Penuh", bukan "DP" atau "Lunas" seperti tabel B1 dan B2) karena di luar cakupan instruksi; (4) pada kwitansi untuk pembayaran berjenis DP (FMS yang menentukan lunas), "Jenis pembayaran: Pembayaran DP" tampil berdampingan dengan "Terkonfirmasi – lunas" (perilaku yang sudah diterima pemilik 24 Des 2026, F3-U3); (5) kalimat lampiran kini di bawah rincian, mengikuti urutan B1 dan B2.

**Teks tambahan dari permintaan tampilan (belum ada di B1 dan B2; disetujui CEO 1 Jan 2027):** label header "Konfirmasi kepesertaan", judul kartu "Rincian pendaftaran", "{nama aplikasi} Training Institute" di footer, kalimat footer "Email ini dikirim otomatis karena Anda mendaftar program di {nama aplikasi}. Dokumen resmi ada pada lampiran PDF.", hak cipta, tautan situs dan Kebijakan Privasi, serta teks pratinjau (preheader) di daftar kotak masuk.

Aturan blok sisa pembayaran (F-3a):

- **Kapan tampil:** dokumen INVOICE, pembayaran sumber berjenis DP, dan sisa tagihan pesanan lebih dari 0. Tidak tampil pada kwitansi, invoice pembayaran penuh, pesanan dibatalkan atau gratis, atau sisa 0 (lunas lewat pelunasan, kelebihan bayar, atau ditutup sebagai potongan).
- **Sisa** = angka resmi pesanan yang sama dengan daftar pendaftar (`PanelPembayaran::angkaDaftar`: total tagihan dikurangi total dibayar); tidak ada rumus baru. Angka dibaca saat email **disusun**, bukan saat DP dibayar: bila email tertunda (retry) dan admin sempat mencatat pelunasan, blok hilang; refund sebagian menaikkan sisa. Karena itu angka di email DP bisa berbeda dari angka pada PDF invoice DP yang dibuat FMS saat DP. Email **tidak** membaca `invoice.payable` dari FMS (kontrak v1.2 §9 butir 11 menyarankan `payable` untuk tampilan admin, bukan email): angka email mengikuti buku pembayaran web dan dapat berbeda dari FMS bila ada refund, nota kredit, atau "anggap lunas" (bagian 7, "Dua perilaku bawaan yang perlu diketahui operator").
- **Batas pelunasan** = tanggal mulai jadwal (tanggal kalender WIB) dikurangi `FMS_EMAIL_PELUNASAN_HARI` hari (bawaan **1**, keputusan CEO 1 Jan 2027; semula 7). Bunyinya *"Mohon dilunasi paling lambat **{tanggal}** (H-1 sebelum pelaksanaan diklat)."*; untuk 0 hari *"(hari pelaksanaan diklat)"*, untuk nilai lain *"(H-N sebelum pelaksanaan diklat)"*. Keterangan dalam kurung dihitung sekali di `FmsEmailIsi::keteranganBatas()` (tidak ditulis ulang di templat). Memakai teks *"sebelum pelaksanaan diklat dimulai"* (tanpa tanggal dan tanpa keterangan) bila program tanpa jadwal, jadwal belajar mandiri, atau batas itu sudah lewat dibanding hari ini (WIB) saat email disusun (batas yang jatuh hari ini masih berlaku). Teks yang sama dipakai juga bila kelas sebenarnya sudah berjalan (email terbit terlambat). Contoh: kelas mulai 9 Januari 2027, bawaan 1 hari: *"paling lambat 08 Januari 2027 (H-1 sebelum pelaksanaan diklat)"*.
- **Tombol WhatsApp** memakai `wa_url()` ke `CONTACT_WHATSAPP` dengan pesan terisi: *"Halo Admin, saya {nama} ingin melunasi pembayaran program {judul} (No. {nomor invoice})."* Nama dibatasi 60, judul 80, dan nomor 40 karakter, nilai di-encode satu kali. Bila nomor WhatsApp lembaga kosong, tombol hilang dan kalimatnya menjadi "Untuk pelunasan, silakan hubungi admin kami melalui kontak di bawah ini." (atau "...silakan hubungi admin kami." bila tidak ada kontak sama sekali).

### Isi templat KWITANSI (B2, disetujui pemilik 31 Des 2026)

Sama dengan invoice di atas (tanpa blok sisa pembayaran dan tanpa kalimat Uji Kompetensi, yang sejak keputusan CEO 1 Jan 2027 tidak ada di email mana pun), dengan perbedaan: kalimat kedua "Terima kasih. Pembayaran Anda sudah lunas dan kepesertaan Anda di program **{judul program}** sudah terkonfirmasi."; baris "Status kepesertaan" bernilai **Terkonfirmasi – lunas**; baris tabel "Nomor kwitansi"; kalimat lampiran "Kwitansi terlampir pada email ini dalam format PDF. Mohon simpan sebagai bukti pembayaran Anda." Setelah rincian ditambah blok **"Langkah berikutnya"** (F-3b, tidak berubah):

- **Program terhubung LMS** (`programs.lms_course_id` terisi): *"Akses kelas online Anda di {URL login LMS}. Bila belum punya password, cek email 'Atur password' dari LMS atau gunakan 'Lupa password'."* URL dari `LmsService::loginUrl()` (`LMS_LOGIN_URL`, atau `{asal LMS_API_URL}/login`) dan hanya bila berskema http/https tanpa user:password. Tanpa URL login, **seluruh blok (judulnya juga) hilang** dan peserta tidak mendapat teks pengganti.
- **Program lain:** *"Tim kami akan menghubungi Anda melalui WhatsApp sebelum kelas dimulai untuk informasi teknis."* ditambah tautan WhatsApp admin bila nomornya ada.
- Di bawah blok kontak ada satu baris *"Punya rekan yang butuh pelatihan serupa? Hubungi kami."* (hanya kwitansi, hanya bila ada kontak yang tampil).
- Blok ini mengikuti jenis dokumen dari FMS: tampil untuk setiap dokumen KWITANSI, walau (seharusnya tidak terjadi di fase 1) web masih mencatat sisa tagihan.

### Aturan isi (F-3c)

- **Tanpa promosi, diskon, atau banner** di invoice dan kwitansi; satu-satunya kalimat ajakan adalah baris "rekan" di atas. Rincian email tidak menampilkan potongan atau kode promo (hanya program, jadwal, nomor, jenis, nominal, biaya layanan, total, dan tanggal bayar). Pada pesanan berpromo, sisa mengikuti total tagihan setelah potongan. Dijaga tes: tidak ada kata "diskon" atau "promo" di kedua versi.
- Versi HTML dan `text/plain` memuat sisa, batas, dan tautan yang sama: semuanya dihitung sekali di `FmsEmailIsi`. Judul, kalimat pembuka, status kepesertaan, dan subjek juga dihitung di sana (`pembukaSebelumProgram`, `pembukaSesudahProgram`, `statusKepesertaan`, `subjek`).

### Tata letak dan logo (31 Des 2026)

Email memakai tata letak HTML sendiri, `resources/views/emails/fms/layout.blade.php` (tabel dengan gaya inline, lebar 600 px, satu kolom, tanpa JavaScript): garis aksen dan **logo** di header (`public/image/te-logo-email.png`: logo yang sama dengan `te-logo-1.png` tetapi berlatar putih buram, supaya tetap terbaca bila klien email memaksa mode gelap), banner judul bertanda centang, kartu "Rincian pendaftaran" dengan tanda status berwarna, blok sisa pembayaran (kuning) dengan tombol WhatsApp, blok "Langkah berikutnya" (hijau), kalimat lampiran dengan penanda PDF, kontak, dan **footer** gelap (logo abu-abu `te-logo-2.png`, nama lembaga, alamat, tautan situs dan Kebijakan Privasi, catatan email otomatis, hak cipta). Email dan telepon di blok kontak berupa tautan `mailto` dan `tel` (teks yang tampil tidak berubah); blok kontak seluruhnya hilang bila ketiga kontak kosong, supaya kalimat "hubungi kami melalui:" tidak menggantung. Tata letak ini **hanya untuk email FMS**: email Laravel lain (reset password, undangan) tetap memakai komponen Markdown bawaan dan tidak berubah. Teks pratinjau (preheader) tersembunyi tampil di daftar kotak masuk. Ukuran HTML sekitar 12 sampai 14 KB (batas pemotongan Gmail 102 KB); tes menjaga ukuran tetap di bawah 60 KB.

Dua prasyarat tampilan di produksi: (1) **`APP_URL` harus alamat publik https**, karena logo dimuat dari `APP_URL/image/te-logo-email.png` dan `te-logo-2.png` (bila gambar diblokir klien email, header tetap terbaca lewat teks alternatif); (2) alamat di footer dari `CONTACT_ADDRESS` (bawaan = alamat resmi: "Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291", sama dengan Kebijakan Privasi bagian 11, keputusan CEO 1 Jan 2027; kosong = baris alamat hilang; tidak perlu diisi di `.env` kecuali alamatnya berubah). Keterbatasan yang **diduga** dan belum diuji di klien aslinya (uji di staging, butir 8f): sudut membulat dan jarak antarblok dapat disederhanakan di Outlook desktop (mesin Word); klien yang memaksa mode gelap dapat membalik warna kartu putih dan teks.

### Prasyarat isi di produksi

Bila nilai berikut kosong, bagian terkait **hilang** dan email tetap terkirim (tidak ada galat):

| Variabel `.env` | Bila kosong |
|---|---|
| `CONTACT_WHATSAPP` (bawaan config `6285711196319`; format internasional tanpa `+`) | Tombol "Lunasi via WhatsApp" pada invoice DP dan tautan WhatsApp admin pada kwitansi program non-LMS hilang; kalimat pelunasan menunjuk ke kontak di bawah |
| `LMS_LOGIN_URL` atau `LMS_API_URL` | Blok "Langkah berikutnya" pada kwitansi program LMS hilang seluruhnya |
| `FMS_EMAIL_PELUNASAN_HARI` | Dibaca **1** (H-1). Hanya bilangan bulat 0 sampai 60 yang dipakai; nilai lain (kosong, pecahan, notasi ilmiah, negatif, teks) dibaca 1 tanpa galat dan tanpa pembulatan. Baris lama `=7` di `.env` produksi mengalahkan bawaan dan harus diubah atau dihapus |
| `CONTACT_EMAIL`, `CONTACT_PHONE` | Baris kontak yang bersangkutan hilang |
| `CONTACT_ADDRESS` (bawaan config: alamat resmi Grha Trilogika) | Baris alamat di footer hilang; footer tetap memuat nama lembaga dan tautan |
| `APP_URL` (alamat publik https) | Logo di header dan footer tidak termuat (alamat gambar mengikuti `APP_URL`) |

### Sengaja TIDAK ada di teks (agar tidak menjanjikan yang belum tentu benar)

Sertifikat, jadwal pengiriman materi, promosi, diskon, banner, dan potongan atau kode promo. Sisa tagihan, batas pelunasan, dan akses LMS hanya muncul pada kasus yang dijelaskan di atas. Angka yang tampil hanya yang sudah tercatat di web (nominal, biaya layanan, tanggal bayar, sisa pembayaran); isi resmi ada pada PDF dari FMS.

### Keamanan templat

Nama peserta dan judul program berasal dari pengguna/admin dan **di-escape** (`{{ }}`); templat email FMS adalah HTML Blade biasa (bukan
Markdown) sehingga tidak pernah diurai sebagai Markdown, dan nama seperti `[Klik](https://...)` tampil sebagai teks, bukan tautan di email resmi. Semua nilai dinamis melewati `satuBaris()` (yang juga membuang karakter pengatur arah tulisan seperti RLO), termasuk nomor invoice atau kwitansi dari FMS (dibatasi 60 karakter; pemisah baris Unicode dan karakter kontrol menjadi spasi). URL login LMS yang tidak aman (skema selain http/https, `user:password@`, spasi, kutip) tidak pernah ditampilkan. Alamat email peserta tidak ikut ke badan email maupun tautan WhatsApp. Dijaga tes `FmsEmailTest`, `FmsEmailIsiTest`, dan `FmsEmailTidakBocorTest`.

### Perilaku bawaan email: sebagian diterima CEO (24 Des 2026), sisanya belum diputuskan pemilik (boleh diubah; bukan bagian persetujuan 22 Des)

Pilihan developer yang tidak ditentukan spesifikasi dan mudah diubah: (1) program LMS tanpa URL login tidak mendapat teks pengganti; (2) batas pelunasan yang sudah lewat memakai "sebelum pelaksanaan diklat dimulai" (semula "sebelum kelas dimulai"; diubah CEO 1 Jan 2027) juga untuk kelas yang sudah berjalan; (3) sisa dibaca saat email disusun (bukan saat DP dibayar); (4) baris ajakan "rekan" hanya di kwitansi, tidak di invoice; (5) batas panjang pesan WhatsApp (60, 80, 40 karakter) dan rentang `FMS_EMAIL_PELUNASAN_HARI` 0 sampai 60.

**Diterima CEO pada 24 Des 2026** (nilai bawaan di Lampiran usulan, tanpa perubahan perilaku; kecuali F3-U2, yang teks penggantinya diubah CEO 1 Jan 2027 menjadi "sebelum pelaksanaan diklat dimulai"): butir (2) (F3-U2), butir (3) (F3-U1), butir (5) (F3-U4), dan F3-U3 (blok "Langkah berikutnya" tampil untuk setiap dokumen KWITANSI karena FMS yang menentukan lunas). Butir (1) dan (4) tidak termasuk Lampiran dan tetap pilihan developer yang belum diputuskan pemilik.

### Sebelum menyalakan email

1. Uji email staging lulus (bagian 4, skenario khusus web butir 5 dan 8).
2. SPF, DKIM, dan DMARC domain pengirim sudah benar; batas kirim email per jam di hosting diketahui (pertanyaan D15).
3. Uji ke alamat sendiri di staging: buat pembayaran uji, tunggu invoice tercatat, nyalakan `FMS_EMAIL_ENABLED=true`, jalankan
   `php artisan config:clear` (atau `config:cache`), tunggu satu menit, periksa email, lampiran PDF, dan tampilan di ponsel.
4. Pastikan `MAIL_MAILER`, `MAIL_HOST`, dan `MAIL_FROM_ADDRESS` produksi terisi (bawaan `.env.example` adalah contoh) dan `MAIL_MAILER` bukan `log`.
5. Pastikan `APP_URL` berisi alamat publik situs (https). Email dikirim dari command terjadwal (tanpa permintaan web), jadi alamat logo di
   header email diambil dari `APP_URL`; bila masih `http://localhost`, logo tidak tampil di email peserta.
6. Pastikan variabel di tabel "Prasyarat isi di produksi" terisi.
7. Setelah mengubah `.env`: `php artisan config:cache`.

Persetujuan teks email: **disetujui** pemilik pada 22 Des 2026 (D3 dan D7, dengan tambahan F-3).

---

## 7. UI admin: akses, perilaku, dan keputusan

### Akses per peran (keputusan D2: disetujui pemilik 22 Des 2026)

| Tindakan | admin | super-admin | Catatan |
|---|:--:|:--:|---|
| Melihat kolom FMS, filter, panel, halaman Sinkron FMS, badge | ya | ya | menu di grup **Pembayaran** |
| Kirim ulang (kunci idempotensi baru, data beku yang sama) | ya | ya | hanya bila data pengiriman sudah terbentuk |
| Kirim ulang email | ya | ya | wajib mencentang konfirmasi bila email sudah pernah terkirim |
| Bangun ulang & kirim (data dibangun dari data pesanan terkini) | tidak | ya | untuk baris yang datanya belum lolos (email tidak sah, jadwal, harga) |
| Tandai ditangani manual (alasan wajib, minimal 5 karakter) | tidak | ya | sinkron macet menjadi `DISMISSED`; email macet menjadi `DILEWATI`. Formulirnya (panel detail pesanan dan halaman Sinkron FMS) memuat peringatan tegas "Tindakan ini tidak bisa dibatalkan" (K-W4): tidak ada tombol atau rute "Buka kembali"; baris `DISMISSED` tidak bisa dikirim ulang atau dibangun ulang. Email berstatus `DILEWATI` masih bisa dikirim lewat "Kirim ulang email", jadi kalimat peringatan hanya mengklaim bahwa penandaan tidak bisa dicabut dan pengiriman otomatis berhenti |
| Perbaiki email peserta (D4) | tidak | ya | hanya mengubah email di pesanan itu; akun alumni/LMS tidak ikut berubah |

Wewenang diperiksa di route, Form Request, dan layanan `FmsPenanganan` (tiga lapis). Tombol yang pasti ditolak tidak ditampilkan.

### Perilaku yang perlu diketahui admin

- **Kolom FMS** di daftar pendaftar: `Menunggu kirim`, `Mencoba lagi`, `Invoice terbit`, `Perlu tindakan`, `Diabaikan`,
  `Ditangani manual`, atau `-` (gratis, manual, atau sebelum go-live). Lencana menaut ke panel di detail pesanan. Filter
  `?fms=perlu_tindakan` (juga `mencoba_lagi`, `menunggu`, `terkirim`) mengikuti pola `?ada_sisa=1`.
- **Perlu tindakan** = sinkron berhenti di `NEEDS_ADMIN` (termasuk alasan `GALAT_PROGRAM`, bagian 8), **atau** invoice sudah
  terbit tetapi email ke peserta berhenti di `NEEDS_ADMIN` (email tidak sah, SMTP gagal 8 kali, atau galat program berulang). Definisi
  ini satu untuk filter, halaman daftar, dan badge sidebar. Baris `FAILED_RETRYABLE` (termasuk `GALAT_PROGRAM_1` dan `GALAT_PROGRAM_2`) belum
  termasuk: masih dicoba otomatis.
- **Pemberitahuan (D10, disetujui 22 Des 2026):** hanya badge sidebar dan filter daftar. Tidak ada email atau
  WhatsApp otomatis ke admin pada fase 1.
- **Peringatan baca-saja (D6, disetujui 22 Des 2026):** pelunasan manual, refund, void, atau "anggap lunas" pada
  pesanan yang invoicenya sudah terbit **tidak diblokir** dan **tidak diteruskan ke FMS** (fase 1). Panel menampilkan peringatan
  "FMS belum diberi tahu: hubungi Finance". **SOP:** admin yang melakukan tindakan itu memberi tahu Finance agar invoice di FMS disesuaikan.
  Peringatan "Total tagihan pesanan berubah dari ..." dibaca dari payload beku, jadi **hilang setelah payload dikosongkan** (90 hari
  sejak dibuat, bagian 8); peringatan void, refund, dan pembayaran manual tidak memakai payload dan tetap tampil.
- **Memperbaiki email yang tidak sah (D4):** (1) super-admin memakai "Perbaiki email peserta"; (2) bila yang macet pengiriman ke FMS
  pilih "Bangun ulang & kirim", bila yang macet email ke peserta pilih "Kirim ulang email". Email lama dan baru dicatat di Log
  Aktivitas dalam bentuk **tersamar** (`b***@domain`), bukan alamat utuh (R-3, lihat di bawah).
- **Jendela sebelum `migrate`:** bila kode baru terpasang tetapi tabel `fms_outbox` belum ada, halaman admin tetap terbuka (kolom, menu,
  dan badge FMS disembunyikan), dan pencatatan pembayaran Midtrans tetap berjalan: kolom id/status transaksi Midtrans di
  `pembayaran_pesanan` hanya ditulis bila sudah ada, dan kegagalan outbox tidak pernah menahan uang. Namun id transaksi dari
  pembayaran yang dicatat selama jendela itu tidak tersimpan di buku (payload FMS tetap utuh karena hook membacanya dari objek
  transaksi), dan `fms:prune` harian gagal sampai tabelnya ada. **Jalankan `migrate` segera sesudah kode terpasang (urutan
  wajib repositori ini: migrate sebelum kode baru aktif), dan selalu sebelum menyalakan fitur.**

### Dua perilaku bawaan yang perlu diketahui operator (diharapkan, bukan galat)

**1. Pembayaran kartu `capture` tanpa `fraud_status`: lunas di web, tidak dikirim ke FMS. `capture` dengan `challenge` atau `deny` juga ditahan (K6).**

- **Asal (jalur uang, tidak diubah).** `MidtransPaymentService::apply` (ekspresi `$fraudStatus = (string) ($transaction->fraud_status ?? 'accept')`; dirujuk lewat nama method dan ekspresinya, bukan nomor baris yang bergeser tiap perubahan) membaca `fraud_status` yang **tidak ada atau `null`** sebagai `accept`, sehingga kartu `capture` seperti itu dinilai sah dan tercatat lunas (diperiksa lewat `payments:sync-pending` pada data uji: status menjadi `paid_full`). String kosong bukan `null`, jadi tidak dibaca `accept` dan pembayaran tetap menunggu. Bawaan lama ini sengaja tidak disentuh: jalur uang (`PembayaranService`, `MidtransPaymentService`, webhook, `EnrollmentController`) di luar cakupan integrasi FMS, dan mengubahnya adalah keputusan produk.
- **Akibat.** FMS v1.2 menolak `capture` tanpa `fraudStatus = accept` (`422 FRAUD_NOT_ACCEPTED`, permanen) dan tidak menganggap "tanpa kabar" sebagai `accept`. Karena itu web tidak mengirim dan tidak menebak: baris outbox menjadi `NEEDS_ADMIN` dengan alasan lokal `FRAUD_STATUS_TIDAK_DIKETAHUI`, tanpa payload dan tanpa panggilan ke FMS. **Peserta tidak terdampak** (sudah lunas di web); yang tertunda hanya invoice atau kwitansi di FMS dan emailnya. Kasus ini diperkirakan jarang (sandbox Midtrans selalu mengirim `fraud_status` untuk kartu) tetapi tidak dapat dikecualikan. Transfer bank dan QRIS (`settlement`) tidak terdampak. Tampil di Perlu tindakan, badge sidebar, dan filter `?fms=perlu_tindakan`.
- **`capture` dengan fraud status `challenge` atau `deny` (keputusan CEO K6, 24 Des 2026).** Kontrak FMS §7 meminta web tidak mengirim `capture` yang belum `accept`, jadi web menahannya seperti kasus tidak diketahui: baris `NEEDS_ADMIN` dengan alasan lokal `FRAUD_BELUM_ACCEPT`, tanpa payload dan tanpa permintaan ke FMS. Tidak ada entri di Pengecualian FMS; hanya halaman Sinkron FMS, badge sidebar, dan filter di web yang menampilkannya. Jalur webhook tidak pernah membukukan `capture` yang `challenge` atau `deny`, jadi kasus ini hanya terjangkau lewat **Bangun ulang & kirim** atau `fms:cocokkan-outbox` pada pembayaran yang sudah tercatat lunas (misalnya `capture` tanpa `fraud_status`, butir pertama di atas), lalu Midtrans kini menjawab `challenge` atau `deny`. Untuk `deny`, **status lunas di web perlu dikoreksi admin**; web tidak mengoreksinya otomatis. Langkahnya di SOP butir 9. FMS yang menjawab `422 FRAUD_NOT_ACCEPTED` tetap menjadi `NEEDS_ADMIN` permanen, kini sebagai jaring pengaman.
- **Pemulihan** (diverifikasi di `FmsKirimUlang`, `FmsOutboxService::bangunHasil`, dan tes `FmsFraudStatusTest`): (1) periksa transaksi di dasbor Midtrans (status kartu `capture`, kolom Fraud status); (2) **super-admin** menekan **Bangun ulang & kirim**: web memanggil API Midtrans server ke server (`MidtransPaymentService::fetchStatus`) dan memakai `fraud_status` dari jawabannya, tidak pernah menebak; (3) hasilnya: `accept` dikirim sebagai `capture` + `fraudStatus: accept` dengan kunci baru (`:r2`) dan menjadi `Invoice terbit` dalam 1 sampai 3 menit; `challenge` atau `deny` ditahan lagi dengan `FRAUD_BELUM_ACCEPT` (nol permintaan ke FMS dan tidak ada kunci yang terbuang; SOP butir 9); bila Midtrans tetap tidak mengirim `fraud_status` atau menjawab 404, baris tetap `FRAUD_STATUS_TIDAK_DIKETAHUI` dan tidak ada kunci yang terbuang, jadi boleh diulang nanti; bila **Midtrans tidak menjawab** (jaringan putus, batas waktu, HTTP 5xx), aksi ditolak dengan pesan *"Midtrans tidak menjawab saat mengambil status transaksi, jadi pembayaran ini belum dapat dibangun ulang. Baris tidak diubah; coba lagi beberapa saat lagi."* dan baris **tidak diubah sama sekali** (PR perbaikan `ambilTransaksiMidtrans`; butir 14 di bagian 11). **Pesan penolakan "Bangun ulang & kirim" (diperbaiki bersama K6 di PR #67).** Bila bangun ulang ditolak karena alasan yang ditentukan Midtrans, yaitu `FRAUD_BELUM_ACCEPT` atau `FRAUD_STATUS_TIDAK_DIKETAHUI`, pesan yang tampil kepada super-admin adalah pesan baris alasannya (untuk `FRAUD_STATUS_TIDAK_DIKETAHUI` berakhir "Bangun ulang akan mengambil statusnya dari Midtrans.") yang disusul akhiran *"Keputusan ada di Midtrans, bukan pada data web: periksa transaksinya di dasbor Midtrans, lalu coba lagi setelah statusnya berubah."* Akhiran umum *"Perbaiki datanya lalu coba lagi."* **tidak lagi dipakai** untuk dua alasan ini: tidak ada data web yang dapat diperbaiki, dan kalimat itu semula melingkar (bangun ulang baru saja dijalankan). Akhiran umum itu tetap dipakai untuk alasan lain yang memang bersumber dari data web (mis. email atau nama tidak sah). Maknanya: untuk `FRAUD_STATUS_TIDAK_DIKETAHUI`, Midtrans menjawab tanpa `fraud_status` (atau menjawab 404; gangguan Midtrans sesaat tidak lagi menimpa alasan baris, melainkan ditolak dengan pesan tersendiri di atas); untuk `FRAUD_BELUM_ACCEPT`, Midtrans masih menjawab `challenge` atau `deny`. Pesan penolakan hanya tampil sebagai notifikasi dan tidak disimpan; panel baris memakai teks katalog `FmsAlasan`.
- **Yang bukan jalur pemulihan.** "Kirim ulang" biasa (baris tanpa payload ditolak dan menunjuk "Bangun ulang & kirim"; admin biasa tidak punya aksi bangun ulang) dan "Proses ulang" di FMS (tidak ada penolakan FMS untuk diproses ulang). **`fms:cocokkan-outbox` juga bukan jalur pemulihan baris ini:** pencocok hanya membuat baris untuk pembayaran yang **belum punya baris** outbox (anti-join `fms_outbox`) dan tidak pernah menyentuh baris `NEEDS_ADMIN` yang sudah ada. Untuk kartu `capture` yang terlewat hook (belum punya baris), pencocok mengambil `fraud_status` dari API Midtrans: `accept` menjadi `PENDING` (tanpa email), tidak diketahui menjadi `NEEDS_ADMIN/FRAUD_STATUS_TIDAK_DIKETAHUI`, dan `challenge` atau `deny` menjadi `NEEDS_ADMIN/FRAUD_BELUM_ACCEPT` (tanpa permintaan ke FMS). **Gangguan sesaat tidak lagi menghasilkan baris manual.** Bila API Midtrans **tidak menjawab** (jaringan, batas waktu, HTTP 5xx, kunci ditolak) pada putaran pencocok itu, baris **tidak dibuat** dan pembayaran itu dicoba lagi pada putaran berikutnya (hitungan `tertunda=N` di keluaran). Hanya jawaban pasti Midtrans 404 yang membuat baris `NEEDS_ADMIN/FRAUD_STATUS_TIDAK_DIKETAHUI` yang tidak dikunjungi lagi (anti-join dan UNIQUE), dengan pemulihan satu klik "Bangun ulang & kirim" super-admin per baris. Rincian dan batasannya di butir 14 di bagian 11, sisa risiko nomor 2.

**2. "Sisa pembayaran" di email invoice DP mengikuti buku pembayaran web, bukan FMS.**

- Angkanya `PanelPembayaran::angkaDaftar` (`total_tagihan` dikurangi `total_dibayar`; sama dengan kolom daftar pendaftar dan ekspor), dibaca saat email **disusun** (`FmsEmailIsi::sisaTagihan`). Email tidak membaca `invoice.payable` dari FMS. Kontrak FMS v1.2 §9 butir 11 menyarankan `invoice.payable` untuk **tampilan admin**; untuk email, keadaan sekarang **diterima** dan tidak diubah (sesuai instruksi perbaikan 23 Des 2026 yang disusun sesi audit atas permintaan CEO; dokumennya tidak ada di repositori).
- Karena itu angka di email dapat **berbeda dari FMS** bila ada: **refund** (web menaikkan sisa; FMS belum diberi tahu, fase 2), **nota kredit** di FMS (FMS mengurangi `payable`; web tidak tahu), atau pelunasan manual, void, dan **"anggap lunas"** di web (buku web berubah, blok sisa bisa hilang atau berganti; FMS belum diberi tahu, D6). Angka email bukan angka akuntansi: untuk tagihan resmi rujukannya invoice di FMS (PDF terlampir).

### Log Aktivitas (5 event baru) dan email tersamar (R-3)

`fms_kirim_ulang` (Sinkron FMS dikirim ulang), `fms_payload_dibangun_ulang` (Data sinkron FMS dibangun ulang),
`fms_ditandai_selesai` (Sinkron FMS ditandai ditangani manual), `fms_email_dikirim_ulang` (Email invoice FMS dikirim ulang),
`fms_email_peserta_diperbaiki` (Email peserta diperbaiki). Properti memuat uuid pesanan, id event, status sebelumnya, dan alasan
penanganan; **tidak** memuat rahasia, tanda tangan, maupun isi PDF. Objek baris FMS tampil hanya sebagai `FmsOutbox #id`.

**Email peserta di Log Aktivitas disamarkan** (keputusan pemilik R-3, 22 Des 2026). Log Aktivitas adalah tabel `activity_log` (repositori
ini tidak punya tabel `audit_logs`).

- Event `fms_email_peserta_diperbaiki` mencatat `email_lama` dan `email_baru` dalam bentuk tersamar (`App\Support\EmailSamar`, pola yang
  sama dengan `NikSamar`): huruf pertama bagian lokal, tiga bintang, `@`, lalu domain apa adanya. Contoh: `budi.santoso@gmail.com`
  menjadi `b***@gmail.com`; `a@x.id` menjadi `a***@x.id`. Alamat kosong atau tidak sah dicatat `-`.
- Properti `email_diubah` selalu `true`: dua alamat berbeda bisa tersamar menjadi bentuk yang sama, jadi bentuk tersamar saja tidak
  membuktikan bahwa alamat berganti.
- Alasan yang diketik admin pada "Tandai ditangani manual" juga disamarkan di Log Aktivitas (setiap alamat email di dalam teks diganti
  bentuk tersamarnya). Teks asli ketikan admin tetap tersimpan di kolom `catatan_penanganan` baris outbox, tampil di panel admin, dan
  tidak ikut dipangkas `fms:prune`. **SOP:** jangan menulis email atau data pribadi peserta di kolom alasan bila tidak perlu.
- Alamat utuh hanya ada di tiga tempat: kolom `pesan_programs.email` (datanya sendiri), payload beku `fms_outbox.payload` (dikosongkan
  `fms:prune`, bagian 8), dan email yang dikirim ke peserta (serta `catatan_penanganan` bila admin mengetiknya sendiri). Tidak ada di
  `activity_log`, `fms_outbox_percobaan`, kolom teks `fms_outbox` selain `catatan_penanganan`, pesan sukses atau penolakan di panel, maupun
  `laravel.log`, termasuk bila penulisan database aksi admin gagal (deadlock, lock wait timeout, koneksi putus): `FmsPenanganan` melempar
  ulang galat tanpa SQL dan nilai bind (hanya jenis pengecualian dan SQLSTATE; juga untuk `DeadlockException` dan `LostConnectionException`; pada "Perbaiki email peserta", "Kirim ulang",
  "Bangun ulang & kirim", dan "Tandai ditangani manual"), bukan `QueryException` yang membawa alamat atau seluruh payload ke log.
  Dijaga tes `FmsEmailTidakBocorTest` (semua aksi admin dan semua pengirim, jalur sukses dan gagal, termasuk galat SMTP,
  RFC, jaringan, dan galat program yang pesannya memuat alamat; kolom teks `fms_outbox` yang ditimpa langkah berikutnya dipotret
  sesudah setiap langkah, jadi kebocoran sesaat di `email_pesan_terakhir` pun tertangkap).
- Batas yang tidak bisa dijaga kode FMS: `MAIL_MAILER=log` menulis seluruh email ke `laravel.log` (bagian 2).
- Prinsip privasi lain tetap: log aplikasi hanya memuat uuid pesanan, id buku, status HTTP, `reason`, `X-Request-Id`, durasi, dan nama
  kelas galat; tidak pernah rahasia, badan, nama, atau email.

---

## 8. Operasional harian

### Status yang akan terlihat

| `status_sinkron` | Arti | Perlu orang? |
|---|---|:--:|
| `PENDING`, `SENDING` | Menunggu atau sedang dikirim (maksimal beberapa menit) | tidak |
| `FAILED_RETRYABLE` | Gangguan sementara (jaringan, FMS sibuk); dicoba lagi otomatis hingga 7 hari. Juga galat program ke-1 dan ke-2 pada baris itu (alasan `GALAT_PROGRAM_1` atau `GALAT_PROGRAM_2`), dicoba lagi 5 menit kemudian | tidak |
| `SENT` | Invoice atau kwitansi sudah tercatat di FMS | tidak |
| `NEEDS_ADMIN` | Ditolak permanen, data tidak lolos, atau galat program 3 kali berturut-turut (`GALAT_PROGRAM`); alasan dan siapa yang memperbaiki tampil di panel | **ya** |
| `IGNORED` | Sengaja tidak dikirim: `BEFORE_GO_LIVE`, atau pembayaran sumber di-void atau di-refund penuh sebelum terkirim | tidak (periksa bila tak terduga) |
| `DISMISSED` | Ditandai ditangani manual oleh super-admin (alasan tercatat) | tidak |

Status email (`status_email`): kosong (belum relevan atau sakelar email mati), `PENDING`, `SENDING`, `SENT`, `FAILED_RETRYABLE`, `NEEDS_ADMIN` (email tidak sah, SMTP gagal 8 kali, atau galat program 3 kali berturut-turut), `DILEWATI`.

### SOP admin

1. Pagi hari: buka **Pembayaran > Sinkron FMS** (atau lihat badge sidebar). Kosong = tidak ada yang perlu dilakukan.
2. Per baris, baca **alasan** dan **siapa yang memperbaiki** di panel:
   - **FMS** (mis. `ACCOUNT_NOT_CONFIGURED`, `NUMBERING_NOT_CONFIRMED`, `BOOKS_CLOSED`, `ACCOUNT_OPENING_DATE`, `INVOICE_NUMBER_COLLISION`, `SETTLED_BY_CREDIT_NOTE`, `CLIENT_INACTIVE`, **`TAX_PROFILE_MISMATCH`**): Finance atau Administrator memperbaikinya di FMS lalu menekan **Proses ulang** di Pengecualian integrasi. Web memeriksa tiap 30 menit dan menandai `SENT` sendiri; atau tekan **Kirim ulang**. `TAX_PROFILE_MISMATCH` berarti profil pajak FMS tercentang PKP: Administrator FMS memeriksa Pajak > Ubah profil pajak (lembaga non-PKP, #110); bila lembaga memang PKP, hentikan pengiriman, tangani pesanan manual lalu **Tandai ditangani manual**, dan minta keputusan baru (integrasi belum mendukung PPN).
   - **Web** (mis. `EMAIL_TIDAK_VALID`, `NAMA_TIDAK_VALID`, `DATA_TIDAK_LENGKAP`, `HARGA_TIDAK_VALID`, `PRICE_MISMATCH`, `PROGRAM_PERIOD_INVALID`, `PAYLOAD_RUSAK`): perbaiki datanya (email lewat **Perbaiki email peserta**), lalu **Bangun ulang & kirim** (super-admin). **`FRAUD_STATUS_TIDAK_DIKETAHUI`** (kartu `capture` yang fraud status-nya tidak diketahui, tidak dikirim; perilaku yang diharapkan, lihat butir 7), **`FRAUD_BELUM_ACCEPT`** (kartu `capture` dengan fraud status `challenge` atau `deny`, ditahan dan tidak dikirim; perilaku yang diharapkan, lihat butir 9), dan **`FRAUD_NOT_ACCEPTED`** (FMS menolak `capture` yang bukan `accept`; sejak K6 hanya jaring pengaman dan seharusnya tidak muncul lagi): jangan dicatat manual dulu; periksa transaksinya di dasbor Midtrans. Bila sudah `accept` atau `settlement`, super-admin memilih **Bangun ulang & kirim** (web mengambil status terbaru dari Midtrans). **Proses ulang** di FMS tidak membantu untuk `FRAUD_NOT_ACCEPTED`. Bila Midtrans menolak (`deny`) atau pembayaran batal: untuk `FRAUD_BELUM_ACCEPT` tidak ada entri di FMS, jadi admin mengoreksi status pesanan di web lalu super-admin **Tandai ditangani manual** (butir 9); untuk `FRAUD_NOT_ACCEPTED`, Finance menekan **Tandai selesai** di FMS dan super-admin **Tandai ditangani manual** di web (alasan wajib). `PROGRAM_PERIOD_REQUIRED` bisa diperbaiki di web (jadwal program berjadwal, lalu **Bangun ulang & kirim**) atau di FMS (program tanpa jadwal: produk ditandai "diakui saat terbit", lalu **Proses ulang**). Untuk `REGISTRATION_MISMATCH`, `KIND_MISMATCH`, `PAID_AT_IN_FUTURE`, dan `RETRY_HABIS` data yang dikirim sudah benar (tidak perlu dibangun ulang): periksa penyebabnya (data pesanan di web, jam server, atau gangguan FMS yang sudah pulih), lalu **Kirim ulang**; bila data web memang benar dan FMS berbeda pendapat, Finance menanganinya manual.
   - **Manual** (mis. `OVERPAYMENT`, `INVOICE_CANCELLED`, `KIND_NOT_SUPPORTED`, `JENIS_TIDAK_DIDUKUNG`; `PEMBAYARAN_DIBATALKAN` dan `PEMBAYARAN_DIREFUND` pada baris `Diabaikan` hanya informasi): Finance menangani di luar jalur otomatis; setelah itu super-admin **Tandai ditangani manual** dengan alasan.
   - **Teknis** (`RESPONS_TIDAK_DIKENAL`, `KUNCI_TIDAK_VALID`, `ID_TIDAK_VALID`, `EXTERNAL_ID_REUSED`, `VALIDATION` tanpa alasan): kemungkinan bug; laporkan ke pengembang bersama `X-Request-Id` dari panel. Untuk **`GALAT_PROGRAM`** (galat program berulang, bagian di bawah): jangan menekan Kirim ulang dulu. Laporkan ke developer bersama uuid pesanan dan waktu kejadian dari panel; **setelah developer memperbaiki**, tekan **Kirim ulang** (atau **Kirim ulang email** untuk email yang macet).
3. Pembayaran yang di-void, di-refund, dilunasi manual, atau "anggap lunas" **sesudah** invoice terbit: **beri tahu Finance** (D6). Web tidak melakukannya otomatis.
4. Peserta mengaku tidak menerima email: periksa panel (status email), pastikan alamat benar (**Perbaiki email peserta** bila salah), lalu **Kirim ulang email**.
5. **Jangan membiarkan baris menumpuk di Perlu tindakan.** Payload beku baris `NEEDS_ADMIN` memuat nama, email, dan telepon peserta dan **tidak pernah dipangkas** sampai baris itu ditangani (bagian "Retensi" di bawah), jadi baris yang dibiarkan berbulan-bulan berarti data pribadi tertahan selama itu. Penanggungnya admin yang menjalankan SOP harian (butir 1): **tangani** (perbaiki penyebabnya lalu Kirim ulang atau Bangun ulang & kirim sampai `Invoice terbit`) atau **tandai ditangani manual** bila sudah selesai di luar jalur otomatis (hanya super-admin, tidak bisa dibatalkan; admin biasa meneruskan baris itu ke super-admin, atau ke Finance atau developer sesuai "siapa yang memperbaiki"). Setelah ditangani, payload dipangkas 90 hari kemudian.
6. Alasan pada "Tandai ditangani manual" tidak boleh memuat email atau data pribadi peserta bila tidak perlu: teksnya tersimpan apa adanya di `catatan_penanganan` dan tidak dipangkas (di Log Aktivitas alamat email di dalamnya disamarkan).
7. **`FRAUD_STATUS_TIDAK_DIKETAHUI` adalah perilaku yang diharapkan, bukan data rusak.** Kartu `capture` yang `fraud_status`-nya tidak ada dari Midtrans tercatat **lunas di web** (bawaan lama jalur uang, tidak diubah), tetapi tidak dikirim ke FMS sampai `fraud_status` terbukti dari Midtrans. Peserta sudah lunas; hanya invoice atau kwitansi di FMS yang tertunda. Langkah: (1) **jangan** "Tandai ditangani manual" dulu; (2) periksa transaksinya di dasbor Midtrans (status `capture`, Fraud status); (3) **super-admin** menekan **Bangun ulang & kirim** (admin biasa meneruskan baris itu ke super-admin): web mengambil `fraud_status` terbaru dari API Midtrans dan, bila `accept`, mengirimnya; (4) bila baris tetap `FRAUD_STATUS_TIDAK_DIKETAHUI`, ulangi nanti (penolakannya berakhir *"Keputusan ada di Midtrans, bukan pada data web: periksa transaksinya di dasbor Midtrans, lalu coba lagi setelah statusnya berubah."* bukan kesalahan data web); bila penolakannya *"Midtrans tidak menjawab saat mengambil status transaksi ... coba lagi beberapa saat lagi."* itu gangguan sementara, bukan kesalahan data: barisnya tidak diubah, jadi tunggu beberapa menit lalu ulangi, dan laporkan ke developer bersama waktu kejadian bila terus berulang; bila tetap, laporkan ke developer bersama uuid pesanan, dan bila Midtrans memastikan uang sudah masuk, Finance mencatatnya manual di FMS lalu super-admin **Tandai ditangani manual** (alasan wajib, tanpa data pribadi). "Kirim ulang" biasa, "Proses ulang" di FMS, dan `fms:cocokkan-outbox` **tidak** memulihkan baris ini. Rincian di bagian 7. Kartu `capture` dengan `challenge` atau `deny` mengikuti butir 9.
8. **Pertanyaan "mengapa Sisa pembayaran di email berbeda dari invoice atau FMS".** Angka di email invoice DP dihitung dari buku pembayaran web (angka yang sama dengan daftar pendaftar), bukan dari `invoice.payable` FMS, dan dapat berbeda dari FMS bila ada refund, nota kredit, atau "anggap lunas". Periksa panel pembayaran pesanan di web; untuk tagihan resmi minta Finance memeriksa invoice di FMS; jangan menjanjikan angka email sebagai angka akuntansi. Refund, void, pelunasan manual, dan "anggap lunas" tetap harus diberitahukan ke Finance (butir 3).
9. **`FRAUD_BELUM_ACCEPT` adalah perilaku yang diharapkan (keputusan CEO K6, 24 Des 2026), bukan data rusak.** Kartu `capture` yang `fraud_status`-nya `challenge` atau `deny` di Midtrans **ditahan**: baris `NEEDS_ADMIN`, tanpa payload, tanpa permintaan ke FMS (kontrak FMS §7 hanya menerima `capture` bila `accept`), dan tidak ada entri di Pengecualian FMS; hanya halaman Sinkron FMS, badge sidebar, dan filter `?fms=perlu_tindakan` di web yang menampilkannya. Teks alasannya (kata-kata persis dari `FmsPayloadBuilder` dan `FmsAlasan`; ada tiga, dan hanya yang pertama sama dengan teks keputusan CEO): (a) **"Pesan terakhir" untuk `challenge`**: *"Pembayaran kartu ini berstatus "capture" dengan fraud_status "challenge" di Midtrans, sehingga belum sah untuk diterbitkan invoice (kontrak FMS hanya menerima "accept"). Web menahannya dan tidak mengirim ke FMS. Periksa transaksinya di dasbor Midtrans. Bila Midtrans sudah mengubahnya menjadi accept atau settlement, super-admin memilih "Bangun ulang & kirim". Bila tetap deny atau dibatalkan, pembayaran ini tidak sah: koreksi status pesanan di web dan tandai ditangani manual."* (b) **"Pesan terakhir" untuk `deny`** sedikit berbeda: kalimat pembukanya sama (kecuali nilai `fraud_status`-nya), lalu ditambah *"Status lunas di web perlu dikoreksi admin; web tidak mengoreksinya otomatis."* dan penutupnya diringkas agar muat di kolom 500 karakter: *"Periksa transaksinya di dasbor Midtrans. Bila sudah accept atau settlement, super-admin memilih "Bangun ulang & kirim"; bila tetap deny atau dibatalkan, koreksi status pesanan lalu tandai ditangani manual."* (c) **penjelasan "Alasan"** (teks katalog `FmsAlasan`) adalah ringkasan umum untuk keduanya: menyebut `fraud_status` *"challenge" atau "deny"* dan menutup dengan *"... pembayaran ini tidak sah: status lunas di web perlu dikoreksi admin (tidak otomatis), lalu tandai ditangani manual."* Panel detail pesanan menampilkan (c) lalu (a) atau (b); **daftar Sinkron FMS hanya menampilkan (c)**, jadi untuk mengetahui apakah barisnya `challenge` atau `deny` (tindakannya berbeda) buka detail pesanan atau lihat Fraud status di dasbor Midtrans (batasan tampilan yang diketahui, bukan kesalahan data). Langkah: (1) **jangan** "Tandai ditangani manual" dulu; (2) periksa transaksinya di dasbor Midtrans (status `capture`, Fraud status); (3) bila sudah `accept` atau `settlement`, **super-admin** menekan **Bangun ulang & kirim** (admin biasa meneruskan baris itu ke super-admin): web mengambil status terbaru dari Midtrans dan mengirimnya bila `accept`; (4) bila masih `challenge`, Midtrans yang memutuskan: biarkan barisnya dan periksa lagi nanti (bila **Bangun ulang & kirim** sudah telanjur ditekan, penolakannya berakhir *"Keputusan ada di Midtrans, bukan pada data web: periksa transaksinya di dasbor Midtrans, lalu coba lagi setelah statusnya berubah."* itu bukan kesalahan data web dan tidak ada yang perlu diperbaiki; penolakan *"Midtrans tidak menjawab saat mengambil status transaksi ..."* juga gangguan sementara dengan baris yang tidak diubah: ulangi beberapa menit kemudian); (5) bila tetap `deny` atau dibatalkan, pembayaran itu tidak sah. **Status lunas di web perlu dikoreksi admin; web tidak mengoreksinya otomatis.** Untuk `deny`, kasusnya hanya terjadi bila jalur uang lama membukukan `capture` tanpa `fraud_status` sebagai `accept` (bagian 7, butir 1). Setelah status pesanan dikoreksi, super-admin menekan **Tandai ditangani manual** (alasan wajib, tanpa data pribadi). "Kirim ulang" biasa tidak memulihkan baris ini (tidak ada payload), dan "Proses ulang" di FMS tidak berlaku karena FMS tidak pernah menerimanya.

### Galat program (`GALAT_PROGRAM`, keputusan pemilik R-8)

**Arti.** Bug atau galat tak terduga di kode web saat memproses **satu** baris (pembangun payload, penangan balasan, penulisan riwayat gagal karena data baris itu, dan sebagainya). Bukan penolakan FMS, bukan gangguan jaringan, dan bukan masalah uang: pembayaran sudah tercatat di web. Sebelum F-2, galat seperti ini menghentikan seluruh putaran dan baris yang sama dicoba lagi tanpa batas, sehingga satu data rusak menahan invoice peserta lain tanpa pernah masuk daftar "Perlu tindakan".

**Perilaku (berlaku untuk `fms:kirim-outbox`, `fms:kirim-email`, dan `fms:periksa-status`).**

- Galat pada satu baris **tidak menghentikan putaran**: baris lain tetap dikerjakan di putaran yang sama.
- **Batas 3 beruntun per baris** (pengirim sinkron): galat ke-1 dan ke-2 membuat baris `FAILED_RETRYABLE` (lencana "Mencoba lagi") dengan alasan `GALAT_PROGRAM_1` atau `GALAT_PROGRAM_2`, dicoba lagi 5 menit kemudian. Galat ke-3 berturut-turut membuat baris `NEEDS_ADMIN` dengan alasan `GALAT_PROGRAM` (sekitar 10 menit sejak galat pertama). `GALAT_PROGRAM_1` dan `GALAT_PROGRAM_2` belum masuk "Perlu tindakan"; `GALAT_PROGRAM` sudah.
- "Beruntun" berarti tanpa hasil lain di antaranya: sukses, gangguan sementara FMS (5xx, jaringan), **Kirim ulang**, dan **Bangun ulang** menimpa kolom `alasan`, sehingga hitungan mulai dari 1 lagi. Hitungan disimpan di kolom `alasan` (tanpa migrasi), bukan dihitung dari riwayat `fms_outbox_percobaan`, karena penulisan riwayat bisa justru yang gagal. Kolom `percobaan` dikembalikan pada galat program, jadi backoff dan batas tiga percobaan untuk balasan tak dikenal tidak tercemar.
- **Batas 5 galat program per putaran** (jumlah dari semua baris): setelah itu putaran berhenti (`(berhenti: galat)` di keluaran command dan satu peringatan di log) untuk mencegah badai galat. Baris yang belum disentuh dikerjakan putaran berikutnya; baris yang baru galat menunggu 5 menit.
- **Galat infrastruktur tidak dihitung:** koneksi database putus atau ditolak, deadlock, lock wait timeout, atau "database is locked". Putaran berhenti seketika, baris dilepas tanpa dihitung sebagai galat program (tidak pernah dieskalasi karena database sedang bermasalah), dan galat itu tidak ikut batas 5. Bila pencatatan galat itu sendiri gagal, putaran juga berhenti.
- **Email (`fms:kirim-email`):** polanya sama, dengan hitungan beruntun disimpan sebagai awalan `GALAT_PROGRAM_<n>: ` pada `email_pesan_terakhir` (email tidak punya kolom alasan). Galat ke-3 berturut-turut membuat `status_email = NEEDS_ADMIN` ("Email perlu tindakan", masuk daftar, badge, dan filter) dengan teks "Terjadi galat program berulang saat mengirim email. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang email." Tombol "Kirim ulang email" mereset hitungan. Kegagalan SMTP dan penyusunan isi email tetap memakai batas 8 percobaan, jadi bug di templat email baru berakhir di `NEEDS_ADMIN` setelah 8 percobaan (sekitar satu hari). `status_sinkron` tidak pernah disentuh.
- **Pemeriksa status (`fms:periksa-status`):** tanpa eskalasi 3 kali, karena baris yang diperiksa sudah `NEEDS_ADMIN`. Galat per baris ditangkap, pemeriksaan baris itu dijadwalkan ulang seperti "belum tercatat" (jeda menurut umur baris: 25 menit, 3 jam, atau 12 jam) supaya tidak menyumbat antrean, lalu putaran lanjut; berhenti setelah 5 galat program, dan seketika untuk galat infrastruktur.

**Tempat muncul.** Lencana **Perlu tindakan** di kolom FMS (daftar pendaftar) dan di panel detail pesanan; filter `?fms=perlu_tindakan`; halaman **Pembayaran > Sinkron FMS**; badge jumlah di sidebar. Teks di panel: "Terjadi galat program berulang saat mengirim. Hubungi developer; setelah diperbaiki, gunakan Kirim ulang." (perbaikannya milik developer). Untuk email yang macet (sinkron sudah `Invoice terbit`): kolom FMS di daftar pendaftar menampilkan `Perlu tindakan` dengan keterangan bahwa email belum terkirim, dan panel menampilkan status email "Email perlu tindakan".

**Tindakan admin.**

1. Laporkan ke developer (uuid pesanan dan waktu dari panel). Log tidak memuat pesan galat (bisa memuat data peserta), hanya nama kelas galat, jadi developer biasanya perlu mereproduksi dengan data baris itu. **Bangun ulang tidak disarankan** (galatnya di kode, bukan di data).
2. **Setelah developer memperbaiki:** **Kirim ulang** (admin atau super-admin; kunci idempotensi baru, payload beku yang sama, hitungan mulai dari awal; butuh payload masih ada dan integrasi menyala). Untuk email: **Kirim ulang email**. Bila galat berulang, baris kembali ke `GALAT_PROGRAM` setelah 3 putaran lagi.
3. Bila pesanan itu ternyata sudah diselesaikan di luar jalur otomatis (mis. Finance sudah mencatat invoice di FMS): super-admin **Tandai ditangani manual** (tidak bisa dibatalkan).
4. `fms:periksa-status` hanya menanyakan baris `NEEDS_ADMIN` yang pernah dikirim (punya status HTTP). Baris `GALAT_PROGRAM` yang status HTTP-nya kosong (mis. galat saat menulis hasil sesudah POST sempat diterima FMS) tidak otomatis menjadi `SENT` walau FMS sudah mencatatnya; **Kirim ulang** aman karena FMS menjawab data yang sudah tercatat (skenario 3 di bagian 4).

**Pemantauan.** Keluaran command memuat `galat=N` dan `(berhenti: galat)`, tetapi **exit code tetap 0** walau putaran berhenti karena galat: pantau lewat log, bukan exit code (pengecualian: `fms:cocokkan-outbox` keluar dengan exit code 1 bila Midtrans tidak menjawab; butir 14 di bagian 11). Pesan log (level error): "FMS: galat program saat mengirim satu baris outbox; putaran dilanjutkan ke baris berikutnya." dan "...mencapai batas; baris dieskalasi ke NEEDS_ADMIN/GALAT_PROGRAM, putaran dilanjutkan."; (level warning) "FMS: putaran kirim-outbox dihentikan karena galat program berulang dalam satu putaran; ..."; padanannya untuk email ("satu email", "kirim-email") dan pemeriksa status. Konteksnya hanya uuid pesanan, nama kelas pengecualian, dan `galat_beruntun`; pesan pengecualian tidak pernah dicatat atau disimpan.

**Risiko sisa yang tidak dapat ditutup di dalam proses.** Galat fatal yang tak tertangkap (kehabisan memori, proses dibunuh) di tengah satu baris meninggalkan baris `SENDING`; lease habis dalam 5 menit lalu baris diklaim lagi, `percobaan` naik tiap klaim, dan tidak ada eskalasi (tidak dapat dibedakan dari gangguan database tanpa kolom baru). Pantau jumlah baris `SENDING` yang lama dan log.

### Retensi data pribadi (D8, diputuskan pemilik 22 Des 2026: 90 hari)

`fms:prune` (harian 02:40 WIB, juga saat FMS mati; `--dry-run` hanya menghitung; idempoten):

- **Riwayat percobaan** (`fms_outbox_percobaan`): dihapus 90 hari sejak dicatat (`FMS_PERCOBAAN_RETENSI_HARI`).
- **Payload beku** (nama, email, telepon peserta): dikosongkan `FMS_PAYLOAD_RETENSI_HARI` (90) hari **sejak dibuat** (`created_at`) pada baris berstatus akhir (`SENT`, `DISMISSED`, `IGNORED`); PR #66 memakai angka yang sama dengan 365 hari. Sama dengan retensi LMS (K-U2). Baris berumur 91 hari sejak dibuat dikosongkan; 89 hari dan tepat 90 hari belum. Baris `NEEDS_ADMIN` yang dibiarkan berbulan-bulan tidak dikosongkan selama masih macet; begitu ditangani, payload-nya yang sudah lewat 90 hari sejak dibuat dikosongkan pada `fms:prune` berikutnya. **Keputusan K4a (CEO, 24 Des 2026):** jamnya 90 hari **sejak dibuat** (opsi (a), yang berjalan dan paling hemat data pribadi); opsi 90 hari setelah status akhir (yang menahan data pribadi baris macet sampai ratusan hari) tidak dipilih. Keputusan D8 sendiri hanya menyebut angka 90.
- **Baris yang belum selesai tidak pernah dipangkas**, berumur berapa pun: `PENDING`, `SENDING`, `FAILED_RETRYABLE`, dan `NEEDS_ADMIN` (termasuk `GALAT_PROGRAM`). Payload-nya masih dibutuhkan pengirim, Kirim ulang, dan `fms:periksa-status`. Baris itu baru dipangkas 90 hari setelah ditangani (`SENT`, `DISMISSED`, atau `IGNORED`). Konsekuensinya sudah di SOP admin butir 5: baris `NEEDS_ADMIN` yang dibiarkan lama tetap memegang data pribadi peserta, dan penanggungnya admin yang memegang antrean.
- **Metadata permanen:** `status_sinkron`, nomor dan jenis dokumen FMS, `payload_sha256`, seluruh kolom waktu, `event_id`, `order_uuid`, dan `catatan_penanganan`. Hanya isi `payload` yang menjadi kosong.
- **Akibat sesudah payload dikosongkan:** tombol "Kirim ulang" biasa tidak tampil untuk baris tanpa payload (yang tersisa "Bangun ulang & kirim", super-admin, yang membangun payload dari data pesanan terkini); peringatan D6 "Total tagihan pesanan berubah dari ..." tidak tampil lagi (dibaca dari payload), sedangkan peringatan void, refund, dan pembayaran manual tidak terpengaruh. Email tidak membaca payload (pesanan, buku, dan PDF dari FMS), jadi baris `SENT` yang emailnya belum selesai tetap dipangkas dan "Kirim ulang email" tetap jalan.
- **`.env`:** `FMS_PAYLOAD_RETENSI_HARI=90` (bagian Deploy FMS lanjutan butir 4; `.env` hasil salinan `.env.example` PR #66 berisi 365 dan harus diubah).
### Perintah artisan (untuk pengembang atau teknisi)

| Perintah | Kegunaan |
|---|---|
| `php artisan app:cek-jadwal [--periksa]` | Mode jadwal (`process` atau `in-process`), waktu terakhir tiap command terjadwal berhasil, dan apakah `payments:sync-pending` berjalan dalam 15 menit terakhir; tidak menjalankan command terjadwal (bagian Deploy FMS lanjutan). `--periksa` keluar dengan kode 1 bila tidak sehat |
| `php artisan schedule:list` | Pastikan tugas FMS terjadwal (hanya jadwal; tidak membuktikan cron berjalan, pakai `app:cek-jadwal`) |
| `php artisan fms:kirim-outbox --limit=1` | Kirim satu baris sekarang (tanpa menunggu cron) |
| `php artisan fms:kirim-email --limit=1` | Kirim satu email sekarang |
| `php artisan fms:periksa-status` | Periksa baris yang menunggu Finance sekarang |
| `php artisan fms:cocokkan-outbox --dry-run [--sejak=YYYY-MM-DD] [--limit=N]` | Daftarkan pembayaran yang belum punya baris tanpa menulis apa pun (hanya bila fitur menyala; tidak pernah memanggil Midtrans); `--sejak` hanya mempersempit jendela (tidak pernah lebih awal dari `FMS_GO_LIVE_DATE`); `--limit` bawaan 200 memotong daftar dan angka `kandidat=`; pada hari integrasi dinyalakan dibaca dengan `--sejak=<FMS_GO_LIVE_DATE>` dan `--limit` besar (placeholder; keputusan K2, bagian 3 butir 11) |
| `php artisan fms:prune --dry-run` | Hitung riwayat yang akan dihapus dan payload yang akan dikosongkan (aturan 90 hari sejak dibuat pada baris status akhir, bagian Retensi di atas) tanpa menulis apa pun |

### Peringatan di log aplikasi

`storage/logs/laravel-*.log` menyimpan 14 hari. Pesan FMS tidak pernah memuat rahasia, badan, nama, atau email; hanya uuid pesanan, id buku, status HTTP, `reason`, `X-Request-Id`, dan nama kelas galat. Pesan yang perlu ditindak: "FMS: konfigurasi belum lengkap" (satu per jam, hanya menyebut NAMA kunci), "FMS: baris outbox gagal ditulis" (hook gagal; uang tetap tercatat dan pencocok akan menutup celahnya), peringatan sirkuit terbuka (cek rahasia, jam server, IP allowlist), "FMS: transaksi Midtrans ... ditunda, bukan disimpulkan" dan "FMS: pencocokan celah dihentikan: Midtrans tidak menjawab berturut-turut" (Midtrans tidak menjawab; hanya id buku, nama kelas galat, kode numerik, dan angka; butir 14 di bagian 11), "FMS: galat program ..." dan "FMS: putaran ... dihentikan karena galat program berulang" (bagian Galat program), serta "Perintah terjadwal melempar galat" dan "Perintah terjadwal selesai dengan exit code bukan 0" (hanya nama command dan kelas galat atau kode; bagian Deploy FMS lanjutan).

---

## 9. Pegangan untuk Finance (ringkas)

Pengecualian integrasi di FMS adalah tempat pembayaran web yang ditolak otomatis. Setelah memperbaiki penyebabnya di FMS (akun penerima, penomoran, buku yang ditutup, dan sebagainya), tekan **Proses ulang**; web mendeteksinya dalam sampai 30 menit. Pembayaran era akrual tidak langsung menjadi pendapatan (bagian 5). Pelunasan, refund, void, dan pembatalan di web belum sampai ke FMS (fase 2): admin web akan memberi tahu, dan Finance menyesuaikannya manual.

---

## 10. Rollback

- **Hentikan email saja:** `FMS_EMAIL_ENABLED=false`, lalu `php artisan config:cache`. Email yang sedang menunggu tidak dikirim; baris tetap aman.
- **Hentikan seluruh integrasi:** `FMS_ENABLED=false`, lalu `php artisan config:cache`. Hook outbox berhenti menulis, command pengirim berhenti,
  UI daftar/sidebar hilang; panel di detail pesanan tetap menampilkan riwayat bagi pesanan yang sudah punya baris. Pembayaran tetap tercatat seperti
  biasa. Saat dinyalakan kembali, `fms:cocokkan-outbox` membuat baris untuk pembayaran yang terjadi selama mati (tanpa email), selama dibayar sesudah `FMS_GO_LIVE_DATE`.
- **Baris belum selesai saat FMS dimatikan lama atau permanen:** baris `PENDING`, `FAILED_RETRYABLE`, dan `NEEDS_ADMIN` tidak pernah dipangkas, sehingga payload (nama, email, telepon peserta) tertinggal selama baris itu tidak ditangani (D8). Bila integrasi akan mati lebih dari beberapa hari, tangani barisnya lebih dulu (Kirim ulang sesudah dinyalakan lagi, atau super-admin **Tandai ditangani manual** sehingga menjadi `DISMISSED` dan dipangkas 90 hari kemudian). Bila integrasi dicabut permanen, setelah Finance menangani invoicenya, kosongkan manual `payload` baris yang belum selesai (dengan backup database lebih dulu); kolom metadata dibiarkan.
- **Kembalikan kode:** aman. Migrasi bersifat aditif: kode lama mengabaikan tabel dan kolom baru, jadi tidak perlu `migrate:rollback`. Biarkan tabel `fms_outbox` apa adanya (riwayat audit). PR lanjutan sendiri tidak punya migrasi, jadi mengembalikannya hanya mengganti kode. Konsekuensinya: jadwal kembali ke mode lama (tanpa `proc_open` tidak ada command terjadwal yang berjalan), galat program kembali menghentikan putaran, dan pemangkas lama (PR #66) menghitung retensi dari waktu baris dibuat dan ikut memangkas `NEEDS_ADMIN` (pakai `FMS_PAYLOAD_RETENSI_HARI` di `.env`, yang kini 90).
- **`migrate:rollback` hanya bila benar-benar perlu:** menghapus `fms_outbox_percobaan` dan `fms_outbox` (seluruh antrean dan riwayat) serta dua kolom transaksi di buku (nilainya hilang). **Backup dulu.** Setelah itu, pembayaran yang belum terkirim hanya dapat dibangun ulang dengan `fms:cocokkan-outbox`, dan id transaksi diambil dari API Midtrans.
- **Invoice yang sudah terbit di FMS tidak ditarik oleh rollback web**; Finance menanganinya di FMS.

---

## 11. Yang sudah diuji dan yang belum, risiko MySQL/MariaDB

**Sudah diuji otomatis (SQLite, API Midtrans dan FMS dipalsukan):**

- **PR integrasi #66** (21 Des 2026, PHP 8.3 lokal): suite penuh 4359 lulus, 0 gagal, 2 peringatan lama. Lihat `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` bagian 6 untuk daftar berkas dan hasil
  verifikasi penuh.
- **Kontrak v1.2** (PR ini, 21 Des 2026, PHP 8.3 lokal, diukur sebelum digabung dengan PR lanjutan): suite penuh 4419 lulus, 0 gagal, 2 peringatan lama (sebelumnya 4359 lulus). Payload web juga diperiksa terhadap skema zod FMS yang sebenarnya (commit kontrak `edc593f9086f53b15ff2cbfb6b6aec64db682004`): delapan skenario lolos, empat kontrol negatif ditolak. Rincian di `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` bagian 6.
- **PR lanjutan** (22 Des 2026, commit `5f7640c`, PHP 8.1.2 sungguhan, SQLite `:memory:`): **1084 tes lulus, 0 gagal (6241 asersi)** pada `tests/Feature/Fms` (27 berkas), `tests/Feature/Console` (2 berkas: `JadwalTanpaProcOpenTest`, `CekJadwalTest`), `tests/Feature/Infrastruktur`, `tests/Feature/EnvExampleTest.php`, dan `tests/Unit/JadwalCronTest.php`, pada **dua bentuk `.env`**: gaya CI (`APP_ENV=testing`) dan hasil `cp .env.example .env`. **Suite penuh tidak termasuk** dalam verifikasi ini; jalankan sebelum merge. Asersi tiga berkas tes lama disesuaikan dengan keputusan 22 Des (tes lainnya hanya ditambah): `FmsKonfigurasiTest` (bawaan `payload_retensi_hari` 365 menjadi 90 karena D8, dan tes config bawaan kini membaca `config/fms.php` dengan variabel `FMS_*` dikosongkan dari lingkungan proses, F-6, sehingga tidak bergantung isi `.env`), `FmsPruneTest` (aturan 365 hari sejak dibuat menjadi 90 hari sejak dibuat dan `NEEDS_ADMIN` tidak dipangkas, D8), dan `FmsPerbaikiEmailTest` (`email_lama` dan `email_baru` di Log Aktivitas kini tersamar, R-3). `FmsKernelScheduleTest` (tes lama) mencari event lewat `$event->command`, jadi hanya valid di mesin dengan `proc_open`; jadwal di kedua mode dibandingkan `JadwalTanpaProcOpenTest`.
- Migrasi (PR #66) dijalankan dari nol pada SQLite sementara (`migrate:fresh`: seluruh migrasi repositori termasuk dua migrasi baru lulus), diulang (`migrate` kedua: "Nothing to migrate"), di-rollback dua langkah lalu dimigrasi lagi, dan skemanya diperiksa (enam index dan empat FK `fms_outbox` bernama eksplisit, dua index dan dua FK `fms_outbox_percobaan`, dua kolom nullable di `pembayaran_pesanan`, nol baris).

**Belum diuji (butuh lingkungan nyata):** suite tes pada MySQL/MariaDB sungguhan (produksi: MariaDB 10.11.20, format baris dynamic; dua migrasi PR #66 sudah dijalankan di sana pada deploy 24 Des 2026 tanpa galat, tetapi hanya migrasinya, bukan suite tes), pengiriman SMTP sungguhan dan tampilan email di klien email
(isi email F-3 baru dirender dari data uji, bukan dikirim),
FMS staging sungguhan (tanda tangan diverifikasi terhadap vektor emas kontrak, bukan terhadap server), IP allowlist dan IP keluar hosting, cron tiap menit di hosting,
mode in-process pada cPanel sungguhan (diuji dengan `php -d disable_functions=proc_open artisan schedule:run` di mesin uji, bukan di server produksi),
beban (banyak pembayaran bersamaan).

**Risiko dan catatan untuk MySQL/MariaDB:**

1. **Panjang kunci indeks:** `fms_outbox.event_id` unik `varchar(200)` utf8mb4 = 800 byte (kolom `midtrans_order_id` di buku sudah unik `varchar(255)` = 1020 byte). Aman di MySQL >= 5.7.7 dan MariaDB >= 10.2 (batas 3072 byte, format baris DYNAMIC); pada versi lama dengan format COMPACT (batas 767 byte) `migrate` gagal dengan error 1071. Bila itu terjadi, tidak ada data berubah (tabel belum terbentuk). Di produksi syarat ini sudah terpenuhi (D15 nomor 2: MariaDB 10.11.20, format baris dynamic).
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
13. **Paritas tes pada MariaDB lokal (belum penuh, bukan dari PR lanjutan atau PR #67):** satu uji lokal pada MariaDB menjalankan 982 tes (bukan seluruh 1084 tes folder terarah di atas) dan menyisakan enam yang gagal: satu di `FmsKirimUlangTest` (menulis `resend_seq` 99998 ke kolom `smallint unsigned`), tiga di `FmsPayloadBuilderTest` (data uji lebih panjang dari kolom `pesan_programs` atau berisi UTF-8 rusak), dan dua di `FmsReviewAdversarialTest` (tes yang menjalankan DDL `drop column`; DDL di MySQL/MariaDB meng-commit transaksi tes). **Daftar itu tidak lengkap.** Pengamatan ulang 24 Des 2026 (MariaDB 10.11.14 lokal, PHP 8.1.2, satu berkas per proses dan DB segar per berkas) menemukan **sembilan** tes gagal di empat berkas: `FmsKirimUlangTest` 1 dari 18 (sesuai daftar), `FmsPayloadBuilderTest` 3 dari 63 (sesuai daftar), `FmsReviewAdversarialTest` 2 dari 5 (1 galat, 1 gagal, 1 dilewati; sesuai daftar), dan **`FmsCocokkanOutboxTest` 3 dari 19 yang tidak tercantum di daftar lama**: satu galat `SAVEPOINT trans2 does not exist` pada tes "hook yang gagal lalu pulih" (tes itu menjalankan `Schema::drop`, DDL yang meng-commit transaksi tes di MariaDB) dan dua kegagalan turunan ("fitur mati: tidak membuat apa pun walau ada celah" dan "--limit membatasi jumlah baris buku"; jumlah baris `fms_outbox` lebih satu dari yang diharapkan, diduga data tes sebelumnya yang tidak ikut di-rollback). Hasil `FmsCocokkanOutboxTest` yang sama (3 gagal dari 19) terjadi pada `origin/main` (`43ec8f2`), jadi bukan regresi PR #67. Tiga berkas tes baru PR #67 lulus penuh di MariaDB: `FmsFraudStatusTest` (43), `FmsAlasanTest` (110), `FmsKlasifikasiTest` (80) (diukur sebelum perubahan K6 24 Des 2026, yang mengubah dan menambah tes di `FmsFraudStatusTest` dan `FmsAlasanTest`; jumlah itu tidak diukur ulang di MariaDB). Berkas FMS lain, folder `tests/Feature/Admin`, dan suite penuh tidak dijalankan di MariaDB pada pengamatan ini. Pesan galatnya menunjuk ke data uji atau DDL di dalam tes, bukan ke kode produksi, tetapi belum dianalisis lebih jauh dan paritas penuh di MariaDB belum terbukti; di SQLite semuanya lulus.
14. **Panggilan API Midtrans tanpa batas waktu: SUDAH DIPERBAIKI di PR #70 (di-merge ke `main`, `ecc1c46`).** Masalah semula: SDK Midtrans tidak memasang batas waktu curl, sehingga `MidtransPaymentService::fetchStatus` menggantung tanpa batas bila Midtrans menerima koneksi tetapi tidak menjawab. Sejak kontrak v1.2 pemanggilnya mencakup "Bangun ulang & kirim" (di dalam `DB::transaction` dengan baris outbox dikunci `lockForUpdate`) dan tiap kandidat `fms:cocokkan-outbox` yang berstatus `capture` atau belum punya id transaksi (sampai 200 baris per jam). **Perbaikan:** `fetchStatus` kini memasang `CURLOPT_CONNECTTIMEOUT` 5 detik dan `CURLOPT_TIMEOUT` 10 detik hanya selama panggilan, lalu memulihkan opsi curl semula; opsi yang sudah dipasang pemanggil dipertahankan (`DashboardMetrics` 3/8 detik, `AuditPaidOrders` 5/15 detik); nilainya di `config/midtrans.php` (`status_connect_timeout`, `status_timeout`; sengaja bukan `env()`). Batas waktu dilempar sebagai exception, bukan `null`, jadi "tidak tahu" tidak pernah dibaca "belum ada transaksi". Untuk FMS, "Bangun ulang & kirim" berhenti dalam 10 detik dan kunci baris dilepas; webhook yang macet dijawab 503 (Midtrans mengirim ulang) tanpa mengubah pesanan.

    **Sisa risiko** (mengikuti badan PR #70, bagian "Risiko sisa dan tindak lanjut"; dibaca 24 Des 2026; nomor 1 dan 2 diperbarui 25 Des 2026):
    1. **Batas itu per panggilan, bukan per putaran.** Bila Midtrans menerima koneksi tetapi tidak menjawab dan ada 200 pesanan menunggu, `payments:sync-pending` bisa memakan 200 × 10 detik, sekitar 33 menit, lebih lama dari kunci `withoutOverlapping(30)`; putaran berikutnya bisa tumpang tindih sekitar 3 menit. Data aman (`apply()` memakai `lockForUpdate` dan pencatatan idempoten); yang bertambah panggilan API dan log peringatan. Mitigasinya **PR #71** (putaran `payments:sync-pending` dibatasi: anggaran 240 detik, berhenti setelah 5 panggilan gagal berturut-turut atau bila semua yang dicek gagal, pesanan gagal digeser ke belakang antrean). **PR #71 sudah di-merge ke `main` pada 24 Des 2026 pukul 23:35 UTC, yaitu 25 Des 2026 pukul 06:35 WIB (merge commit `91f5f91`)**, sehingga risiko ini kini dibatasi oleh pembatas itu.
    2. **FMS menelan galat jaringan sebagai "tidak ada id transaksi": SUDAH DIPERBAIKI (PR perbaikan `ambilTransaksiMidtrans`, 25 Des 2026; menunggu merge).** Masalah semula: `FmsOutboxService::ambilTransaksiMidtrans` mengubah semua exception menjadi `null`, sehingga pencocok bisa membuat baris `NEEDS_ADMIN` yang tidak dikunjungi lagi, dan "Bangun ulang & kirim" bisa menurunkan baris `FAILED_RETRYABLE` ke `NEEDS_ADMIN`. Kini tiga hasil dibedakan: objek transaksi; `null` (Midtrans menjawab 404 asli: jawaban pasti; baris ditahan `NEEDS_ADMIN` dengan alasan lokal yang sama seperti dulu, yaitu `DATA_TIDAK_LENGKAP` untuk id transaksi kosong dan `FRAUD_STATUS_TIDAK_DIKETAHUI` untuk kartu `capture`; atau tidak ada order id sama sekali: tidak ada yang ditanyakan dan pembangun menjawab `ID_TIDAK_VALID`); dan `FmsTransaksiMidtransTertunda` (jaringan, batas waktu, HTTP 5xx, kunci ditolak, respons tak terbaca: bukan jawaban apa pun). Akibatnya: (a) **pencocok** tidak membuat baris untuk pembayaran yang tertunda, menghitungnya `tertunda=N` di keluaran, dan mencobanya lagi pada putaran berikutnya (anti-join menemukannya lagi). Putaran berhenti (`(berhenti: galat)`, log warning berisi angka saja) setelah **5 pembayaran yang bertanya ke Midtrans berturut-turut** tertunda; baris yang tidak bertanya ke Midtrans (mis. settlement dengan id tersimpan) tidak mengulang hitungan, dan baris yang dijawab Midtrans mengulangnya. Command keluar dengan **exit code 1** (tanpa mencatat "terakhir berhasil") pada pemberhentian itu, dan juga bila **tidak satu pun** pembayaran yang bertanya ke Midtrans dijawab walau kurang dari 5; bila setidaknya satu dijawab dan tidak ada 5 yang berturut-turut tertunda, exit code 0 dan yang tertunda hanya terlihat di keluaran (`tertunda=N`) serta di log warning per baris ("FMS: transaksi Midtrans ... ditunda, bukan disimpulkan": id buku, kelas galat, kode numerik). `--dry-run` tidak pernah memanggil Midtrans. (b) **"Bangun ulang & kirim"** ditolak dengan pesan *"Midtrans tidak menjawab saat mengambil status transaksi, jadi pembayaran ini belum dapat dibangun ulang. Baris tidak diubah; coba lagi beberapa saat lagi."* dan baris **tidak diubah sama sekali** (status, alasan, pesan terakhir, kunci, jadwal coba ulang, dan payload tetap; tidak ada entri Log Aktivitas dan tidak ada riwayat percobaan; hanya satu peringatan di log aplikasi). "Kirim ulang" biasa atas baris berpayload memakai badan beku dan tidak menghubungi Midtrans. (c) **Jalur hook webhook tidak berubah**: tidak pernah memanggil jaringan (objek transaksinya sudah dibawa). **Batasan yang tersisa:** (1) keluaran command tidak disimpan oleh jadwal produksi (crontab `>> /dev/null 2>&1`; mode dalam-proses tidak menyimpan keluaran), jadi `tertunda=N` terlihat hanya bila command dijalankan manual; sinyal produksinya adalah peringatan "Perintah terjadwal selesai dengan exit code bukan 0", log warning, dan tiadanya "terakhir berhasil". Putaran yang tertunda sebagian tetapi ada yang dijawab hanya meninggalkan log warning per baris. Pencocok juga tidak punya anggaran waktu: gangguan selang-seling (sesekali dijawab, hitungan 5 berturut-turut terus diulang) dapat memakan sampai `--limit` x batas waktu curl (10 detik) per putaran. (2) Pembayaran yang selalu gagal diambil (mis. Midtrans selalu 5xx untuk satu transaksi) tetap berada di depan antrean pencocok tiap putaran dan tidak menghilang sendiri (jendela dibatasi go-live atau `--sejak`, bukan oleh percobaan). Bila ini terjadi pada 5 pembayaran, putaran berhenti di mereka tiap jam dan pembayaran di belakangnya tidak dibuatkan baris sampai Midtrans menjawab untuk mereka; laporkan ke developer (menggeser jendela dengan `--sejak` berarti melewatkan pembayaran yang macet dan harus disengaja). Tidak ada penggeseran antrean seperti pada `payments:sync-pending`: pencocok tidak punya kolom penanda percobaan, dan PR ini tanpa migrasi serta tidak menyentuh buku pembayaran; penanda berbasis cache menjadi opsi tindak lanjut bila log menunjukkan kejadian ini. (3) `MidtransPaymentService::fetchStatus` menerima respons 200 berupa JSON `{}` atau `[]` sebagai transaksi kosong, sehingga pembangun menahan barisnya `NEEDS_ADMIN`: perilaku lama di jalur uang, tidak diubah di PR ini.
    3. **Halaman edit pesanan admin** (`PesanProgramController`) menampilkan label "not found" untuk semua exception, termasuk batas waktu; admin bisa mengira tidak ada transaksi padahal Midtrans hanya tidak menjawab. Label tampilan saja, tidak mengubah status.
    4. **Pembuatan token Snap di checkout** (`RequestSnapToken`) tetap tanpa batas waktu, sengaja tidak disentuh: kegagalannya membatalkan pesanan, jadi nilainya perlu keputusan sendiri.

    Catatan pembacaan kode (bukan bagian daftar PR #70): panggilan `fetchStatus` pada "Bangun ulang & kirim" masih berada di dalam transaksi berkunci (`FmsKirimUlang`), jadi kunci baris tertahan paling lama sekitar 10 detik, bukan lagi tanpa batas. Belum terverifikasi: nilai 5/10 detik belum diukur terhadap latensi nyata API status Midtrans dan tidak ada panggilan ke Midtrans sungguhan yang diuji (badan PR #70).

15. **Batasan K6 yang diketahui (tidak diubah di kode PR #67).**
    1. **Bangun ulang yang berakhir dengan penahanan tidak mengosongkan payload lama.** Bila baris sudah berpayload (mis. baris `NEEDS_ADMIN/FRAUD_NOT_ACCEPTED` dari sebelum K6, atau `BOOKS_CLOSED` berpayload `capture` + `accept`) lalu "Bangun ulang & kirim" menghasilkan `FRAUD_BELUM_ACCEPT` (Midtrans kini `challenge` atau `deny`), `FmsKirimUlang` hanya memperbarui alasan dan pesan; kolom `payload`, `payload_sha256`, dan `last_http_status` tetap. Akibatnya tombol "Kirim ulang" biasa (admin dan super-admin) masih tampil dan masih mengirim payload lama dengan kunci baru, dan FMS akan menolaknya lagi (`422 FRAUD_NOT_ACCEPTED`, jaring pengaman), sedangkan `fms:periksa-status` terus menanyakan baris itu. Baris seperti ini tidak ada di produksi selama `FMS_ENABLED=false`: baris berpayload `FRAUD_NOT_ACCEPTED` hanya lahir dari pengiriman nyata ke FMS. Penanganannya: jangan memakai "Kirim ulang" pada baris `FRAUD_BELUM_ACCEPT`; ikuti SOP butir 9. Perbaikan (mengosongkan ketiga kolom itu pada cabang penahanan) perlu perubahan kode terpisah.
    2. **Daftar Sinkron FMS hanya menampilkan teks katalog umum** untuk `FRAUD_BELUM_ACCEPT`; pesan khusus baris (yang menyebut `challenge` atau `deny`, dan kalimat koreksi status lunas untuk `deny`) hanya tampil di panel detail pesanan (SOP butir 9). Batasan tampilan, bukan kesalahan data.

---

## 12. Keputusan pemilik (D1 sampai D15): D1 mengikuti syarat #104, #122, #132; D2 sampai D14 sudah diputuskan; D15 terjawab

Status per 24 Des 2026 (K2 dan K3 diputuskan CEO). D1 tidak lagi berupa tanggal: go-live mengikuti syarat #104, #122, dan #132 (bagian 3 langkah D dan bagian 5). Pada 22 Des 2026 pemilik memutuskan: D3 dan D7 disetujui (dengan tambahan F-3, tanpa promosi atau diskon), R-3 (email peserta di Log Aktivitas disamarkan), R-8 (eskalasi galat program wajib sebelum go-live), D8 = 90 hari (bukan 365), dan D2, D4 sampai D6, D9 sampai D14 **disetujui apa adanya** sebagai default PR #66. D15 (jawaban hosting) terjawab 23 Des 2026 kecuali dua butir yang masih terbuka (bagian 13). Dua hal yang semula menunggu pemilik sudah diputuskan CEO pada 24 Des 2026: perlakuan pesanan web antara 1 Jan 2027 dan go-live (usulan K2 Opsi 2 bersyarat) dan kebijakan produk self-paced (usulan K3 Opsi A). `FMS_ENABLED` dan `FMS_EMAIL_ENABLED` tetap `false` sampai uji staging lulus dan syarat go-live terpenuhi.

| Id | Keputusan | Yang dipakai | Status |
|---|---|---|---|
| D1 | Tanggal go-live web | `FMS_GO_LIVE_DATE` = tanggal go-live kredensial di FMS, diisi pemilik bersamaan **terakhir** dengan `FMS_ENABLED=true` setelah semua checklist hijau; sebelum itu hook tidak menulis. Go-live web mengikuti FMS #104, #122, dan #132: setelah tutup buku akrual Januari 2027 selesai dan PR #6 FMS terpasang di produksi, dan hanya bila syarat #105 (bukti webhook di staging), #107, dan #113 terpenuhi. Syarat, bukan tanggal. `FMS_GO_LIVE_DATE` diisi pemilik bersamaan dengan go-live kredensial di FMS, paling akhir. Pesanan web sebelum go-live: diputuskan CEO 24 Des 2026 (usulan K2 Opsi 2 bersyarat; dua jalur di bagian 3 butir 9); tanggalnya tidak ditulis di dokumen ini | **resmi (#104, #122, #132)** untuk syaratnya, tanpa tanggal; dikerjakan (konfigurasi dan prosedur bagian 3) |
| D2 | Izin tombol | Tabel di bagian 7 | **disetujui 22 Des 2026**; dikerjakan |
| D3 | Templat email | Bagian 6: pengirim `MAIL_FROM_ADDRESS`, Reply-To `CONTACT_EMAIL`, dua templat (invoice DP dengan sisa pembayaran, batas, dan tombol WhatsApp; kwitansi dengan langkah berikutnya), tanpa BCC, tanpa promosi atau diskon, sakelar `FMS_EMAIL_ENABLED` | **disetujui 22 Des 2026** dengan tambahan F-3; dikerjakan; email ke peserta dikirim website dengan templat yang disetujui = resmi (#114, butir 3.5). Sakelar tetap `false` sampai uji staging lulus |
| D4 | Perbaiki email yang tidak sah | Aksi super-admin "Perbaiki email peserta" (tercatat di Log Aktivitas dengan email tersamar, R-3) lalu "Bangun ulang & kirim" | **disetujui 22 Des 2026**; dikerjakan; email kosong atau tidak sah tidak dikirim dan ditandai perlu tindakan admin = resmi (#114, butir 3.3) |
| D5 | Nama peserta | Lebih dari 150 karakter: lipat spasi lalu potong 150; kurang dari 2 karakter: perlu tindakan admin | **disetujui 22 Des 2026**; dikerjakan pada pembangun payload |
| D6 | Ledger berubah setelah invoice terbit | Tidak diblokir; peringatan baca-saja di panel; SOP memberi tahu Finance | **disetujui 22 Des 2026**; dikerjakan |
| D7 | Email otomatis | Untuk DP (invoice) dan pembayaran penuh (kwitansi), dinyalakan sejak go-live (syarat #132) | **disetujui 22 Des 2026**; dikerjakan. Sakelar tetap `false` sampai uji staging lulus |
| D8 | Retensi | Riwayat percobaan 90 hari sejak dicatat; payload beku dikosongkan **90 hari sejak dibuat** pada baris berstatus akhir (`SENT`, `DISMISSED`, `IGNORED`), sama dengan LMS (K-U2). Baris `PENDING`, `SENDING`, `FAILED_RETRYABLE`, dan `NEEDS_ADMIN` tidak pernah dipangkas; metadata permanen (bagian 8) | **diputuskan 22 Des 2026 (90 hari)**; jam "sejak dibuat" **diputuskan CEO 24 Des 2026 (usulan K4a (a))**; dikerjakan pada `fms:prune` |
| D9 | Latensi | Cukup cron per menit (invoice dan email 1 sampai 3 menit setelah bayar), tanpa pengiriman segera | **disetujui 22 Des 2026**; dikerjakan |
| D10 | Pemberitahuan perlu tindakan | Badge sidebar dan filter daftar saja | **disetujui 22 Des 2026**; dikerjakan |
| D11 | Pembayaran antara go-live FMS dan deploy web | `fms:cocokkan-outbox --dry-run --sejak=<FMS_GO_LIVE_DATE>` (placeholder; dibaca pada hari integrasi dinyalakan, sesudah menyala dan sebelum menit ke-00 berikutnya; `--limit` besar karena bawaan 200 memotong daftar); baris susulan **tidak** diemail. Dua jalur sesuai keputusan CEO 24 Des 2026 (K2 Opsi 2 bersyarat; bagian 3 butir 9): **(a)** semua syarat K2 terkonfirmasi: `FMS_GO_LIVE_DATE` = hari pertama bulan terbuka paling awal (sama dengan tanggal go-live kredensial FMS), pembayaran lama disusulkan pencocok; **(b)** belum terkonfirmasi: `FMS_GO_LIVE_DATE` = hari integrasi dinyalakan, pembayaran sebelumnya dicatat manual oleh Finance. Tanggal wajib sama dengan kredensial FMS pada kedua jalur dan diisi pemilik saat go-live | **disetujui 22 Des 2026** (samakan tanggal dengan hari menyala, kini jalur (b)); **jalur (a) ditambahkan oleh keputusan CEO 24 Des 2026 (K2)**; dikerjakan pada pencocok, tanpa perubahan kode |
| D12 | Penamaan dan menu | Tabel `fms_outbox`; item "Sinkron FMS" di grup Pembayaran, terlihat admin dan super-admin | **disetujui 22 Des 2026**; dikerjakan |
| D13 | ID transaksi Midtrans | Disimpan permanen di buku pembayaran (kolom nullable baru); baris lama memakai fallback ke API Midtrans (hanya pencocok dan "Bangun ulang", tidak pernah oleh hook outbox di jalur webhook) | **disetujui 22 Des 2026**; dikerjakan pada pencatatan |
| D14 | Jadwal self-paced | Tanggal jadwal dihilangkan (dikirim tanpa jadwal) | **disetujui 22 Des 2026**; dikerjakan pada pembangun payload dan email; **resmi (#116)**: rentang > 366 hari = tanpa jadwal, jadwal satu sisi = tidak lengkap; akibat di FMS **#115** |
| D15 | Pertanyaan hosting | Daftar di bagian 13 | **terjawab 23 Des 2026** (MariaDB 10.11.20, `innodb_default_row_format` = dynamic, PHP CLI 8.2.37, `proc_open` CLI mati); dua butir masih terbuka: konfirmasi IP keluar tetap (butir 1) serta batas email per jam dan SPF, DKIM, DMARC (butir 4; wajib sebelum email dinyalakan) |
| R-3 | Email peserta di Log Aktivitas | Disamarkan `b***@domain`, dengan bendera `email_diubah` (bagian 7) | **diputuskan 22 Des 2026**; dikerjakan (F-4) |
| R-8 | Galat program per baris | Eskalasi ke `NEEDS_ADMIN/GALAT_PROGRAM` setelah 3 galat beruntun; putaran lanjut ke baris lain; batas 5 galat per putaran (bagian 8) | **wajib sebelum go-live (22 Des 2026)**; dikerjakan (F-2) |

---

## 13. D15: pertanyaan untuk penyedia hosting (terjawab 23 Des 2026, kecuali butir 1 dan 4)

Jawaban dicatat dari pemeriksaan 23 Des 2026 di `docs/LOG-DEPLOY-PRODUKSI.md` (entri 24 Des 2026).

1. Apakah **IP keluar** server web tetap dan dapat didaftarkan di allowlist IP FMS (shared hosting sering memakai IP keluar berbeda dari IP masuk)? **Jawaban:** IP keluar terukur `103.247.8.79` dan sudah didaftarkan di allowlist kredensial FMS, tetapi **belum dikonfirmasi tetap** ke hosting (masih terbuka).
2. Versi **PHP** dan **MySQL/MariaDB** produksi (kode dijaga kompatibel PHP 8.1 dan SQL portabel; indeks `event_id` 800 byte butuh MySQL >= 5.7.7 atau MariaDB >= 10.2, bagian 11)? **Jawaban:** MariaDB 10.11.20 dengan `innodb_default_row_format` = dynamic (syarat indeks terpenuhi) dan PHP CLI 8.2.37; versi PHP untuk web (bukan CLI) belum dicatat.
3. Apakah cron dapat berjalan **tiap menit** (bukan 5 atau 15 menit)? Bila tidak, latensi invoice dan email naik sebanding. **Jawaban:** cron `schedule:run` web utama terpasang tiap menit pada deploy 24 Des 2026 (sebelumnya hanya antrean LMS).
4. **Batas email per jam** dan kualitas SMTP (SPF, DKIM, DMARC)? **Jawaban:** belum tercatat di log deploy (masih terbuka; wajib sebelum email dinyalakan).
5. ~~Apakah fungsi `exec`/proses latar belakang diizinkan (untuk `runInBackground`)?~~ **Tidak lagi diperlukan.** Terjawab oleh kejadian 15 Des: `proc_open` dimatikan untuk PHP CLI. Sejak F-1 jadwal berjalan di dalam proses `schedule:run` tanpa `proc_open` dan tanpa `exec` (bagian Deploy FMS lanjutan); kode tidak memakai `runInBackground`.
6. Apakah jam server disinkronkan NTP (FMS menolak selisih jam lebih dari 5 menit)? **Jawaban:** sinkron (selisih hitungan detik).
7. Berapa `max_execution_time` dan `memory_limit` untuk proses CLI (command mengambil PDF base64 sampai 8 MB ke memori)? Sejak F-1, bila `proc_open` mati, seluruh command terjadwal satu menit berjalan berurutan di satu proses PHP, jadi batas ini berlaku untuk satu putaran penuh. **Jawaban:** `memory_limit` CLI 256M dan `max_execution_time` CLI 0 (tanpa batas).
