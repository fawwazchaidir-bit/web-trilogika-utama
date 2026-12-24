# Tugas Developer: perbaikan K6 dan pencatatan keputusan CEO K2–K5 (di PR #67)

**Tanggal:** 24 Des 2026
**Dikerjakan di:** PR #67 yang sudah ada (branch `claude/fms-integration-v12-179790106221521`). **Jangan membuat PR baru.** Merge `main` terbaru (≥ `ecc1c46`, sudah memuat PR #70) ke branch itu lebih dulu.
**Estimasi:** ±0,5 hari kerja. Tanpa migrasi. **Jalur uang tidak disentuh** (`MidtransPaymentService`, `PembayaranService`, webhook).
**Dasar:** `docs/USULAN-KEPUTUSAN-WEB-2026-12-23.md` (di PR #67).

## 0. Keputusan CEO (24 Des 2026), dicatat apa adanya

| Kode | Keputusan |
|---|---|
| **K2** | **Opsi 2 bersyarat:** pembayaran web sejak 1 Jan 2027 untuk bulan yang bukunya belum ditutup **dikirim otomatis**, dengan syarat kelima hal di bagian K2 (ii) dikonfirmasi tertulis oleh tim FMS dan `fms:cocokkan-outbox --dry-run` dibaca pada hari integrasi dinyalakan. Bila satu saja syarat belum terkonfirmasi pada hari itu, berlaku **Opsi 1 (manual)**. Tanggal di web dan di kredensial FMS wajib sama pada kedua opsi. |
| **K3** | **Opsi A:** diterima tanpa kode. Daftar program dari kueri K3 diserahkan ke Finance sebelum go-live. |
| **K4a** | **(a)** Payload dikosongkan 90 hari **sejak baris dibuat** (perilaku yang berjalan). |
| **K4b** | **(a)** Galat fatal di mode dalam-proses dipulihkan manual (`php artisan schedule:clear-cache`). Perilaku yang berjalan disahkan. |
| **K5** | **(a)** Dibiarkan. Tidak ada PR yang menyentuh jalur uang untuk ini. |
| **K6** | **Opsi 2:** `capture` dengan `fraud_status` `challenge` atau `deny` **ditahan di web**, tidak dikirim ke FMS (sesuai kontrak §7). Dikerjakan **di PR #67 ini** (bagian 1). |
| Lampiran (11 pertanyaan PR #68) | Nilai bawaan yang sudah dipakai **diterima semua**. |

## 1. K6: tahan `capture` yang fraud status-nya bukan `accept`

### 1.1 Perilaku baru di `FmsPayloadBuilder::bangun()`

Sekarang (sekitar baris 180):
- `capture` + fraud status **tidak diketahui** → ditahan, `FRAUD_STATUS_TIDAK_DIKETAHUI`;
- `capture` + `challenge`/`deny` → **dikirim** supaya FMS menolak `FRAUD_NOT_ACCEPTED`.

Ubah menjadi: `capture` + fraud status **apa pun selain `accept`** (tidak diketahui, `challenge`, `deny`) → **ditahan, tidak dikirim, tanpa payload**, status `NEEDS_ADMIN`:

| Kasus | Alasan lokal |
|---|---|
| `capture` + tidak diketahui | `FRAUD_STATUS_TIDAK_DIKETAHUI` (tetap seperti sekarang) |
| `capture` + `challenge` | **baru:** `FmsPayloadHasil::FRAUD_BELUM_ACCEPT` |
| `capture` + `deny` | **baru:** `FmsPayloadHasil::FRAUD_BELUM_ACCEPT` |
| `capture` + `accept` | dikirim (tidak berubah) |
| `settlement` + fraud status apa pun | dikirim, `fraudStatus` hanya informasi (tidak berubah) |

- Konstanta baru di `FmsPayloadHasil`: `FRAUD_BELUM_ACCEPT`. Masukkan ke katalog kode lokal di `FmsAlasan` (pola yang sama dengan `FRAUD_STATUS_TIDAK_DIKETAHUI`), termasuk `scopePerluTindakan`, badge sidebar, dan filter.
- Teks alasan (bahasa awam, menyebut fraud status-nya tanpa data pribadi):
  > *"Pembayaran kartu ini berstatus "capture" dengan fraud_status "{challenge|deny}" di Midtrans, sehingga belum sah untuk diterbitkan invoice (kontrak FMS hanya menerima "accept"). Web menahannya dan tidak mengirim ke FMS. Periksa transaksinya di dasbor Midtrans. Bila Midtrans sudah mengubahnya menjadi accept atau settlement, super-admin memilih "Bangun ulang & kirim". Bila tetap deny atau dibatalkan, pembayaran ini tidak sah: koreksi status pesanan di web dan tandai ditangani manual."*
- Pesan di bagian `deny` wajib menyebut bahwa **status lunas di web perlu dikoreksi**. Kasus ini hanya bisa terjadi bila jalur uang lama membukukan `capture` tanpa `fraud_status` sebagai `accept` (dicatat di W-D butir 1). Web **tidak** mengoreksi status pesanan secara otomatis; itu keputusan admin.

### 1.2 Yang tidak berubah
- `FmsKlasifikasi` tetap memetakan jawaban FMS `422 FRAUD_NOT_ACCEPTED` → `NEEDS_ADMIN` permanen. Ini sekarang hanya jaring pengaman (web seharusnya tidak lagi mengirim kasus itu).
- "Bangun ulang & kirim" dan `fms:cocokkan-outbox` tetap mengambil `fraud_status` terbaru dari Midtrans untuk baris `capture`. Bila hasilnya `accept`, baris dikirim; selain itu tetap ditahan dengan alasan yang sesuai.
- Jalur webhook dan pencatatan uang tidak berubah.

### 1.3 Tes (`FmsFraudStatusTest` dan sekitarnya)
Ubah tes yang mengunci perilaku lama, jangan dihapus:
1. `capture + challenge atau deny ...: dikirim apa adanya` → **ditahan:** `NEEDS_ADMIN/FRAUD_BELUM_ACCEPT`, tanpa payload, **nol permintaan HTTP ke FMS**, tanpa data pribadi di pesan. Dataset `challenge` dan `deny`.
2. `bangun ulang atas capture yang kini challenge di Midtrans: dikirim apa adanya, FMS menolak` → **tetap ditahan** dengan `FRAUD_BELUM_ACCEPT`, nol HTTP ke FMS, kunci idempotensi tidak terbuang.
3. Baru: bangun ulang atas baris `FRAUD_BELUM_ACCEPT` yang kini `accept` di Midtrans → terkirim dengan kunci `:r2`, `fraudStatus: accept`.
4. Baru: pencocokan celah (`fms:cocokkan-outbox`) untuk `capture` + `challenge`/`deny` → `NEEDS_ADMIN/FRAUD_BELUM_ACCEPT`, tanpa email, nol HTTP ke FMS.
5. Tetap lulus tanpa diubah: `settlement + challenge/deny dikirim apa adanya`, `capture + accept dikirim`, `capture tanpa fraud_status → FRAUD_STATUS_TIDAK_DIKETAHUI`, dan semua tes "lewat MidtransPaymentService" (perilaku uang tidak berubah).
6. Panel detail dan halaman Sinkron FMS menampilkan `FRAUD_BELUM_ACCEPT` sebagai perlu tindakan, dengan tombol "Bangun ulang & kirim" (super-admin) dan "Tandai ditangani manual".
7. `FmsAlasanTest`: katalog kode lokal bertambah satu. Katalog **18 alasan FMS** tidak berubah.

## 2. Catat keputusan di dokumen (PR #67)

1. `docs/USULAN-KEPUTUSAN-WEB-2026-12-23.md`: ganti setiap **"Jawaban CEO: menunggu"** dengan isi tabel bagian 0 (tanggal 24 Des 2026). Kolom ringkasan diberi kolom "Keputusan CEO".
2. **K2 Opsi 2 bersyarat**, sesuai yang sudah ditulis di usulan:
   - `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` bagian 3 butir 9 dan keputusan **D11** (`docs/TUGAS-DEVELOPER-INTEGRASI-FMS.md`): tulis dua jalur.
     - **(a) Semua syarat K2 terkonfirmasi:** `FMS_GO_LIVE_DATE` = hari pertama bulan terbuka paling awal (sama dengan tanggal kredensial FMS), pembayaran lama disusulkan pencocok.
     - **(b) Belum terkonfirmasi:** `FMS_GO_LIVE_DATE` = hari integrasi dinyalakan, pembayaran sebelumnya dicatat manual oleh Finance.
   - Butir 8 dan 11 disesuaikan (`fms:cocokkan-outbox --dry-run --sejak=<FMS_GO_LIVE_DATE>` dibaca dulu sebelum menyalakan).
   - Tambahkan ke checklist bagian 1 (gerbang go-live): **"Lima syarat K2 dikonfirmasi tertulis oleh tim FMS (atau diputuskan jalur manual)."**
   - **Jangan menulis tanggal apa pun.** Tanggal tetap diisi pemilik saat go-live.
3. **K3:** tambahkan butir checklist "Daftar program tanpa jadwal (kueri K3) diserahkan ke Finance sebelum go-live".
4. **K6:** hapus status "penyimpangan sadar" di usulan, checklist, dan `TUGAS-DEVELOPER-INTEGRASI-FMS.md` bagian 4.10. Ganti dengan perilaku baru (ditahan, sesuai kontrak §7). Tambahkan baris `FRAUD_BELUM_ACCEPT` di SOP admin.
5. **Checklist butir 14** ("Panggilan API Midtrans tanpa batas waktu ... belum diperbaiki") ditulis ulang: **sudah diperbaiki di PR #70** (`fetchStatus` 5/10 detik), sisa risiko per putaran mengikuti badan PR #70 bagian "Risiko sisa".
6. K4a, K4b, K5 dan Lampiran: cukup dicatat sebagai disahkan. Tidak ada perubahan perilaku.

## 3. Aturan kerja dan bukti

- Jangan melemahkan atau menghapus tes. Tes yang mengunci perilaku lama K6 **diubah sesuai keputusan**, dengan alasan ditulis di badan PR.
- Full suite hijau di **dua** kondisi `.env`: (a) `printf "APP_ENV=testing\nAPP_KEY=\n" > .env` + `key:generate`, (b) `cp .env.example .env` + `key:generate`.
- `vendor/bin/pint --test` bersih untuk berkas PHP yang ditambah atau diubah. `git diff --check` bersih.
- Diff terhadap `main` **tidak boleh** memuat `MidtransPaymentService`, `PembayaranService`, controller webhook, `routes/`, migrasi, atau `composer.*`.
- Perbarui badan PR #67: tambahkan bagian "Perubahan sejak audit 24 Des" (K6 + pencatatan keputusan), daftar tes yang diubah/ditambah, dan hasil kedua suite.

## Prompt siap tempel untuk developer

```
Kerjakan docs/TUGAS-DEVELOPER-K6-DAN-KEPUTUSAN-CEO.md (ambil dari branch claude/epic-volta-mwvc1q dan salin ke PR) DI PR #67 yang sudah ada
(branch claude/fms-integration-v12-179790106221521), bukan PR baru. Merge main terbaru (>= ecc1c46) dulu.
1) K6 Opsi 2: di FmsPayloadBuilder, capture dengan fraud_status challenge atau deny DITAHAN (NEEDS_ADMIN, alasan
   lokal baru FmsPayloadHasil::FRAUD_BELUM_ACCEPT, tanpa payload, nol HTTP ke FMS); capture+accept dan settlement
   tidak berubah; teks alasan sesuai dokumen (deny = status lunas di web perlu dikoreksi admin, tidak otomatis).
   Ubah tes lama yang mengunci "dikirim apa adanya" dan tambah tes di bagian 1.3.
2) Catat keputusan CEO 24 Des 2026 (K2 Opsi 2 bersyarat, K3 A, K4a a, K4b a, K5 a, K6 Opsi 2, lampiran diterima)
   di USULAN-KEPUTUSAN-WEB-2026-12-23.md, sesuaikan checklist butir 8, 9, 11, D11, gerbang go-live, butir K3, K6, dan
   butir 14 (sudah diperbaiki PR #70). Jangan menulis tanggal go-live.
Jalur uang (MidtransPaymentService, PembayaranService, webhook) tidak boleh ada di diff. Tanpa migrasi.
Full suite hijau di dua kondisi .env, pint bersih, perbarui badan PR #67 dengan bagian "Perubahan sejak audit 24 Des".
```
