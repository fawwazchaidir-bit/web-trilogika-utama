# Keputusan web K2 sampai K6 dan pertanyaan terbuka PR #68: usulan developer dan keputusan CEO 24 Des 2026

| | |
|---|---|
| **Tanggal** | Disusun 23 Des 2026; direvisi 24 Des 2026 (K6 ditambahkan, kueri K2 diperbarui, rujukan sumber dirapikan); keputusan CEO dicatat 24 Des 2026 |
| **Disusun oleh** | Developer web utama (`web-trilogika-utama`) |
| **Status** | **Diputuskan CEO pada 24 Des 2026** (K2 sampai K6 dan Lampiran; isinya di bagian "Keputusan CEO" di bawah). Dokumen ini kini menjadi catatan keputusan: usulan developer, fakta dari kode, dan pertimbangan tiap butir dipertahankan sebagai riwayat, dan di akhir tiap butir ada baris keputusannya. Pelaksanaan: hanya K6 yang mengubah kode (perubahan kecil di `FmsPayloadBuilder` dan tesnya, dikerjakan di PR #67); K2, K3, K4a, K4b, K5, dan Lampiran tidak mengubah kode. |
| **Dasar** | Instruksi perbaikan 05 bagian 6 dan audit PR #67 dan #68 (keduanya 23 Des 2026, disusun sesi audit atas permintaan CEO; **kedua berkas itu tidak ada di repositori**); kode `main` (`43ec8f2`) digabung dengan PR #67, dibaca langsung; badan PR #68; `docs/LOG-DEPLOY-PRODUKSI.md` (di `main`) |
| **Sumber keputusan** | Tabel keputusan CEO 24 Des 2026 di `docs/TUGAS-DEVELOPER-K6-DAN-KEPUTUSAN-CEO.md` bagian 0, disalin tanpa mengubah isinya. Developer mencatat; developer tidak menambah atau menafsirkan keputusan. |

**Aturan yang tetap berlaku sesudah keputusan:** `FMS_ENABLED` dan `FMS_EMAIL_ENABLED` tetap `false`, `FMS_GO_LIVE_DATE` tetap kosong di semua berkas repo, dan dokumen ini tidak menuliskan tanggal go-live sebagai kepastian maupun nilai `--sejak`: keputusan K2 menetapkan aturan, bukan tanggal, dan tanggal diisi pemilik saat go-live. Go-live web mengikuti keputusan FMS #104, #122, dan #132: sesudah tutup buku akrual Januari 2027 selesai dan PR #6 FMS terpasang di produksi, hanya bila syarat #105, #107, dan #113 terpenuhi. Itu syarat, bukan tanggal.

## Keputusan CEO (24 Des 2026)

Kolom "Keputusan CEO" disalin apa adanya dari `docs/TUGAS-DEVELOPER-K6-DAN-KEPUTUSAN-CEO.md` bagian 0. Kolom "Pelaksanaan" ditulis developer. Usulan dan pertimbangan tiap butir tetap di bagian masing-masing di bawah.

| Kode | Keputusan CEO | Pelaksanaan di repositori |
|---|---|---|
| **K2** | **Opsi 2 bersyarat:** pembayaran web sejak 1 Jan 2027 untuk bulan yang bukunya belum ditutup **dikirim otomatis**, dengan syarat kelima hal di bagian K2 (ii) dikonfirmasi tertulis oleh tim FMS dan `fms:cocokkan-outbox --dry-run` dibaca pada hari integrasi dinyalakan. Bila satu saja syarat belum terkonfirmasi pada hari itu, berlaku **Opsi 1 (manual)**. Tanggal di web dan di kredensial FMS wajib sama pada kedua opsi. | Tanpa perubahan kode. Dua jalur ditulis di `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` bagian 3 butir 9 dan keputusan D11 (juga di `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md`); butir 8 dan 11 disesuaikan; gerbang go-live bagian 1 memuat butir konfirmasi lima syarat. **Tidak ada tanggal yang ditulis**: pemilik mengisinya saat go-live. |
| **K3** | **Opsi A:** diterima tanpa kode. Daftar program dari kueri K3 diserahkan ke Finance sebelum go-live. | Tanpa perubahan kode. Butir checklist baru di gerbang go-live bagian 1. Teks `PROGRAM_PERIOD_REQUIRED` tidak diubah (sudah mengandaikan Opsi A). |
| **K4a** | **(a)** Payload dikosongkan 90 hari **sejak baris dibuat** (perilaku yang berjalan). | Perilaku yang berjalan disahkan; tanpa perubahan. |
| **K4b** | **(a)** Galat fatal di mode dalam-proses dipulihkan manual (`php artisan schedule:clear-cache`). Perilaku yang berjalan disahkan. | Perilaku yang berjalan disahkan; tanpa perubahan. |
| **K5** | **(a)** Dibiarkan. Tidak ada PR yang menyentuh jalur uang untuk ini. | Tanpa perubahan; jejak saat fitur mati tetap tertulis jujur di checklist. |
| **K6** | **Opsi 2:** `capture` dengan `fraud_status` `challenge` atau `deny` **ditahan di web**, tidak dikirim ke FMS (sesuai kontrak §7). Dikerjakan **di PR #67 ini** (bagian 1). | Dikerjakan di PR #67 (bagian 1 `docs/TUGAS-DEVELOPER-K6-DAN-KEPUTUSAN-CEO.md`): alasan lokal baru `FRAUD_BELUM_ACCEPT`. Perilaku barunya di bagian K6 di bawah. Jalur uang tidak disentuh; tanpa migrasi. |
| Lampiran (11 pertanyaan PR #68) | Nilai bawaan yang sudah dipakai **diterima semua**. | Tanpa perubahan. |

## Keadaan nyata yang dipakai dokumen ini

Audit 23 Des menulis sebelum deploy. `docs/LOG-DEPLOY-PRODUKSI.md` mencatat keadaan yang lebih baru, dan dokumen ini mengikuti log itu:

| Hal | Asumsi audit | Keadaan menurut log deploy (24 Des 2026, sekitar 05.30 WIB, `6bf53d9`) |
|---|---|---|
| PR #66 dan #68 | Sudah di-merge | **Sudah dipasang di produksi.** Fitur FMS tetap mati (`FMS_ENABLED` dan `FMS_EMAIL_ENABLED` `false`) |
| Cron `schedule:run` web utama | Akan berjalan untuk pertama kali dan belum punya prosedur pengaman (T68-3) | **Sudah terpasang dan berjalan.** `app:cek-jadwal` (24 Des 05.41 WIB): `proc_open tersedia: tidak`, mode `in-process`; `payments:sync-pending` berhasil 05.40 WIB |
| D15 (versi database dan format baris) | Belum dijawab (K4 di audit) | **Sudah dijawab 23 Des:** MariaDB 10.11.20, `innodb_default_row_format` = dynamic. Karena itu tidak ada butir D15 di dokumen ini |
| Nomor butir | Audit memakai K1 sampai K5 | Dokumen ini memakai nomor instruksi perbaikan 05 bagian 6 (berkasnya di luar repositori): K2 (pesanan sebelum go-live), K3 (program tanpa jadwal), K4 (dua penyimpangan PR #68), K5 (K-W6). **K6** ditambahkan 24 Des 2026 dari review PR #67 (perilaku kode yang berbeda dari kontrak §7, bagian K6; diputuskan CEO 24 Des 2026). K1 (billing GitHub) bukan keputusan developer dan tidak dibahas di sini |

**Yang tidak dapat dibuka dari sesi ini:** isi keputusan FMS #104 sampai #141, kontrak FMS v1.2 secara utuh (repositori ini hanya memuat kutipan bagian 7 di `tests/Fixtures/fms/kontrak-v1.2-katalog-error.md`), perilaku nyata FMS, dan data produksi. Setiap hal yang bergantung pada itu ditandai "tidak terverifikasi". Dokumen ini tidak memuat angka produksi.

## Ringkasan

| Butir | Pertanyaan (saat diajukan) | Rekomendasi developer | Keputusan CEO (24 Des 2026) |
|---|---|---|---|
| **K2** | Pembayaran web yang terjadi antara 1 Januari 2027 dan hari integrasi dinyalakan: dicatat **manual** oleh Finance, atau dikirim **otomatis** untuk bulan yang belum ditutup? | Otomatis untuk bulan yang belum ditutup, **bersyarat** (lima hal dikonfirmasi sesi audit FMS). Bila syarat belum terkonfirmasi saat dinyalakan, pakai manual (tanpa perubahan perilaku kode; pembayaran jeda dicatat Finance dan bisa terlewat bila tidak dikerjakan, karena web tidak memberi pengingat) | **Opsi 2 bersyarat**: otomatis untuk bulan yang belum ditutup bila kelima hal di K2 (ii) dikonfirmasi tertulis oleh tim FMS dan `fms:cocokkan-outbox --dry-run` dibaca pada hari integrasi dinyalakan; bila satu saja syarat belum terkonfirmasi pada hari itu, **Opsi 1 (manual)**. Tanggal web dan kredensial FMS wajib sama pada kedua opsi |
| **K3** | Pesanan pertama tiap program tanpa jadwal tertahan di kotak Pengecualian FMS sampai Finance menandai produknya. Opsi A, B, C, atau D (rincian di bagian K3)? | **Opsi A: terima**, tanpa kode, dengan daftar program dari kueri di bawah supaya Finance siap | **Opsi A**: diterima tanpa kode; daftar program dari kueri K3 diserahkan ke Finance sebelum go-live |
| **K4a** | Data pribadi pada salinan beku pesanan dikosongkan 90 hari sejak dibuat, atau 90 hari sesudah selesai? | Setujui "sejak dibuat" (yang sudah berjalan) | **(a)**: 90 hari sejak baris dibuat (yang berjalan) |
| **K4b** | Galat fatal pada tugas terjadwal menahan kunci pengaman sampai 10 sampai 30 menit; pemulihannya perintah manual. Diterima? | Setujui | **(a)**: dipulihkan manual dengan `php artisan schedule:clear-cache`; perilaku yang berjalan disahkan |
| **K5** | Rapikan "jejak kecil saat fitur mati" (K-W6)? | Biarkan | **(a)**: dibiarkan; tidak ada PR yang menyentuh jalur uang untuk ini |
| **K6** | Kartu `capture` dengan fraud status `challenge` atau `deny` yang sampai ke pembangun payload (lewat Bangun ulang atau pencocok) dikirim apa adanya agar FMS menolak, padahal kontrak §7 meminta web tidak mengirimnya. Dipertahankan atau ditahan? | Tahan (sesuai kontrak §7), tetapi **bukan tanpa kode**: perubahan kecil di `FmsPayloadBuilder` dan tesnya (bukan jalur uang). Perilaku kode PR #67 sebelum keputusan (belum di `main` dan belum di produksi; fitur FMS juga mati): paling buruk satu penolakan di FMS per kejadian | **Opsi 2**: ditahan di web, tidak dikirim ke FMS (sesuai kontrak §7); dikerjakan di PR #67 |
| **Lampiran** | 11 pertanyaan kecil PR #68 yang sudah memakai nilai bawaan | Tidak perlu dijawab satu per satu bila bawaan diterima | Nilai bawaan yang sudah dipakai **diterima semua** |

## Glosarium singkat

Istilah teknis yang dipakai di butir di bawah. Penjelasan ini hanya untuk membaca dokumen; tidak mengubah isi pertanyaan atau rekomendasi.

| Istilah | Arti singkat |
|---|---|
| Antrean FMS (`fms_outbox`) | Tabel di web yang berisi satu baris untuk tiap pembayaran Midtrans yang dilaporkan ke FMS, beserta statusnya |
| Salinan beku (payload) | Isi pembayaran (program, harga, dan data peserta: nama, email, telepon) yang disimpan pada baris antrean saat dibuat dan dikirim apa adanya ke FMS |
| Status akhir | Baris yang sudah selesai: "Invoice terbit" (`SENT`), "Ditangani manual" (`DISMISSED`), atau "Diabaikan" (`IGNORED`) |
| Perlu tindakan (`NEEDS_ADMIN`) | Baris yang tidak dikirim ulang otomatis dan menunggu admin atau Finance |
| Kotak Pengecualian FMS | Daftar di FMS untuk kiriman web yang ditolak dan perlu ditangani Finance (menurut audit; sisi FMS tidak terverifikasi dari repositori) |
| Pencocok (`fms:cocokkan-outbox`) | Tugas terjadwal tiap jam yang membuatkan baris antrean untuk pembayaran yang terlewat |
| Webhook | Pemberitahuan otomatis dari Midtrans ke web saat status pembayaran berubah; jalur utama pencatatan pembayaran |
| `capture`, fraud status | `capture` adalah status transaksi kartu dari Midtrans dan belum tentu lunas; hasil pemeriksaan penipuan (fraud status) menentukan: `accept` (diterima), `challenge` (perlu ditinjau di dasbor Midtrans), `deny` (ditolak) |
| Kunci pengaman (`withoutOverlapping`) | Penanda yang mencegah satu tugas terjadwal berjalan dobel; kedaluwarsa sendiri setelah 10 atau 30 menit |
| Galat fatal | Kegagalan PHP yang mematikan proses seketika (misalnya memori habis atau `exit()`) dan tidak dapat ditangkap kode |
| Mode dalam-proses (`proc_open`) | Karena hosting mematikan `proc_open` (fungsi PHP untuk menjalankan proses lain), semua tugas terjadwal berjalan berurutan di dalam satu proses `schedule:run` |
| `information_schema` | Katalog bawaan database yang berisi daftar tabel dan kolom, bukan data pesanan atau peserta |
| `TAK_DIKENAL` | Status pada pencocokan settlement untuk transaksi Midtrans yang tidak ada di FMS (menurut audit) |
| "Diakui saat terbit" | Penanda pada produk di FMS: pendapatannya diakui saat invoice terbit, sehingga tidak butuh periode pelaksanaan program (rincian di FMS tidak terverifikasi dari repositori) |

---

## K2. Pembayaran web sebelum tanggal go-live: manual atau otomatis untuk bulan terbuka

**Intinya untuk CEO.** Integrasi baru dinyalakan sesudah tahun 2027 berjalan (menunggu tutup buku Januari). Pembayaran peserta yang terjadi di jeda itu belum masuk FMS. Pertanyaannya: Finance mencatatnya satu per satu (seperti sekarang), atau web mengirimkannya otomatis untuk bulan-bulan yang bukunya belum ditutup (mengikuti #125 untuk LMS)? Kode web **sudah mendukung keduanya** dengan satu setelan, `FMS_GO_LIVE_DATE`. Yang menentukan adalah cocok-tidaknya tanggal itu dengan FMS, dan beban kerja Finance.

**Pertanyaan.** Untuk pembayaran Midtrans (DP atau lunas) yang tercatat dari 1 Januari 2027 sampai hari integrasi dinyalakan: Opsi 1 manual, atau Opsi 2 otomatis untuk bulan yang belum ditutup (bulan yang sudah ditutup tetap manual)?

### Fakta dari kode

Berkas: `app/Services/Fms/FmsOutboxService.php` (`layak`), `app/Services/Fms/FmsKonfigurasi.php` (`goLive`, `sesudahGoLive`), `app/Services/Fms/FmsPencocokOutbox.php` dan `app/Console/Commands/FmsCocokkanOutbox.php`, `app/Services/Fms/FmsPayloadBuilder.php`, `app/Services/Fms/FmsAlasan.php`, `config/fms.php`, `app/Console/Kernel.php`.

1. **Yang diperiksa adalah tanggal dan jam pembayaran, bukan tanggal pendaftaran.** Sebuah pembayaran dikirim hanya bila `dibayar_at` sama dengan atau sesudah 00.00 WIB pada `FMS_GO_LIVE_DATE`. Pesanan yang didaftarkan lebih awal tetapi dibayar sesudahnya ikut dikirim (tanggal pendaftarannya dibawa sebagai `registeredAt`). Pesanan gratis, manual, input admin, pembayaran yang dibatalkan, pelunasan, dan refund tidak pernah dikirim pada fase 1.
2. **Hanya ada satu setelan.** Tidak ada saklar "otomatis" atau "manual". `FMS_GO_LIVE_DATE` kosong berarti seluruh fitur mati. Tanggal diisi pemilik **bersamaan** dengan menyalakan integrasi, paling akhir.
3. **Pembayaran sebelum tanggal itu tidak pernah dikirim dan tidak pernah dibuatkan baris**, juga oleh pencocok otomatis. `fms:cocokkan-outbox --sejak` hanya dapat **mempersempit** jendela; ia tidak pernah bisa lebih awal dari `FMS_GO_LIVE_DATE`.
4. **Pembayaran sesudah tanggal itu, yang terjadi saat fitur belum menyala, dibuatkan barisnya oleh pencocok per jam** (menit ke-00). Satu putaran memproses paling banyak 200 pembayaran (urut tanggal bayar), hanya yang sudah berumur lebih dari 5 menit. Pengirim mengirim paling banyak 25 baris per menit (bawaan `FMS_BATCH`). Baris susulan **tidak memicu email otomatis ke peserta** (status "Email tidak dikirim"); admin masih dapat memakai "Kirim ulang email" per baris. `--dry-run` mendaftar kandidat tanpa menulis apa pun, tetapi hanya berguna bila dijalankan sebelum putaran per jam berikutnya.
5. **FMS punya penolakan sendiri yang bergantung tanggal** (teks resminya ada di `FmsAlasan`):
   - `BEFORE_GO_LIVE`: pembayaran terjadi sebelum tanggal go-live **kredensial web di FMS**. Barisnya menjadi "Diabaikan" dan **tidak masuk kotak Pengecualian FMS**, jadi tidak ada yang diberi tahu.
   - `BOOKS_CLOSED`: tanggal pembayaran ada di periode buku yang sudah ditutup. Barisnya "Perlu tindakan" sampai Finance membuka periodenya.
   - `ACCOUNT_OPENING_DATE`: tanggal pembayaran sama dengan atau sebelum tanggal saldo awal akun penerima.
6. Komentar di `config/fms.php` menegaskan: `FMS_GO_LIVE_DATE` di web **harus sama** dengan tanggal go-live kredensial di FMS.

### (i) Apa yang dilakukan kode pada dua cara mengisi tanggal

| | Opsi 1: tanggal = hari integrasi dinyalakan (manual) | Opsi 2: tanggal = awal bulan terbuka paling awal (otomatis) |
|---|---|---|
| Pembayaran sebelum tanggal itu | Tidak pernah dikirim | Tidak pernah dikirim (bulan yang sudah ditutup tetap manual) |
| Pembayaran dari tanggal itu sampai integrasi menyala | Tidak ada selang (pembayaran pada hari yang sama sebelum menyala tetap disusulkan pencocok) | Disusulkan pencocok per jam, urut tanggal bayar, maksimal 200 per putaran; email ke peserta tidak dikirim otomatis |
| Pembayaran sesudah menyala | Dikirim otomatis | Dikirim otomatis |
| Contoh bila saat dinyalakan buku bulan M sudah ditutup dan bulan M+1 masih terbuka | Semua pembayaran sebelum hari menyala (termasuk bulan M dan M+1) dicatat Finance | Pembayaran bulan M dan bulan-bulan sebelumnya (sejak 1 Jan 2027) dicatat Finance; pembayaran sejak hari pertama bulan M+1 masuk otomatis. Ini hanya contoh cara membaca, bukan tanggal |

Opsi lain, **mengirim juga bulan yang sudah ditutup**, tidak disarankan: FMS menjawab `BOOKS_CLOSED` untuk tiap pembayaran di periode tertutup, sehingga kotak Pengecualian penuh sampai Finance membuka kembali buku yang sudah ditutup.

### (ii) Hubungan dengan tanggal go-live kredensial di FMS

Tanggal web dan tanggal kredensial FMS harus **sama**. Bila berbeda, akibatnya berlawanan arah dan keduanya diam-diam:

| Keadaan | Akibat |
|---|---|
| Tanggal web **lebih awal** daripada tanggal kredensial FMS | Web mengirim pembayaran di selang itu, FMS menolak `BEFORE_GO_LIVE`, baris web menjadi "Diabaikan". Tidak ada invoice di FMS dan tidak ada peringatan di kotak Pengecualian |
| Tanggal web **lebih lambat** daripada tanggal kredensial FMS | Pembayaran di selang itu tidak pernah dikirim web dan tidak dibuatkan baris. Dari sisi FMS pembayaran itu sah dikirim, tetapi web tidak pernah mengirimnya. Tidak ada jejak di web maupun di kotak Pengecualian FMS; baru terlihat di pencocokan settlement |

**Yang perlu disepakati dengan sesi audit FMS (semua tidak terverifikasi dari sisi web):**

1. Tanggal go-live kredensial HMAC web di FMS, dan bahwa tanggal itu sama persis dengan `FMS_GO_LIVE_DATE` yang nanti diisi pemilik.
2. Apakah `BEFORE_GO_LIVE` di FMS benar-benar diukur dari tanggal **bayar** (`paidAt`, seperti yang diperiksa web) dan bukan tanggal **daftar** (`registeredAt`). Kutipan kontrak bagian 7 di repositori menyebutnya "`paidAt` sebelum go-live", dan teks galat di web juga menyebut tanggal pembayaran; yang belum terverifikasi hanya apakah perilaku FMS sungguhan sama dengan kutipan itu.
3. Pesanan yang **didaftarkan di bulan yang sudah ditutup tetapi dibayar di bulan terbuka**: apakah FMS menanggalkan invoice-nya menurut tanggal daftar (bisa kena `BOOKS_CLOSED`) atau tanggal bayar.
4. Bahwa FMS menerima pembayaran bertanggal mundur ke bulan yang belum ditutup (inti #125 untuk LMS), dan tanggal saldo awal akun "Midtrans (dalam penyelesaian)" tidak lebih lambat daripada pembayaran paling awal yang akan dikirim (jika tidak: `ACCOUNT_OPENING_DATE`).
5. Bagaimana laporan settlement harian (#113) memperlakukan transaksi sebelum tanggal go-live: apakah ada status khusus selain `TAK_DIKENAL`, supaya kotak tidak dibanjiri.

### (iii) Akibat pada laporan settlement Midtrans harian (#113)

Keputusan #113 mengharuskan pembayaran web dicocokkan **setiap hari** dengan laporan settlement Midtrans (pelaksana Alfina Nur Atika, cadangan Elva Aditya, #117). Laporan itu memuat **semua** transaksi akun Midtrans. Transaksi yang tidak ada di FMS tampil `TAK_DIKENAL` sampai dicatat (menurut audit; sisi FMS tidak dapat dibuka dari sini).

- **Opsi 1 (manual):** semua transaksi dari 1 Januari sampai hari integrasi menyala tampil `TAK_DIKENAL` sampai Finance mencatat satu per satu. Pencocokan harian dimulai dengan antrean tunggakan sebesar jumlah transaksi di jeda itu.
- **Opsi 2 (otomatis untuk bulan terbuka):** hanya transaksi bulan yang sudah ditutup yang tampil `TAK_DIKENAL`. Transaksi bulan terbuka disusulkan bertahap oleh pencocok per jam, maksimal 200 per putaran, jadi lama penyusulan kira-kira jumlah pembayaran jeda dibagi 200, dalam jam. Dokumen ini tidak punya angka volume; kueri Q-K2 di bawah memberi gambaran laju bulanan.

### (iv) Pekerjaan Finance bila manual (perkiraan dari kode web; prosedur pasti milik Finance dan FMS)

Untuk **setiap** pembayaran Midtrans di jeda itu (DP dan pembayaran lunas masing-masing satu): mencatat invoice peserta (program, harga, diskon) dan pembayarannya ke akun penampung Midtrans, lalu mencocokkannya dengan laporan settlement. Karena buku akrual berlaku sejak 1 Januari 2027, invoice juga wajib punya periode pelaksanaan program; untuk program belajar mandiri itu **pertanyaan akuntansi yang sama dengan K3**, jadi opsi manual tidak menghindarinya. Halaman admin web tidak memberi pengingat untuk pembayaran sebelum go-live (lencana "-", karena pesanannya tidak punya baris antrean); daftarnya harus diambil dari Riwayat Pembayaran.

**Gambaran jumlahnya** dapat diambil dari kueri baca-saja di bawah. Angkanya laju **bulan-bulan lalu**, bukan perkiraan bulan mendatang, dan tidak diisi di dokumen ini.

```sql
-- Q-K2: gambaran beban Finance: pembayaran Midtrans (DP atau penuh) per bulan, 6 bulan terakhir.
-- Hanya SELECT. Aturan mengikuti FmsOutboxService::layak dengan dua perbedaan: (1) tanggal go-live tidak dipakai;
-- (2) pesanan terhapus-lunak TIDAK dihitung (layak() tidak memeriksa deleted_at, dan pencocok tetap membuatkan baris
-- untuk pembayaran dari pesanan terhapus-lunak, jadi angka ini bisa sedikit lebih kecil dari yang akan dikirim).
-- "Hari ini" dihitung dalam WIB (Laravel menyimpan waktu dalam WIB), bukan zona sesi database.
SELECT
    DATE_FORMAT(pp.dibayar_at, '%Y-%m')                  AS bulan,
    SUM(CASE WHEN pp.jenis = 'dp' THEN 1 ELSE 0 END)     AS pembayaran_dp,
    SUM(CASE WHEN pp.jenis = 'penuh' THEN 1 ELSE 0 END)  AS pembayaran_penuh,
    COUNT(*)                                             AS total_pembayaran,
    SUM(pp.nominal)                                      AS total_nominal_rupiah
FROM pembayaran_pesanan pp
JOIN pesan_programs o ON o.id = pp.pesan_program_id
WHERE pp.sumber = 'midtrans'
  AND pp.jenis IN ('dp', 'penuh')
  AND pp.dibatalkan_at IS NULL
  AND o.deleted_at IS NULL
  AND (o.payment_type IS NULL OR o.payment_type NOT IN ('free', 'manual'))
  AND o.dibuat_oleh IS NULL
  AND pp.dibayar_at >= DATE_SUB(DATE_FORMAT(DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 HOUR)), '%Y-%m-01'), INTERVAL 5 MONTH)
GROUP BY DATE_FORMAT(pp.dibayar_at, '%Y-%m')
ORDER BY bulan;
```

Satu baris per bulan yang punya pembayaran (bulan tanpa pembayaran tidak muncul). `total_nominal_rupiah` adalah nominal tanpa biaya layanan. Pembayaran dari pesanan yang sudah dihapus-lunak tidak ikut terhitung (lihat komentar kueri), dan jendela enam bulan dimulai dari tanggal 1 bulan ini menurut WIB. Tanggal "sekarang" dihitung dalam WIB dengan cara yang sama seperti kueri (a) di checklist A-0.3 (`UTC_TIMESTAMP()` ditambah 7 jam); jendelanya sendiri berbeda (kueri (a) memakai jendela 72 jam). Kueri ini dijalankan di produksi oleh Administrator atau hosting; developer tidak punya akses data produksi dan tidak mengaku punya angkanya. Divalidasi di MariaDB lokal (lihat "Validasi kueri" di bawah K3).

### Opsi dan akibat

| | Opsi 1: manual (keadaan sekarang) | Opsi 2: otomatis untuk bulan terbuka |
|---|---|---|
| Perubahan kode | Tidak ada | Tidak ada; hanya isi tanggal saat go-live |
| Beban Finance | Mencatat tiap pembayaran jeda satu per satu | Hanya bulan yang sudah ditutup yang manual |
| Settlement harian (#113) | Tunggakan `TAK_DIKENAL` sebanyak transaksi jeda | Tunggakan hanya bulan tertutup; sisanya disusulkan bertahap, kira-kira jumlah pembayaran dibagi 200, dalam jam |
| Risiko | Pekerjaan manual banyak dan mudah terlewat; tidak ada pengingat di web. Tanggal web wajib sama dengan tanggal kredensial FMS juga pada opsi ini (tabel di (ii)) | Bergantung pada lima kesepakatan di (ii). Bila tanggal tidak sama dengan FMS, pembayaran hilang diam-diam (tabel di (ii)) |
| Email ke peserta | Tidak ada email otomatis untuk pembayaran jeda | Tidak ada email otomatis untuk baris susulan; admin dapat mengirim ulang per baris |
| Mudah diubah kemudian? | Ya: tanggal dapat diganti ke tanggal yang lebih awal bila FMS sudah siap, dan pencocok menyusulkan pembayaran yang terlewat | Tanggal dapat diganti, tetapi baris yang sudah dibuat atau terkirim tidak ditarik kembali; baris yang sudah ditolak `BEFORE_GO_LIVE` ("Diabaikan") perlu dikirim ulang per baris setelah tanggal di FMS diperbaiki |

### Rekomendasi developer

**Opsi 2, dengan syarat:** kelima hal di (ii) dikonfirmasi tertulis oleh sesi audit FMS, dan `fms:cocokkan-outbox --dry-run` dibaca dulu pada hari integrasi dinyalakan (langkah itu sudah ada di checklist go-live). **Bila ada satu saja yang belum terkonfirmasi saat itu, pakai Opsi 1**: perilaku kode tidak berubah, tetapi pembayaran jeda dicatat Finance satu per satu (tampil `TAK_DIKENAL` di settlement sampai dicatat) dan bisa terlewat bila tidak dikerjakan, karena web tidak memberi pengingat. Kesamaan tanggal web dengan tanggal kredensial FMS tetap dibutuhkan pada kedua opsi (tabel di (ii)). `FMS_GO_LIVE_DATE` tetap kosong di berkas terlacak dan tidak ada nilai `--sejak` yang ditulis di dokumen mana pun; tanggalnya diisi pemilik saat go-live.

**Teks terkait K2 (sudah diganti sesuai keputusan, 24 Des 2026).** `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` bagian 3 butir 9 dan keputusan D11 (disetujui 22 Des 2026, sebelum K-U1 dicabut) semula merekomendasikan menyamakan `FMS_GO_LIVE_DATE` dengan **hari** `FMS_ENABLED=true` diisi. Itu persis definisi **Opsi 1** di tabel (i): pembayaran sebelum hari menyala tidak dikirim dan dicatat Finance manual. Keduanya kini menulis dua jalur: (a) semua syarat K2 terkonfirmasi (Opsi 2): tanggal = hari pertama bulan terbuka paling awal, sama dengan tanggal kredensial FMS, dan pembayaran lama disusulkan pencocok per jam; (b) belum terkonfirmasi (Opsi 1): tanggal = hari integrasi dinyalakan, dan pembayaran sebelumnya dicatat manual oleh Finance. Checklist bagian 3 butir 8 dan 11 disesuaikan, dan gerbang go-live (bagian 1) memuat butir "Lima syarat K2 dikonfirmasi tertulis oleh tim FMS (atau diputuskan jalur manual)".

**Keputusan CEO (24 Des 2026): Opsi 2 bersyarat.** Pembayaran web sejak 1 Jan 2027 untuk bulan yang bukunya belum ditutup **dikirim otomatis**, dengan syarat kelima hal di bagian K2 (ii) dikonfirmasi tertulis oleh tim FMS dan `fms:cocokkan-outbox --dry-run` dibaca pada hari integrasi dinyalakan. Bila satu saja syarat belum terkonfirmasi pada hari itu, berlaku **Opsi 1 (manual)**. Tanggal di web dan di kredensial FMS wajib sama pada kedua opsi. Keputusan ini menetapkan aturan, **bukan tanggal**: tidak ada tanggal go-live atau nilai `--sejak` yang ditulis, dan konfirmasi tertulis tim FMS atas kelima hal itu tidak tercatat di repositori ini (kelimanya tetap tidak terverifikasi dari sisi web).

**Catatan pelaksanaan dry-run (24 Des 2026).** Dua batasan kode yang perlu diketahui pembaca keputusan ini; rinciannya di `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` bagian 3 butir 11. (1) Perintah `fms:cocokkan-outbox` keluar dengan "nonaktif" selama fitur belum menyala, jadi kata "dibaca dulu sebelum menyalakan" dalam instruksi tugas developer tidak dapat dipenuhi persis; urutannya menjadi **nyalakan, lalu baca dry-run sebelum menit ke-00 berikutnya, dan matikan lagi bila daftarnya tidak sesuai jalur** (menyalakan segera sesudah menit ke-00 menyisakan sekitar 50 menit). Syarat keputusan CEO, "dibaca pada hari integrasi dinyalakan", tetap terpenuhi. (2) `--limit` bawaan 200 memotong daftar dry-run dan angka `kandidat=`; untuk tunggakan yang mungkin lebih dari 200 baris, dry-run dijalankan dengan `--limit` jauh lebih besar (tidak menulis apa pun).

---

## K3. Kebijakan produk `WEB-<id>` untuk program tanpa jadwal (usulan FMS W-12)

**Intinya untuk CEO.** Sejak buku akrual berlaku (1 Januari 2027), FMS mewajibkan setiap invoice punya periode pelaksanaan program. Program belajar mandiri (e-learning) tidak punya tanggal mulai dan selesai yang bisa dipakai, sehingga **pesanan pertama tiap program seperti itu tertahan** di kotak Pengecualian FMS sampai Finance menandai produk program itu "diakui saat terbit". Produk baru ada di FMS **setelah** pesanan pertama ditolak, jadi tidak bisa disiapkan sebelumnya. Peserta sudah membayar; yang tertunda hanya terbitnya invoice dan email. Setelah ditandai, pesanan berikutnya program itu lolos otomatis.

**Pertanyaan.** Untuk program belajar mandiri yang pesanan pertamanya tertahan di FMS, mana yang dipilih: Opsi A (diterima apa adanya, tanpa kode), Opsi B (web mengirim periode buatan), Opsi C (web menahan pesanan tanpa periode, Finance mencatat manual), atau Opsi D (pengalihan e-learning ke checkout LMS)? Rekomendasi developer ada di bagian Rekomendasi.

### Fakta dari kode

Berkas: `app/Services/Fms/FmsPayloadBuilder.php` (`jadwal`), `app/Models/ProgramSchedule.php` (`isSelfPaced`), `app/Actions/Program/CreateDefaultSchedule.php`, `app/Http/Controllers/ProgramController.php`, `app/Actions/Checkout/CreateRegistration.php`, `app/Models/Program.php` (`registrationSchedules`), `app/Services/Fms/FmsAlasan.php`, `app/Services/Fms/FmsPemeriksaStatus.php`.

1. **Kapan periode (`scheduleStart` dan `scheduleEnd`) tidak dikirim.** Web membaca jadwal yang **dipilih pesanan itu** dan membuang periodenya bila salah satu terpenuhi: pesanan tidak punya jadwal; tanggal mulai atau selesai kosong (satu sisi saja pun); jadwal berstatus self-paced, yaitu catatannya memuat "self-paced" (huruf besar atau kecil) atau selisih mulai dan selesai lebih dari 366 hari (selisih dihitung mutlak, tanpa melihat urutan tanggal); atau rentang lebih dari 366 hari kalender inklusif menurut tanggal WIB. Jadwal yang terbalik (selesai sebelum mulai) dengan selisih sampai 366 hari **tetap dikirim** dan ditolak FMS dengan alasan lain, `PROGRAM_PERIOD_INVALID`, yang diperbaiki admin di web. Jadwal terbalik dengan selisih lebih dari 366 hari dianggap self-paced, sehingga periodenya dibuang seperti jadwal tanpa periode lain.
2. **Jadwal Self-Paced dibuat otomatis** untuk program yang punya `lms_course_id` (program dari webhook LMS dan program yang diberi ID kursus LMS di form admin): mulai sekarang, selesai 10 tahun lagi, catatan "Online Self-Paced Learning - Belajar Mandiri". Jadwal itu hanya dibuat bila program belum punya jadwal sama sekali.
3. **Pendaftar wajib memilih satu jadwal terbuka** (status `open` dan belum lewat). Jadi "program tanpa jadwal" di praktik berarti **jadwal yang bisa dipilih tidak punya periode yang dipakai FMS**, bukan program tanpa baris jadwal. Satu program bisa **campuran**: punya kelas bertanggal dan jadwal Self-Paced (mis. program sertifikasi yang ditautkan ke LMS). Pesanan yang memilih jadwal Self-Paced-nya tertahan; pesanan yang memilih kelas bertanggal lolos.
4. **Alasan penolakan `PROGRAM_PERIOD_REQUIRED`** menjadi "Perlu tindakan" permanen sampai diperbaiki; web tidak mencoba ulang. Teks di `FmsAlasan` sekarang: *"... Program berjadwal: perbaiki jadwalnya di web, bangun ulang, lalu kirim ulang. Program tanpa jadwal: Finance menandai produknya "diakui saat terbit" di FMS lalu menekan "Proses ulang"."* Teks itu **sudah mengandaikan Opsi A**.
5. Setelah Finance menekan "Proses ulang", web memeriksa FMS tiap 30 menit dan menandai baris selesai sendiri (`fms:periksa-status`).
6. Produk di FMS bernama `WEB-<id>`, dengan `<id>` = id program di web (`program.id` pada payload). Penyusunan kode itu di sisi FMS tidak dapat diverifikasi dari sini.

### Opsi dan akibat

| | A: terima (menurut audit: usulan FMS W-12) | B: web mengirim periode buatan untuk program belajar mandiri | C: web menahan pesanan tanpa periode, Finance mencatat manual | D: hidupkan kembali pengalihan e-learning ke checkout LMS (W-2) |
|---|---|---|---|---|
| Cara kerja | Tidak ada kode. Pesanan pertama tiap program tertahan; Finance menandai produknya lalu memproses ulang | Web mengisi tanggal mulai dan selesai sendiri, mis. masa akses | `layak()` tidak melaporkan pesanan yang jadwalnya tanpa periode | Penjualan e-learning murni pindah ke LMS; web tidak lagi menerima pesanannya |
| Kode | Nol | Ya, di pembangun payload | Ya, satu syarat di `layak()` | Ya (paket W-2; 3 sampai 5 hari-developer menurut usulan W-2 21 Des), sudah ditunda pemilik |
| Beban Finance | Satu tindakan per program baru yang terjual; berulang tiap ada program baru | Nol di FMS | Mencatat tiap pesanan manual, tanpa daftar tunggu | Berkurang untuk e-learning murni; program sertifikasi bertaut LMS dengan jadwal Self-Paced tetap terkena |
| Risiko | Peserta menunggu invoice sampai Finance bertindak; kotak Pengecualian harus bersih sebelum tutup buku dan ditinjau harian (ringkasan #107 di repo; isi aslinya tidak terverifikasi) | Periode menentukan kapan pendapatan diakui, jadi aturannya perlu ditetapkan tertulis oleh Finance atau akuntan; tanpa aturan itu web tidak boleh menetapkannya. Rentang di atas 366 hari tidak dianggap jadwal oleh FMS (menurut komentar kode, kontrak §5.1), jadi 10 tahun tidak bisa dipakai. Itu keputusan akuntansi, bukan keputusan developer | Pesanan itu tidak masuk antrean FMS, jadi tidak ada daftar tunggu maupun pengingat di web; Finance mencatatnya manual dan settlement menampilkannya sebagai `TAK_DIKENAL` sampai dicatat. Invoice otomatis tidak terbit untuk pesanan tersebut | Bergantung pada kesiapan checkout LMS dan SEO; keputusan terpisah yang sudah ditunda |
| Pendapat developer | **Dianjurkan** | Tidak dianjurkan kecuali Finance menetapkan aturan periode tertulis | Tidak dianjurkan | Bukan alternatif jangka dekat |

Satu cara yang **tidak tersedia**: Finance menyiapkan produk `WEB-<id>` lebih dulu. Menurut jawaban sesi audit FMS (dikutip audit 23 Des; berkasnya tidak dapat dibuka dari sini), produk baru ada setelah pesanan pertama ditolak. Bila ada kalimat di dokumen web yang menyuruh Finance menyiapkan produk lebih dulu, itu dikoreksi pada paket dokumen (W-B), bukan di sini.

**Hal yang tidak terverifikasi dan perlu dijawab sesi audit FMS sebelum Opsi A dijalankan:**

1. Untuk program **campuran**: apakah menandai produk "diakui saat terbit" juga mengubah cara FMS mengakui pesanan yang **punya** periode kelas (semua pesanan program itu ikut diakui saat terbit)? Bila ya, Finance perlu tahu sebelum menandai produk program campuran.
2. Prosedur persis "Proses ulang" untuk beberapa baris tertahan pada produk yang sama (satu per satu atau massal).
3. Apakah produk dapat ditandai sebelum pesanan pertama ditolak (jawaban FMS: tidak).

### Kueri: program yang akan memunculkan produk `WEB-<id>`

Daftar ini supaya Finance tahu **lebih dulu** produk mana yang akan muncul, dan seberapa sering. Hanya `SELECT`, tanpa data pribadi peserta (hanya id dan judul program serta jumlah). Dijalankan di produksi oleh **Administrator atau hosting** (phpMyAdmin, tab SQL, tempel seluruh blok, jalankan sekali). Developer tidak punya akses data produksi dan tidak mengaku punya angkanya.

```sql
-- Q-K3: program aktif yang pesanannya berisiko ditolak FMS dengan PROGRAM_PERIOD_REQUIRED.
-- Hanya SELECT. Tanpa data pribadi peserta. Satu pernyataan; jalankan apa adanya.
SELECT
    p.id                                         AS program_id,
    CONCAT('WEB-', p.id)                         AS kode_produk_fms,
    p.title                                      AS judul_program,
    CASE
        WHEN COALESCE(j.jadwal_terbuka_tanpa_periode, 0) = 0 THEN 'HANYA_RIWAYAT'
        WHEN COALESCE(j.jadwal_terbuka_berperiode, 0) = 0 THEN 'SEMUA_TANPA_PERIODE'
        ELSE 'CAMPURAN'
    END                                          AS kelas,
    COALESCE(j.jadwal_terbuka_berperiode, 0)     AS jadwal_terbuka_berperiode,
    COALESCE(j.jadwal_terbuka_tanpa_periode, 0)  AS jadwal_terbuka_tanpa_periode,
    COALESCE(b.pesanan_berbayar_90h, 0)          AS pesanan_berbayar_90h,
    COALESCE(b.pesanan_90h_tanpa_periode, 0)     AS pesanan_90h_tanpa_periode
FROM programs p
LEFT JOIN (
    -- Jadwal yang SEKARANG bisa dipilih pendaftar baru (status open, belum lewat), dipilah menurut ada-tidaknya periode.
    SELECT
        s.program_id,
        SUM(CASE WHEN (
                s.start_time IS NULL
                OR s.end_time IS NULL
                OR LOWER(IFNULL(s.notes, '')) LIKE '%self-paced%'
                OR ABS(TIMESTAMPDIFF(DAY, s.start_time, s.end_time)) > 366
                OR (DATE(s.end_time) >= DATE(s.start_time)
                    AND DATEDIFF(DATE(s.end_time), DATE(s.start_time)) + 1 > 366)
            ) THEN 0 ELSE 1 END) AS jadwal_terbuka_berperiode,
        SUM(CASE WHEN (
                s.start_time IS NULL
                OR s.end_time IS NULL
                OR LOWER(IFNULL(s.notes, '')) LIKE '%self-paced%'
                OR ABS(TIMESTAMPDIFF(DAY, s.start_time, s.end_time)) > 366
                OR (DATE(s.end_time) >= DATE(s.start_time)
                    AND DATEDIFF(DATE(s.end_time), DATE(s.start_time)) + 1 > 366)
            ) THEN 1 ELSE 0 END) AS jadwal_terbuka_tanpa_periode
    FROM program_schedules s
    WHERE s.deleted_at IS NULL
      AND s.status = 'open'
      AND (s.end_time IS NULL OR s.end_time >= NOW())
    GROUP BY s.program_id
) j ON j.program_id = p.id
LEFT JOIN (
    -- Pesanan berbayar 90 hari terakhir yang akan dilaporkan ke FMS (bukan manual, bukan gratis, bukan input admin).
    -- Jadwal pesanan dibaca tanpa menyaring jadwal yang sudah dihapus (sama dengan pembangun payload).
    -- Pesanan tanpa jadwal sama sekali (kolom jadwal kosong) ikut dihitung "tanpa periode".
    SELECT
        o.id_program,
        COUNT(*) AS pesanan_berbayar_90h,
        SUM(CASE WHEN (
                s.start_time IS NULL
                OR s.end_time IS NULL
                OR LOWER(IFNULL(s.notes, '')) LIKE '%self-paced%'
                OR ABS(TIMESTAMPDIFF(DAY, s.start_time, s.end_time)) > 366
                OR (DATE(s.end_time) >= DATE(s.start_time)
                    AND DATEDIFF(DATE(s.end_time), DATE(s.start_time)) + 1 > 366)
            ) THEN 1 ELSE 0 END) AS pesanan_90h_tanpa_periode
    FROM pesan_programs o
    LEFT JOIN program_schedules s ON s.id = o.program_schedule_id
    WHERE o.status IN ('paid_full', 'paid_dp', 'dp', 'full')
      AND o.deleted_at IS NULL
      AND (o.payment_type IS NULL OR o.payment_type NOT IN ('free', 'manual'))
      AND o.dibuat_oleh IS NULL
      AND COALESCE(o.paid_at, o.created_at) >= NOW() - INTERVAL 90 DAY
    GROUP BY o.id_program
) b ON b.id_program = p.id
WHERE p.deleted_at IS NULL
  AND p.status = 'active'
  AND (COALESCE(j.jadwal_terbuka_tanpa_periode, 0) > 0 OR COALESCE(b.pesanan_90h_tanpa_periode, 0) > 0)
ORDER BY
    CASE
        WHEN COALESCE(j.jadwal_terbuka_tanpa_periode, 0) = 0 THEN 3
        WHEN COALESCE(j.jadwal_terbuka_berperiode, 0) = 0 THEN 1
        ELSE 2
    END,
    COALESCE(b.pesanan_90h_tanpa_periode, 0) DESC,
    p.id;
```

**Cara membaca hasil.** Satu baris per program aktif yang berisiko. Nilai `status` program yang dipakai diambil dari kode: `active` dan `inactive` (form admin program dan webhook LMS); jadwal: `draft`, `open`, `closed`, `done` (migrasi `program_schedules`). Pesanan dihitung berstatus berbayar bila `paid_full`, `paid_dp`, `dp`, atau `full`.

| Kolom | Arti |
|---|---|
| `program_id`, `kode_produk_fms`, `judul_program` | Program di web dan nama produk yang akan muncul di FMS |
| `kelas` | `SEMUA_TANPA_PERIODE`: **semua** jadwal yang bisa dipilih pendaftar sekarang tanpa periode, jadi pesanan pertama **pasti** tertahan dan produknya pasti muncul. Ini daftar "program tanpa jadwal berperiode sah". `CAMPURAN`: ada kelas bertanggal dan ada yang tanpa periode; tertahan bila pendaftar memilih jadwal tanpa periode. `HANYA_RIWAYAT`: sekarang tidak ada jadwal terbuka tanpa periode, tetapi 90 hari terakhir ada pesanan berbayar yang jadwalnya tanpa periode (jadwal sudah ditutup atau dihapus, atau pesanan tanpa jadwal) |
| `jadwal_terbuka_berperiode`, `jadwal_terbuka_tanpa_periode` | Jumlah jadwal yang sekarang terbuka untuk pendaftar baru, dipilah menurut ada-tidaknya periode yang dipakai FMS |
| `pesanan_berbayar_90h` | Pesanan berbayar 90 hari terakhir yang akan dilaporkan ke FMS (bukan manual, bukan gratis, bukan input admin) |
| `pesanan_90h_tanpa_periode` | Dari angka di atas, yang jadwalnya tanpa periode: perkiraan jumlah baris yang tertahan di Pengecualian bila integrasi menyala hari ini dan produknya belum ditandai |

**Catatan keterbatasan:** (1) angka mengikuti status pesanan hari ini; pesanan yang dibayar lalu dibatalkan tidak terhitung, padahal FMS sudah menerima pembayarannya, jadi angka bisa sedikit di bawah kenyataan. (2) Jadwal terbalik (selesai sebelum mulai) dengan selisih sampai 366 hari tidak dihitung "tanpa periode", karena tanggalnya tetap dikirim dan masalahnya lain (`PROGRAM_PERIOD_INVALID`); jadwal terbalik dengan selisih lebih dari 366 hari dihitung "tanpa periode", sama dengan perilaku kode. (3) `NOW()` memakai jam server database; selisih beberapa jam hanya memengaruhi jadwal yang berakhir hari ini. (4) Hanya program berstatus `active`; hapus baris `AND p.status = 'active'` untuk menyertakan program nonaktif. (5) Jalankan ulang menjelang go-live; hasilnya berubah mengikuti penjualan dan jadwal.

Contoh bentuk keluaran pada **data uji buatan** (bukan angka produksi):

| program_id | kode_produk_fms | kelas | jadwal_terbuka_berperiode | jadwal_terbuka_tanpa_periode | pesanan_berbayar_90h | pesanan_90h_tanpa_periode |
|---|---|---|---|---|---|---|
| 101 | WEB-101 | SEMUA_TANPA_PERIODE | 0 | 1 | 6 | 6 |
| 106 | WEB-106 | CAMPURAN | 1 | 1 | 5 | 3 |
| 110 | WEB-110 | HANYA_RIWAYAT | 0 | 0 | 4 | 4 |

### Validasi kueri (dijalankan di mesin pengembangan, bukan di produksi)

- **Lingkungan:** MariaDB 10.11.14 lokal (produksi: 10.11.20), database sementara hasil `php artisan migrate --force` dari branch ini, PHP 8.1.2, `ONLY_FULL_GROUP_BY` dinyalakan. Database sementara sudah dihapus.
- **Data uji buatan:** 20 program (19 untuk kueri K3, satu untuk riwayat pembayaran K2). Mencakup jadwal Self-Paced (menurut catatan, huruf kecil, huruf besar, dan "Self Paced" tanpa tanda hubung yang **bukan** penanda), rentang 400 hari, batas 366 hari inklusif (sah) dan 367 (dibuang) termasuk pada tengah malam, satu sisi atau dua sisi kosong, jadwal terbalik dekat dan jauh, program campuran, program nonaktif, program dan jadwal terhapus lunak, jadwal ditutup, jadwal lewat, jadwal draft, pesanan tanpa jadwal, serta pesanan berstatus `paid_full`, `paid_dp`, `dp`, `full`, `pending`, `canceled`, di luar 90 hari, manual, gratis, input admin, terhapus lunak, dan `paid_at` kosong.
- **Pembanding ("oracle") adalah kode produksi sungguhan, bukan logika yang ditulis ulang:** payload JSON dari `FmsPayloadBuilder::bangun` (ada atau tidaknya `scheduleStart` dan `scheduleEnd`), `FmsPayloadBuilder::jadwal` lewat refleksi, `Program::registrationSchedules`, dan `FmsOutboxService::layak`.
- **Hasil:** kueri K3 menghasilkan **12 program, semua kolom sama** dengan pembanding (kelas, jadwal terbuka berperiode dan tanpa periode, pesanan berbayar, pesanan tanpa periode). Kueri K2 menghasilkan lima bulan yang sama persis (DP, penuh, total, nominal) dengan `FmsOutboxService::layak`.
- **Uji ketajaman:** 12 versi kueri K3 yang sengaja dirusak (mis. batas 366 menjadi 365, penyaring catatan, status, `dibuat_oleh`, `deleted_at`, `paid_at`, status jadwal, akhir jadwal) dan 6 versi kueri K2 yang dirusak **semuanya terdeteksi**. Awalnya tiga perusakan lolos (batas selisih mutlak pada jadwal terbalik jauh, jendela enam bulan, dan sumber buku), dan data uji ditambah (jadwal terbalik jauh; pembayaran di batas jendela enam bulan dan buku manual pada pesanan online) sampai semuanya terdeteksi.
- **Validasi ulang kueri K2 (24 Des 2026, MariaDB 10.11.14, PHP 8.1.2):** setelah jendela enam bulan diganti dari `CURDATE()` ke tanggal WIB (`UTC_TIMESTAMP()` ditambah 7 jam) dan pesanan terhapus-lunak diterangkan, kueri dijalankan lagi terhadap `FmsOutboxService::layak` sungguhan: empat bulan, jumlah DP, penuh, total, dan nominal sama persis; satu pembayaran dari pesanan terhapus-lunak (yang `layak()` meloloskan, karena tidak memeriksa `deleted_at`) memang tidak terhitung. Uji zona waktu dengan sesi database UTC pada 30 Nov 2026 20:00 UTC (= 1 Des 2026 03:00 WIB, tanggal uji saja, bukan tanggal rencana apa pun): kueri baru mulai 1 Jul 2026 (benar menurut WIB), kueri lama dengan `CURDATE()` mulai 1 Jun 2026 (jendela enam bulan menjadi tujuh).
- **Yang tidak divalidasi:** kueri ini belum dijalankan di database produksi dan di phpMyAdmin hosting; hanya lewat klien MariaDB dan PHP. Skrip uji berada di luar repo dan tidak ikut di-commit.

### Teks `PROGRAM_PERIOD_REQUIRED` di `FmsAlasan`

**Tidak diubah.** CEO memilih Opsi A (24 Des 2026), dan teks sekarang (butir 4 di atas) sudah mengandaikan Opsi A, jadi teks itu dan panduan admin di checklist tetap. Opsi lain tidak dipilih, jadi tidak ada penyesuaian yang tertunda.

### Rekomendasi developer

**Opsi A.** Syaratnya: Finance menerima hasil kueri sebelum go-live dan menunjuk siapa yang menandai produk (kotak Pengecualian harus bersih sebelum tutup buku dan ditinjau harian, menurut ringkasan #107 di repo; isi aslinya tidak terverifikasi); sesi audit FMS menjawab tiga hal tidak terverifikasi di atas, terutama soal program campuran. Opsi B hanya bila Finance menetapkan aturan periode secara tertulis.

**Keputusan CEO (24 Des 2026): Opsi A.** Diterima tanpa kode. Daftar program dari kueri K3 diserahkan ke Finance sebelum go-live. Pelaksanaan: tanpa perubahan kode; checklist memuat butir "Daftar program tanpa jadwal (kueri K3) diserahkan ke Finance sebelum go-live" di gerbang go-live (bagian 1). Keputusan ini tidak menjawab tiga hal yang dicatat di atas sebagai tidak terverifikasi (program campuran, prosedur "Proses ulang" massal, dan penandaan produk sebelum pesanan pertama ditolak); ketiganya tetap tidak terverifikasi sampai sesi audit FMS menjawab.

---

## K4. Dua penyimpangan bawaan PR #68 yang meminta pengesahan pemilik (disahkan CEO 24 Des 2026)

Keduanya sudah **berjalan di kode yang terpasang di produksi** sejak deploy 24 Des (fitur FMS mati, jadi belum ada data yang terpengaruh). Perilaku bawaan yang dipilih developer adalah yang paling aman; pemilik diminta mengesahkan atau memilih lain. Sumber: badan PR #68, bagian "Pertanyaan terbuka" (U-R1 dan U-R3) dan tabel temuan review.

### K4a. Jam retensi payload: 90 hari sejak dibuat, atau sejak status akhir

**Intinya untuk CEO.** Setiap pembayaran yang dikirim ke FMS lebih dulu disimpan di web sebagai salinan beku yang memuat nama, email, dan telepon peserta. Salinan itu dikosongkan otomatis setelah 90 hari (untuk baris yang sudah selesai; baris yang belum selesai tidak pernah dikosongkan); yang belum ditetapkan adalah 90 hari itu dihitung sejak salinan dibuat (yang berjalan sekarang) atau sejak barisnya mencapai status akhir (Invoice terbit, Ditangani manual, atau Diabaikan). Pilihannya menimbang lama data pribadi tersimpan terhadap lama dua fungsi admin yang membaca salinan itu (peringatan perubahan tagihan dan tombol "Kirim ulang" biasa) masih tersedia.

**Pertanyaan.** Salinan beku data peserta dikosongkan 90 hari sejak baris dibuat (yang berjalan sekarang), atau 90 hari sesudah baris mencapai status akhir?

**Konteks.** Tiap pembayaran yang dikirim ke FMS disimpan sebagai salinan beku (nama, email, dan telepon peserta) di tabel antrean. Keputusan D8 (22 Des) menetapkan angka **90 hari**, sama dengan LMS, tetapi tidak menyebut **sejak kapan** dihitung. Tiap malam 02.40 WIB `fms:prune` mengosongkan isi salinan itu; status, nomor dokumen, sidik jari, dan waktu tetap permanen. Hanya baris berstatus akhir (`SENT`, `DISMISSED`, `IGNORED`) yang dipangkas; baris yang belum selesai (`PENDING`, `SENDING`, `FAILED_RETRYABLE`, `NEEDS_ADMIN`) **tidak pernah** dipangkas, berumur berapa pun (`app/Services/Fms/FmsPemangkas.php`).

| | (a) 90 hari **sejak dibuat**: dipakai sekarang | (b) 90 hari **sesudah status akhir** |
|---|---|---|
| Baris macet 200 hari lalu ditandai ditangani manual hari ini | Salinan dikosongkan pada pemangkasan berikutnya | Salinan tertahan 90 hari lagi, sampai hari ke-290 sejak dibuat |
| Baris dibuat 100 hari lalu, terkirim kemarin | Dikosongkan hari ini | Tertahan 89 hari lagi |
| Data pribadi paling lama tertahan | 90 hari sejak dibuat, kecuali selama barisnya belum selesai | Tak terbatas selama macet, lalu 90 hari setelahnya |
| Kebutuhan operasional setelah status akhir | Hanya dua fungsi yang hilang: peringatan "Total tagihan pesanan berubah dari ..." dan tombol "Kirim ulang" biasa pada baris "Diabaikan" (lihat paragraf di bawah tabel). Selebihnya tidak ada: baris terkirim tidak dikirim ulang, "ditangani manual" final, "Diabaikan" dibangun ulang dari data pesanan, email tidak membaca salinan | Sama, hanya hilangnya lebih lambat |
| Sesuai kalimat spesifikasi "perilaku `fms:prune` tidak berubah" | Ya (hanya angka dan pengecualian baris belum selesai) | Tidak (mengubah kapan jam mulai) |
| Kode | Berjalan | Ada di riwayat git (`3cd3763`), dapat dikembalikan lengkap dengan tesnya |

**Akibat yang perlu diketahui pada (a)** (terverifikasi dari kode: `FmsPanel::boleh` dan `FmsPanel::totalDilaporkan`): tombol "Kirim ulang" biasa tidak tampil untuk baris yang salinannya sudah dikosongkan (tersisa "Bangun ulang & kirim", khusus super-admin, yang membangun salinan baru dari data pesanan), dan peringatan "Total tagihan pesanan berubah dari ..." hilang karena dibaca dari salinan itu. Akibat yang sama terjadi pada (b), hanya lebih lambat. Pemeriksaan nilai `FMS_PAYLOAD_RETENSI_HARI` di `.env` produksi (harus 90 atau dihapus) adalah langkah terpisah di checklist deploy.

**Rekomendasi developer: setujui (a).** Paling hemat data pribadi dan sesuai spesifikasi. Pilih (b) hanya bila peringatan tagihan harus tetap tampil 90 hari sesudah selesai.

**Keputusan CEO (24 Des 2026): (a).** Payload dikosongkan 90 hari **sejak baris dibuat** (perilaku yang berjalan). Dicatat disahkan; tanpa perubahan kode.

### K4b. Galat fatal pada tugas terjadwal di mode dalam-proses

**Intinya untuk CEO.** Tugas terjadwal di web (misalnya pengecekan ulang pembayaran Midtrans dan, setelah FMS menyala, pengiriman invoice dan email) memakai kunci pengaman agar tidak berjalan dobel. Bila satu tugas mati mendadak karena galat fatal, kuncinya tertahan 10 sampai 30 menit dan tugas itu tidak berjalan sampai kunci kedaluwarsa atau dilepas dengan satu perintah manual; webhook Midtrans, jalur utama pencatatan pembayaran, tidak lewat cron sehingga tidak ikut terhenti. Pertanyaannya: pemulihan manual itu diterima (berjalan sekarang), atau kode jadwal diubah agar kunci dilepas otomatis (perilaku baru yang belum teruji di produksi)?

**Pertanyaan.** Disahkan bahwa galat fatal pada tugas terjadwal menahan kunci pengamannya sampai kedaluwarsa dan dipulihkan dengan perintah manual (yang berjalan sekarang), atau kode diubah agar kunci dilepas otomatis?

**Konteks.** Server hosting mematikan `proc_open` untuk PHP CLI, jadi semua tugas terjadwal dijalankan **di dalam satu proses** `schedule:run` yang dipanggil cron tiap menit. Ini **terbukti terpakai di produksi** (`app:cek-jadwal` 24 Des: mode `in-process`). Galat biasa pada satu tugas ditangkap dan tugas lain tetap jalan (`app/Support/JadwalCron.php`). Galat **fatal** (memori habis, atau tugas yang memanggil `exit()`) tidak dapat ditangkap: proses putaran itu mati, tugas lain yang jatuh tempo di menit yang sama tidak jalan, dan **kunci pengaman "jangan jalan dobel"** milik tugas yang mati tidak dilepas sampai kedaluwarsa (`app/Console/Kernel.php`):

- 30 menit: `payments:sync-pending` (jaring pengaman webhook Midtrans; webhook utamanya tidak lewat cron), `fms:periksa-status`, `fms:cocokkan-outbox`.
- 10 menit: `fms:kirim-outbox`, `fms:kirim-email`.

Pemulihan manual: `php artisan schedule:clear-cache`. Gejalanya terlihat di `php artisan app:cek-jadwal` ("Lolos filter: tidak" dan waktu "terakhir berhasil" yang menua). Di mode proses biasa (kalau `proc_open` kelak menyala) hanya proses anak yang mati dan kunci dilepas induknya.

| | (a) Dokumentasi dan `schedule:clear-cache`: dipakai sekarang | (b) Tambah `register_shutdown_function` yang melepas kunci saat galat fatal |
|---|---|---|
| Kunci sesudah galat fatal | Tertahan 10 sampai 30 menit atau sampai dilepas manual | Dilepas saat proses mati |
| Risiko | Tugas dilewati diam-diam sampai kunci kedaluwarsa. Terburuk: jaring pengaman Midtrans berhenti paling lama 30 menit | Perilaku baru di kode jadwal yang belum teruji di produksi; kunci dilepas padahal tugas mungkin setengah jalan; tugas yang fatal berulang akan dicoba lagi pada jadwalnya masing-masing: **tiap menit** untuk `fms:kirim-outbox` dan `fms:kirim-email` (badai galat), tiap 10 menit untuk `payments:sync-pending`, tiap 30 menit untuk `fms:periksa-status`, dan tiap jam untuk `fms:cocokkan-outbox` |
| Cakupan perubahan | Dokumen dan satu tes (sudah ada) | Kode di `JadwalCron::jalankanDalamProses` dan tes subproses dengan galat fatal sungguhan |

**Rekomendasi developer: setujui (a).** Tugas yang fatal berulang adalah cacat tersendiri yang harus diperbaiki, bukan ditutupi dengan melepas kunci. Risiko ini baru direproduksi lewat skrip pemeriksa dan tidak ada catatan kejadiannya di log deploy; prosedur pemulihannya satu perintah.

**Keputusan CEO (24 Des 2026): (a).** Galat fatal di mode dalam-proses dipulihkan manual (`php artisan schedule:clear-cache`). Perilaku yang berjalan disahkan; tanpa perubahan kode.

---

## K5. K-W6: "jejak kecil saat fitur mati"

**Intinya untuk CEO.** Walau integrasi FMS dimatikan, web masih menjalankan beberapa pembacaan database kecil: dua pemeriksaan struktur tabel saat mencatat pembayaran Midtrans dan satu pembacaan antrean FMS di halaman detail pesanan. Pemeriksaan struktur tabel berada di kode pencatatan pembayaran, yaitu jalur uang, yang tidak boleh disentuh tanpa izin eksplisit CEO. Pertanyaannya: dibiarkan seperti sekarang, atau dirapikan lewat PR kecil terpisah yang memerlukan izin tertulis CEO?

**Pertanyaan.** Dibiarkan seperti sekarang, atau dibuat PR kecil terpisah yang menyentuh jalur uang untuk merapikannya?

**Apa itu K-W6.** Butir audit 21 Des: meski `FMS_ENABLED=false`, fitur meninggalkan jejak kecil di web. PR #68 mencatatnya dan **sengaja tidak membawa perbaikannya**. Jejak yang dimaksud (terukur dari kode, dicatat di bagian awal checklist deploy):

1. **Dua query `SELECT` ke `information_schema`** saat mencatat pembayaran Midtrans (`PembayaranService::kolomTransaksiTersedia`), sekali per instans layanan. Tujuannya melindungi pencatatan uang bila kode terpasang sebelum `php artisan migrate` dijalankan: tanpa pemeriksaan itu, `INSERT` ke buku pembayaran bisa gagal dan webhook menjawab 500.
2. **Satu `SELECT` ke tabel `fms_outbox`** di halaman detail pesanan (`FmsPanel::untuk`). Dibaca lebih dulu supaya riwayat FMS suatu pesanan tetap terlihat walau fitur kemudian dimatikan.

**Satu-satunya alasan menyentuhnya:** butir 1 ada di `PembayaranService`, yaitu **jalur uang**, yang dilarang disentuh tanpa izin eksplisit. Menghapus pemeriksaan itu memberi hasil kecil (dua query ringan per proses) dengan risiko di jalur yang paling sensitif; migrasi juga sudah berjalan di produksi, tetapi pemeriksaan itu masih melindungi deploy berikutnya yang kebetulan terpasang sebelum `migrate`.

| | (a) Biarkan | (b) PR kecil terpisah yang menyentuh `PembayaranService` |
|---|---|---|
| Dampak | Nyaris nol: dua query metadata ringan per proses dan satu `SELECT` per halaman detail | Menghilangkan jejak itu |
| Risiko | Tidak ada | Mengubah jalur uang; perlu izin CEO, tes, dan audit tersendiri |
| Dokumentasi | Sudah tertulis jujur di checklist ("fitur mati bukan berarti nol jejak") | Perlu diperbarui |

**Rekomendasi developer: (a) biarkan.** Dampaknya nyaris nol dan tidak sebanding dengan risiko menyentuh jalur uang. Bila CEO memilih (b), izin tertulis diperlukan lebih dulu.

**Keputusan CEO (24 Des 2026): (a).** Dibiarkan. Tidak ada PR yang menyentuh jalur uang untuk ini; dokumentasi "fitur mati bukan berarti nol jejak" di checklist tetap berlaku.

---

## K6. `capture` dengan `challenge` atau `deny`: dikirim apa adanya, atau ditahan (diputuskan: ditahan)

**Asal.** Temuan review 24 Des 2026 atas PR #67. Perilaku kode PR #67 sebelum keputusan ini sudah tertulis di `docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md` bagian 4.10 dan di komentar `FmsPayloadBuilder`, tetapi berbeda dari kontrak dan belum pernah diajukan ke pemilik, jadi dicatat di sini supaya pemilik memutuskan. Keputusannya ada di akhir bagian ini.

**Intinya untuk CEO (keadaan sebelum keputusan).** Kontrak FMS v1.2 §7 (alasan `FRAUD_NOT_ACCEPTED`) berbunyi: "Web: jangan kirim `capture` yang belum `accept`". Untuk fraud status yang **tidak diketahui**, web menurut: baris ditahan (`FRAUD_STATUS_TIDAK_DIKETAHUI`, tidak dikirim). Untuk `challenge` atau `deny`, web justru **membangun payload siap kirim dan mengirimnya apa adanya** supaya FMS menolaknya. Dua kasus itu diperlakukan berbeda.

### Fakta dari kode (keadaan sebelum keputusan)

Berkas: `app/Services/Fms/FmsPayloadBuilder.php` (`fraudStatus`, blok `midtrans`), `tests/Feature/Fms/FmsFraudStatusTest.php` (kasus yang semula mengunci "dikirim apa adanya agar FMS menolak"; diubah mengikuti keputusan), `tests/Fixtures/fms/kontrak-v1.2-katalog-error.md` (kutipan §7).

1. **Jalur webhook tidak pernah membukukan `capture` dengan `fraud_status` `challenge` atau `deny`**: `MidtransPaymentService::apply` hanya menganggap `capture` lunas bila `fraud_status` = `accept` atau kuncinya tidak ada, jadi hook outbox tidak pernah menerima dua nilai itu dari webhook. `capture` yang kunci `fraud_status`-nya tidak ada tetap dibukukan lunas; baris outbox-nya ditahan pembangun sebagai `FRAUD_STATUS_TIDAK_DIKETAHUI` dan tidak dikirim.
2. **Yang bisa sampai ke pembangun** hanya baris yang dibangun lewat **Bangun ulang & kirim** (super-admin) atau `fms:cocokkan-outbox`, yang mengambil status terbaru dari API Midtrans, bila Midtrans kini menjawab `challenge` atau `deny` untuk pembayaran yang sudah terbukukan lunas di web.
3. **Akibatnya (sebelum keputusan):** FMS menjawab `422 FRAUD_NOT_ACCEPTED` (permanen, tanpa coba lagi otomatis), baris web menjadi `NEEDS_ADMIN`, dan satu entri muncul di kotak Pengecualian FMS. Tidak ada uang yang terkirim atau tercatat salah; biayanya satu permintaan yang pasti ditolak dan satu entri untuk Finance.

### Opsi dan akibat

| | Opsi 1: tetap dikirim apa adanya (perilaku kode PR #67 sebelum keputusan; belum di `main` atau produksi) | Opsi 2: ditahan seperti fraud status tidak diketahui |
|---|---|---|
| Sesuai kontrak §7 | Tidak | Ya |
| Visibilitas di FMS | Finance melihat entri `FRAUD_NOT_ACCEPTED` di kotak Pengecualian | Tidak ada entri; hanya admin web yang melihat baris `Perlu tindakan` |
| Perubahan kode | Tidak ada | Perubahan kecil di `FmsPayloadBuilder` dan `FmsFraudStatusTest` (bukan jalur uang); diputuskan dikerjakan di PR #67 |
| Risiko | Satu penolakan pasti per kejadian | Kasus yang sebelumnya terlihat di FMS kini hanya terlihat di web |

### Rekomendasi developer

**Opsi 2**, karena sesuai kontrak dan konsisten dengan kasus "tidak diketahui". Jalurnya sempit (pembayaran yang sudah terbukukan lunas di web, lalu Midtrans menjawab `challenge` atau `deny` saat baris dibangun ulang atau dicocokkan) dan frekuensinya tidak diketahui (tidak ada data produksi di sini), jadi **tidak mendesak**. Apakah Finance FMS memang ingin melihat entri itu **tidak dapat diverifikasi dari sini** (isi keputusan FMS tidak dapat dibuka); keputusan CEO di bawah tidak menjawabnya, jadi hal itu tetap tidak terverifikasi.

### Keputusan CEO (24 Des 2026): Opsi 2, dan perilaku barunya

**Keputusan.** `capture` dengan `fraud_status` `challenge` atau `deny` **ditahan di web**, tidak dikirim ke FMS (sesuai kontrak §7). Dikerjakan **di PR #67 ini**, di `FmsPayloadBuilder` dan tesnya, ditambah teks pesan penolakan "Bangun ulang & kirim" (`FmsKirimUlang`, `FmsPenanganan`, `FmsAlasan`; hanya teks, supaya tidak menyuruh "memperbaiki data" untuk keputusan yang ada di Midtrans); jalur uang (`MidtransPaymentService`, `PembayaranService`, webhook) tidak disentuh dan tidak ada migrasi.

**Perilaku sesudah keputusan.** Status `NEEDS_ADMIN` pada setiap baris "ditahan" di bawah, tanpa payload, nol permintaan HTTP ke FMS:

| Kasus | Hasil | Alasan lokal |
|---|---|---|
| `capture`, fraud status tidak diketahui | Ditahan (tidak berubah) | `FRAUD_STATUS_TIDAK_DIKETAHUI` |
| `capture` + `challenge` | **Ditahan** (semula dikirim) | `FRAUD_BELUM_ACCEPT` (baru) |
| `capture` + `deny` | **Ditahan** (semula dikirim) | `FRAUD_BELUM_ACCEPT` (baru) |
| `capture` + `accept` | Dikirim (tidak berubah) | - |
| `settlement`, fraud status apa pun | Dikirim; `fraudStatus` hanya informasi (tidak berubah) | - |

- `FRAUD_BELUM_ACCEPT` masuk katalog kode lokal `FmsAlasan` dengan pola yang sama seperti `FRAUD_STATUS_TIDAK_DIKETAHUI` (termasuk "Perlu tindakan", badge sidebar, dan filter). Katalog 18 alasan FMS tidak berubah.
- **Teks alasan** (menyebut fraud status-nya, tanpa data pribadi). Ada tiga teks terkait, dan hanya yang pertama sama persis dengan teks dalam keputusan CEO di atas:
  1. **Pesan baris untuk `challenge`** (disimpan di `fms_outbox.pesan_terakhir`, disusun `FmsPayloadBuilder`) sama persis dengan teks keputusan CEO, dengan `{challenge|deny}` diisi `challenge`: *"Pembayaran kartu ini berstatus "capture" dengan fraud_status "challenge" di Midtrans, sehingga belum sah untuk diterbitkan invoice (kontrak FMS hanya menerima "accept"). Web menahannya dan tidak mengirim ke FMS. Periksa transaksinya di dasbor Midtrans. Bila Midtrans sudah mengubahnya menjadi accept atau settlement, super-admin memilih "Bangun ulang & kirim". Bila tetap deny atau dibatalkan, pembayaran ini tidak sah: koreksi status pesanan di web dan tandai ditangani manual."*
  2. **Pesan baris untuk `deny`** sedikit berbeda. Kalimat pembukanya sama (sampai "Web menahannya dan tidak mengirim ke FMS."), kecuali nilai `fraud_status`-nya, lalu ditambah *"Status lunas di web perlu dikoreksi admin; web tidak mengoreksinya otomatis."* dan kalimat penutupnya diringkas supaya muat di kolom 500 karakter (kini 489 karakter): *"Periksa transaksinya di dasbor Midtrans. Bila sudah accept atau settlement, super-admin memilih "Bangun ulang & kirim"; bila tetap deny atau dibatalkan, koreksi status pesanan lalu tandai ditangani manual."*
  3. **Teks katalog `FmsAlasan`** (penjelasan alasan di panel dan di daftar Sinkron FMS) adalah ringkasan umum untuk kedua nilai: menyebut `fraud_status` *"challenge" atau "deny"* dan menutup dengan *"... pembayaran ini tidak sah: status lunas di web perlu dikoreksi admin (tidak otomatis), lalu tandai ditangani manual."* Panel detail pesanan menampilkan teks katalog ini, lalu "Pesan terakhir" (pesan baris di atas) bila berbeda; daftar Sinkron FMS hanya menampilkan teks katalog, jadi challenge dan deny baru terbedakan di panel detail pesanan (batasan tampilan, bukan kesalahan).
- **Untuk `deny`, status lunas di web perlu dikoreksi admin.** Web **tidak** mengoreksi status pesanan secara otomatis; itu keputusan admin. Kasus ini hanya bisa terjadi bila jalur uang lama membukukan `capture` tanpa `fraud_status` sebagai `accept` (`MidtransPaymentService::apply` membaca kunci yang tidak ada sebagai `accept`; lihat `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` bagian 7, perilaku bawaan butir 1), lalu Midtrans kini menjawab `deny` saat baris dibangun ulang atau dicocokkan.
- **Tidak berubah:** `FmsKlasifikasi` tetap memetakan jawaban FMS `422 FRAUD_NOT_ACCEPTED` ke `NEEDS_ADMIN` permanen, kini sebagai **jaring pengaman** (web seharusnya tidak lagi mengirim kasus itu). "Bangun ulang & kirim" dan `fms:cocokkan-outbox` tetap mengambil `fraud_status` terbaru dari Midtrans untuk baris `capture`: bila hasilnya `accept` baris dikirim, selain itu tetap ditahan dengan alasan yang sesuai. Jalur webhook dan pencatatan uang tidak berubah.
- **Akibat bagi Finance FMS:** baris yang ditahan tidak pernah sampai ke FMS, jadi tidak ada entri di kotak Pengecualian FMS; hanya admin web yang melihatnya (SOP admin di checklist bagian 8, butir 9).

---

## Lampiran. Pertanyaan terbuka lain dari PR #68 (default sudah dipakai)

Disalin dari badan PR #68, bagian "B. Pertanyaan terbuka", **tanpa mengubah isinya**. Nilai bawaan yang ditulis tebal sudah berjalan di kode yang terpasang. Tidak diulang di sini: U-R1 (menjadi K4a), U-R3 (K4b), K-W6 (K5), dan D15 (sudah dijawab, lihat "Keadaan nyata").

**Keputusan CEO (24 Des 2026): nilai bawaan yang sudah dipakai diterima semua** (kesebelas baris di bawah). Tidak ada perubahan perilaku.

| Kode | Pertanyaan | Default yang dipakai | Keputusan CEO (24 Des 2026) |
|---|---|---|---|
| U-R2 | Galat templat email juga dieskalasi 3x? | **Tidak**: tetap 8 percobaan (sekitar satu hari). Mengubahnya berarti memisahkan `try` penyusunan isi dari `Mail::send`; risiko: gangguan sesaat pembaca LMS ikut dihitung sebagai galat program | **Diterima**: nilai bawaan yang sudah dipakai |
| F2-U5 | Exit code `fms:kirim-outbox`, `fms:kirim-email`, `fms:periksa-status` saat putaran berhenti karena galat | **Tetap 0** (terlihat di keluaran dan log). Usul `FAILURE` agar callback F-1 mencatat peringatan otomatis | **Diterima**: nilai bawaan yang sudah dipakai |
| F2-U6 | Baris `GALAT_PROGRAM` tanpa status HTTP tidak ditanyakan ke FMS oleh pemeriksa status | **Tidak diubah**; admin cukup menekan Kirim ulang (aman: `externalId` sama) | **Diterima**: nilai bawaan yang sudah dipakai |
| F3-U1 | Sisa dibaca saat email **disusun**, bukan saat DP dibayar; angka di email DP bisa berbeda dari PDF invoice DP bila ada pelunasan atau refund di antaranya | **Sesuai spesifikasi** (angka resmi daftar pendaftar) | **Diterima**: nilai bawaan yang sudah dipakai |
| F3-U2 | Batas lewat saat kelas sudah mulai tetap berbunyi "sebelum kelas dimulai" | **Sesuai spesifikasi**; alternatif "secepatnya" | **Diterima**: nilai bawaan yang sudah dipakai. **Diubah CEO 1 Jan 2027:** bunyinya "sebelum pelaksanaan diklat dimulai" dan bawaan batas pelunasan H-1 (bukan H-7) |
| F3-U3 | "Langkah berikutnya" tampil untuk setiap dokumen KWITANSI (FMS yang menentukan lunas) | **Mengikuti FMS**; alternatif lebih ketat: hanya bila sisa di web 0 | **Diterima**: nilai bawaan yang sudah dipakai |
| F3-U4 | Batas panjang pesan WhatsApp (60, 80, 40) dan rentang 0 sampai 60 hari | Pilihan developer, mudah diubah | **Diterima**: nilai bawaan yang sudah dipakai |
| F4-U1 | Alasan Tandai ditangani manual: disamarkan di Log, teks asli di `catatan_penanganan` | **Seperti itu**; pilihan lain: samarkan juga `catatan_penanganan`, atau tolak alasan yang memuat email | **Diterima**: nilai bawaan yang sudah dipakai |
| F4-U2 | Nama properti `email_lama`/`email_baru` (isi tersamar) vs `*_samar` | **Sesuai spesifikasi** | **Diterima**: nilai bawaan yang sudah dipakai |
| K-W4 (per tahap) | Kalimat per tahap (butir A12) | **Satu kalimat** | **Diterima**: nilai bawaan yang sudah dipakai |
| F6-U1 | Pasang `FMS_ENABLED=false` dan `FMS_EMAIL_ENABLED=false` di blok `<php>` `phpunit.xml` agar tes kebal `.env` staging yang menyalakan FMS (dengan `.env` itu folder Fms menghasilkan 56 gagal dari 821 pada cabang uji F-4) | **Tidak dikerjakan** (menyentuh berkas bersama seluruh suite); kedua bentuk `.env` yang disyaratkan hijau | **Diterima**: nilai bawaan yang sudah dipakai |
