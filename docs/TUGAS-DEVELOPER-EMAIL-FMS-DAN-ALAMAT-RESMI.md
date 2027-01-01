# Tugas Developer: keputusan CEO atas PR #80 dan penyeragaman alamat resmi

**Tanggal:** 1 Jan 2027
**Dasar:** badan PR #80 ("Keputusan yang diminta dari pemilik" butir 1–4) dan jawaban CEO 1 Jan 2027.

| Butir | Keputusan CEO |
|---|---|
| 1. Kalimat Uji Kompetensi | **Tidak perlu tampil sama sekali.** Tidak ada kolom atau field baru di form program. Sebagai gantinya, diksi batas pelunasan di email DP diubah menjadi **H-1 sebelum pelaksanaan diklat**. |
| 2. Penyimpangan teks B1/B2 | **Disetujui** apa adanya. |
| 3. Teks tambahan tampilan | **Disetujui** apa adanya. |
| 4. Alamat resmi | **Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291.** Diseragamkan di semua tempat: email, halaman Kontak, footer situs, kop surat, profil lembaga, data SEO. |

Pekerjaan dibagi dua supaya PR #80 tetap satu tujuan:
- **Bagian A** dikerjakan **di PR #80 yang sudah ada** (branch `claude/peaceful-hopper-c34scn`), bukan PR baru.
- **Bagian B** adalah **PR baru** yang kecil, dari `main` terbaru.

Keduanya tanpa migrasi, tanpa route baru, dan jalur uang (`MidtransPaymentService`, `PembayaranService`, webhook) tidak disentuh.

---

## Bagian A — di PR #80

### A1. Hapus kalimat Uji Kompetensi
- Hapus `resources/views/emails/fms/partials/uji-kompetensi.blade.php` dan semua `@include`-nya (invoice, kwitansi, teks polos).
- Hapus `FmsEmailIsi::programBerujian()`, properti `programBerujian`, dan metode yang memakainya (sekitar baris 166 dan 297), termasuk pemuatan relasi yang hanya untuk itu di `FmsPengirimEmail`.
- Hapus tes yang khusus untuk kalimat itu. Ganti dengan **satu tes penjaga**: email DP dan kwitansi (HTML dan teks polos) **tidak pernah** memuat frasa "Uji Kompetensi".
- Perbarui komentar di kepala `FmsEmailIsi` dan dokumen yang menyebut kalimat ini.

### A2. Batas pelunasan = H-1 sebelum pelaksanaan
Mekanismenya sudah ada (`FMS_EMAIL_PELUNASAN_HARI`, batas = tanggal mulai jadwal dikurangi N hari, WIB). Cukup:
1. `config/fms.php` dan `.env.example`: bawaan `email_pelunasan_hari` **7 → 1**. Nilai 0 tetap sah dan berarti "hari H pelaksanaan".
2. Diksi blok sisa pembayaran (HTML dan teks polos), kalau tanggal batas diketahui:
   > Mohon dilunasi paling lambat **{tanggal}** (H-1 sebelum pelaksanaan diklat).

   Kalau nilainya 0, frasa dalam kurung menjadi **"(hari pelaksanaan diklat)"**. Frasa dihitung sekali di `FmsEmailIsi`, tidak ditulis ulang di templat.
3. Pengganti bila tanpa jadwal, self-paced, atau batas sudah lewat: `TEKS_SEBELUM_KELAS` diubah dari "sebelum kelas dimulai" menjadi **"sebelum pelaksanaan diklat dimulai"**.
4. Pesan WhatsApp pelunasan tidak berubah.
5. Tes: bawaan 1 hari (jadwal 9 Jan → batas 8 Januari 2027), nilai 0 (batas = hari H, dengan frasa "hari pelaksanaan diklat"), batas lewat dan self-paced memakai teks pengganti baru, HTML dan teks polos sama. Sesuaikan tes lama yang mengunci bawaan 7 hari dan teks "sebelum kelas dimulai".

### A3. Alamat bawaan email
- `config/contact.php`: bawaan `address` menjadi **"Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291"**. Komentar "alamat berbeda" dihapus. Contoh di `.env.example` disamakan.
- Tes "alamat bawaan sama dengan footer situs" diubah menjadi: alamat bawaan email sama persis dengan alamat resmi di atas.

### A4. Catat keputusan
Tambahkan bagian "Keputusan CEO 1 Jan 2027" di badan PR #80 dan `docs/CHECKLIST-DEPLOY-INTEGRASI-FMS.md` (tabel di atas). Checklist prasyarat email: `FMS_EMAIL_PELUNASAN_HARI=1` (atau hapus barisnya) di `.env` produksi.

---

## Bagian B — PR baru: alamat resmi seragam

**Judul PR:** `Alamat resmi: Grha Trilogika, Jl. Ontoseno no. 47 di kontak, footer, kop surat, profil, dan SEO`

Alamat resmi (pakai **persis** teks ini; variasi hanya pada pemenggalan baris):

> Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291

Tempat yang harus diubah (hasil `grep` di `main` 1 Jan 2027):

| Berkas | Sekarang |
|---|---|
| `resources/views/layouts/front/footer.blade.php:12` | Jl. Kabupaten, Jambon 01/21, … Yogyakarta 55291 |
| `resources/views/guest/contact.blade.php:37` | Jl. Kabupaten, Jambon 01/21, … |
| `resources/views/guest/profil-lembaga.blade.php:185` | "berlokasi di Jalan Kabupaten, Jambon 01/21 …" (kalimat narasi; sesuaikan kalimatnya) |
| `resources/views/surat/pdf.blade.php:241` | kop surat: "Jalan Kabupaten, Jambon RT 01 RW 21, …" |
| `resources/views/surat/pdf_v2.blade.php:267` | kop surat (versi 2), sama |
| `config/seo.php:51` | data schema.org `streetAddress` "Jl. Kabupaten, Jambon 01/21, Trihanggo, Gamping". Pisahkan sesuai field yang ada (jalan: "Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping"; kota/wilayah/kode pos tetap). |

Aturan:
1. Sebaiknya **satu sumber**: view memakai `config('contact.address')` (kunci yang ditambahkan PR #80) bila PR #80 sudah di-merge. Kalau belum, tulis teks yang sama, lalu satukan setelah #80 masuk. Kop surat PDF boleh tetap teks statis dengan pemenggalan baris sendiri, asal isinya sama.
2. Cari sisa lain dengan `grep -rn "Kabupaten\|Jambon" resources app config public` (kecuali aset `.map`). Hasil akhirnya hanya boleh alamat baru.
3. Peta di halaman Kontak (bila ada iframe atau tautan Google Maps): pastikan titiknya menunjuk lokasi Grha Trilogika. Kalau koordinatnya sama, cukup catat di badan PR.
4. Tes: satu tes per halaman publik (footer, Kontak, profil) bahwa alamat baru tampil dan "Jl. Kabupaten" tidak ada; satu tes render PDF surat (atau view-nya) memuat alamat baru; satu tes JSON-LD memuat "Ontoseno".
5. Full suite hijau di dua kondisi `.env`, pint bersih.

**Di luar kode (tugas pemilik setelah deploy):** samakan alamat di **Google Business Profile**, Instagram, dan profil marketplace/direktori. Alamat yang tidak sama antara situs dan Google menurunkan peringkat pencarian lokal.

## Prompt siap tempel untuk developer

```
Keputusan CEO 1 Jan 2027 atas PR #80 (spesifikasi lengkap: docs/TUGAS-DEVELOPER-EMAIL-FMS-DAN-ALAMAT-RESMI.md
di branch claude/epic-volta-mwvc1q).
BAGIAN A, di PR #80 yang sudah ada: (1) hapus kalimat Uji Kompetensi seluruhnya (partial, programBerujian, relasi,
tes) dan tambah tes penjaga bahwa frasa itu tidak pernah muncul; (2) batas pelunasan H-1: bawaan
FMS_EMAIL_PELUNASAN_HARI 7 -> 1, diksi "paling lambat {tanggal} (H-1 sebelum pelaksanaan diklat)" ("hari pelaksanaan
diklat" bila 0), pengganti "sebelum pelaksanaan diklat dimulai"; (3) bawaan contact.address = "Grha Trilogika, Jl.
Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291"; (4) keputusan 2 dan 3 disetujui,
catat di badan PR dan checklist.
BAGIAN B, PR baru dari main: ganti alamat lama ke alamat resmi di footer, halaman Kontak, profil lembaga, kop surat
pdf.blade.php dan pdf_v2.blade.php, dan config/seo.php (schema.org); sisa grep "Kabupaten|Jambon" harus nol; tes per
halaman + PDF + JSON-LD.
Tanpa migrasi, jalur uang tidak disentuh, full suite dua kondisi .env, pint bersih.
```
