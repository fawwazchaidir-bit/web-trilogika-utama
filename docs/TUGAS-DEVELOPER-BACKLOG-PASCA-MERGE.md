# Instruksi Developer — Backlog Pasca-Merge PR #3 s.d. #25

Tanggal: 3 Desember 2026
Prasyarat: semua PR #3–#22, #24, #25 sudah di-merge ke `main` (urutan di `docs/TUGAS-DEVELOPER-PERBAIKAN-PR-PUTARAN-2.md`). Kerjakan dari `main` terbaru.

Status: semua celah keamanan dan bug pemblokir sudah tertutup. Dokumen ini berisi **pekerjaan lanjutan yang tidak memblokir**, dikelompokkan per PR agar bisa dicicil.

Aturan sama seperti sebelumnya: satu kelompok = satu branch = satu PR (judul diawali ID, mis. `[BL-1] Validasi harga program`), setiap perubahan disertai test, pesan error ke pengguna selalu umum (detail hanya ke log).

---

## Keputusan Manajemen yang Berlaku

| Topik | Keputusan |
|---|---|
| Harga 0 dari LMS | **Harga 0 berarti GRATIS.** Kursus LMS dengan `price: 0` (create maupun update) menjadi program gratis dan pendaftarnya langsung lunas tanpa Midtrans. **Perilaku saat ini di PR #20 sudah benar, jangan diubah.** Harga yang tidak dikirim/tidak valid tetap NULL ("harga belum tersedia") dan tidak menimpa harga yang ada. |
| Pesanan total Rp0 | Langsung lunas tanpa Midtrans (sudah di PR #20). |
| Hapus/ubah sertifikat terbit | Khusus super-admin (sudah di PR #10). |

---

## Ringkasan & Urutan

| ID | Kelompok | Prioritas | Estimasi |
|---|---|---|---|
| BL-1 | Validasi harga program & program gratis di sisi admin | **Tinggi** (menyangkut uang) | 3–4 jam |
| BL-2 | Pesan error umum & penanganan error yang tersisa | Sedang | 2 jam |
| BL-3 | Integrasi LMS: slug bentrok & logika jadwal ganda | Sedang | 3 jam |
| BL-4 | Penyimpanan cover program yang aman | Sedang | 2 jam |
| BL-5 | Meta Pixel ID & pengamanan tambahan DataTables | Sedang | 2 jam |
| BL-6 | Form admin: meta SEO, kurikulum, rule mati | Rendah | 4–6 jam |
| BL-7 | Sertifikat: tombol edit draft & kode mati | Rendah | 2 jam |
| BL-8 | Kerapian data & dokumentasi | Rendah | 2 jam |

Total ±20–25 jam kerja.

---

## BL-1 — Validasi Harga Program & Program Gratis di Sisi Admin (PRIORITAS TINGGI)

Karena harga ≤ 0 berarti pesanan langsung lunas, data harga dari form admin harus ketat.

1. **Harga tidak boleh negatif.**
   - Lokasi: `ProgramController` / Form Request program (store & update), rule `harga` dan `harga_dp` saat ini hanya `required`.
   - Fix: `harga` → `required|numeric|min:0|max:999999999999.99`; `harga_dp` → `nullable|numeric|min:0|lte:harga`.
   - Skenario yang ditutup: admin salah ketik `-500000` → program dianggap gratis → pendaftar langsung lunas.
2. **Program gratis (harga 0) tidak boleh menawarkan DP.**
   - Lokasi: `PricingService` (sekitar baris 38) dan `resources/views/guest/form_daftar_program.blade.php` (sekitar baris 341). Kolom `harga_dp` default 500000.
   - Fix: bila `harga <= 0`, opsi DP disembunyikan di form **dan** diabaikan di server (pilihan `DP` diperlakukan sebagai FULL → total Rp0 → gratis). Saat admin menyimpan program dengan `harga = 0`, set `harga_dp = 0`.
3. **Label "Gratis" yang jelas.**
   - Halaman detail program, katalog, dan form daftar menampilkan **"Gratis"** (bukan "Rp 0") untuk program berharga 0.
   - Di form admin, tampilkan petunjuk di bawah input harga: *"Isi 0 untuk program gratis: pendaftar langsung terdaftar tanpa pembayaran."*
4. **Test wajib:**
   - simpan program harga negatif → 422; `harga_dp > harga` → 422;
   - program harga 0 + pilih DP via request langsung → pesanan gratis lunas, bukan tagihan Rp500.000;
   - form daftar program gratis tidak menampilkan opsi DP dan menampilkan "Gratis";
   - LMS `price: 0` (create & update) → program gratis (pastikan test yang sudah ada tetap hijau, sesuai keputusan manajemen).

---

## BL-2 — Pesan Error Umum & Penanganan Error yang Tersisa

1. **`ProgramController::destroy`** (sekitar baris 310) masih mem-flash `'Gagal menghapus program: ' . $e->getMessage()`. Ganti dengan pesan umum, detail ke `Log::error`.
2. **`PesertaController::destroy`**: deadlock InnoDB yang sangat jarang (bersamaan dengan proses publish sertifikat) saat ini tampil sebagai error 500. Tangkap `Illuminate\Database\QueryException` (deadlock / lock wait timeout), log, lalu kembalikan JSON *"Data sedang diproses, silakan coba lagi."* (HTTP 409). Tidak ada data yang hilang; ini hanya soal tampilan.
3. **Sapu bersih:** `git grep -n "getMessage()" app` → setiap pemakaian yang masuk ke response, flash, atau view diganti pesan umum. Pemakaian di dalam `Log::*` boleh tetap. Cantumkan daftar yang diubah di deskripsi PR.
4. Test: masing-masing jalur error mengembalikan pesan umum, tidak memuat teks exception.

---

## BL-3 — Integrasi LMS: Slug Bentrok & Logika Jadwal Ganda

1. **Dua kursus LMS dengan judul sama → 500.**
   - Penyebab: slug program unik; `LmsWebhookController::createProgram` membuat slug dari judul. Test `test_dua_course_berjudul_sama_bentrok_pada_slug_unik_dan_menjadi_500` mendokumentasikan perilaku ini.
   - Fix: buat slug unik (tambahkan akhiran `-2`, `-3`, … atau `-{lms_course_id}`) bila sudah dipakai, termasuk program yang di-soft-delete. Ubah test tersebut menjadi: dua kursus berjudul sama → dua program dengan slug berbeda, response 200/201.
   - Pastikan URL program yang sudah ada **tidak berubah** saat update dari LMS.
2. **Logika jadwal default ganda.** `LmsWebhookController::createDefaultSchedule` menduplikasi `App\Actions\Program\CreateDefaultSchedule`. Ganti pemanggilan di webhook dengan Action tersebut, hapus method lama. Test webhook yang ada harus tetap hijau.

---

## BL-4 — Penyimpanan Cover Program yang Aman

- Lokasi: `app/Services/ProgramImageStorage.php` (method `replace`, sekitar baris 60–63) dan `ProgramController` update (sekitar baris 86–89).
- Masalah: file cover lama dihapus **sebelum** file baru tersimpan dan sebelum update database. Bila penyimpanan atau update gagal, program tampil tanpa gambar.
- Fix (urutan wajib): simpan file baru → update database → **baru** hapus file lama. Bila update database gagal, hapus file baru (rollback file).
- Test: simulasi update DB gagal → file lama tetap ada dan masih dirujuk; update sukses → file lama terhapus, tidak ada file yatim.

---

## BL-5 — Meta Pixel ID & Pengamanan Tambahan DataTables

1. **`meta_pixel_id` dicetak mentah ke JavaScript.**
   - Lokasi: `resources/views/components/tracking/meta-pixel.blade.php` (`fbq('init', '...')`), nilai dari kolom `programs.meta_pixel_id` yang diisi admin.
   - Fix: validasi di form program `nullable|digits_between:5,20`; di view cetak dengan `@json($finalPixelId)`. Data lama yang tidak valid diabaikan (pakai pixel default).
   - Test: `meta_pixel_id` berisi `'); alert(1); //` → ditolak validasi; bila sudah tersimpan di DB, tidak tercetak mentah.
2. **Whitelist di DataTables sertifikat** (pertahanan tambahan): `ESertifController` dan `SertifikatKompetensiController` belum memakai `whitelist()`. Saat ini aman (relasi `schema.users` tidak dimuat), tetapi tambahkan whitelist kolom yang tampil agar tidak rentan bila kelak ada relasi baru.

---

## BL-6 — Form Admin Program: Meta SEO, Kurikulum, Rule Mati

1. Form tambah/edit program **tidak punya input** `meta_title`, `meta_description`, `meta_keywords`, dan kurikulum, padahal kolom dan rule validasinya ada. Tambahkan input (kurikulum berupa daftar bagian/topik yang bisa ditambah/dihapus, disimpan sebagai array JSON tanpa encode ganda).
   - Meta SEO penting untuk pencarian Google halaman program. Batas karakter: title 60, description 160.
2. Hapus 4 rule `schedule_*` di `UpdateProgramRequest` (tidak dikirim form dan tidak disimpan).
3. Test: simpan dan edit program dengan meta SEO & kurikulum → tersimpan benar, tampil di halaman detail dan tag `<meta>`.

---

## BL-7 — Sertifikat: Tombol Edit Draft & Kode Mati

1. Di daftar e-sertifikat dan sertifikat kompetensi, tombol Edit untuk **draft** masih dinonaktifkan ("masih draft, tidak bisa diedit"), padahal server mengizinkan. Aktifkan tombol Edit untuk draft (admin & super-admin); published tetap khusus super-admin.
2. Hapus kode mati: `CertificateController::preview/pdf` yang merender `certificates.sertif-dummy` (tidak ada route), view `sertif-dummy` bila tidak dipakai lagi, `resources/views/peserta/_action.blade.php` (tidak dirujuk), dan method `DataSertifikasiController::getDataSertifikasis` beserta test-nya bila tidak dipakai.

---

## BL-8 — Kerapian Data & Dokumentasi

1. **`fb_messages.instansi`**: migrasi baru menjadikan kolom nullable atau default `''`, agar jalur insert lain tidak error.
2. **`Program::getStartDateAttribute`** (sekitar baris 116): abaikan jadwal dengan `start_time` NULL sebelum diurutkan (`->whereNotNull('start_time')->sortBy('start_time')`).
3. **Dokumentasi command audit password:** tulis di README bahwa `users:audit-default-passwords --all` memeriksa hingga 3 hash bcrypt per user, sehingga bisa memakan beberapa menit di tabel besar; jalankan di luar jam sibuk.
4. **Smoke test tarif QRIS di checklist deploy:** tarif `PAYMENT_QRIS_MDR` yang salah membuat **semua** halaman `/daftar/{link}` error 500. Tambahkan langkah "buka satu halaman daftar program setelah `config:cache`" di checklist deploy README.
5. **Batas nominal QRIS:** setelah tim keuangan mengonfirmasi batas per transaksi QRIS dari Midtrans, sembunyikan opsi QRIS untuk total di atas batas (nilai batas di `config/payment.php` + env).

---

## Checklist Deploy Produksi untuk Rilis PR #3–#25 (sekali jalan)

Wajib dijalankan sebelum dan saat merilis rangkaian PR yang sudah di-merge.

1. **Backup database** (minimal tabel `e_sertifs`, `sertifikat_kompetensis`, `programs`, `schemas`, `pesertas`, `pesan_programs`, `users`).
2. **Cek database sebelum `migrate`** (migrasi `2026_12_03_110000_ubah_fk_sertifikat_ke_restrict.php` dari PR #10):
   ```sql
   -- a) Nama foreign key harus persis: e_sertifs_program_id_foreign, e_sertifs_schema_id_foreign,
   --    sertifikat_kompetensis_program_id_foreign, sertifikat_kompetensis_schema_id_foreign
   SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
   FROM information_schema.KEY_COLUMN_USAGE
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME IN ('e_sertifs', 'sertifikat_kompetensis')
     AND REFERENCED_TABLE_NAME IS NOT NULL;

   -- b) Data yatim harus 0 di keempat query
   SELECT COUNT(*) FROM e_sertifs e LEFT JOIN programs p ON p.id = e.program_id WHERE e.program_id IS NOT NULL AND p.id IS NULL;
   SELECT COUNT(*) FROM e_sertifs e LEFT JOIN schemas s ON s.id = e.schema_id WHERE e.schema_id IS NOT NULL AND s.id IS NULL;
   SELECT COUNT(*) FROM sertifikat_kompetensis k LEFT JOIN programs p ON p.id = k.program_id WHERE k.program_id IS NOT NULL AND p.id IS NULL;
   SELECT COUNT(*) FROM sertifikat_kompetensis k LEFT JOIN schemas s ON s.id = k.schema_id WHERE k.schema_id IS NOT NULL AND s.id IS NULL;
   ```
   Bila nama constraint berbeda atau ada data yatim: **jangan migrate**. Laporkan, bereskan datanya dulu (atau sesuaikan nama constraint di migrasi).
3. `php artisan migrate --force` (**sebelum** kode baru di-upload).
4. Upload kode, `composer install --no-dev --optimize-autoloader` (paket baru: `azishapidin/indoregion`, `mews/purifier`).
5. Isi `.env`: `PAYMENT_QRIS_MDR`, `PAYMENT_VAT_RATE` (sesuai kontrak Midtrans), lalu `php artisan config:cache`, `route:cache`, `view:cache`.
6. Pastikan QRIS murni (`other_qris`) aktif di dashboard Midtrans produksi.
7. Jalankan `php artisan content:sanitize` (dry-run), periksa, lalu `--force`.
8. Jalankan `php artisan users:audit-default-passwords --all`; bila ada temuan, `--rotate` lalu hapus sesi lama.
9. **Smoke test:**
   - [ ] buka halaman daftar program (tidak 500);
   - [ ] daftar dengan QRIS: total di form = total di popup Midtrans;
   - [ ] daftar dengan promo 100%: langsung lunas, tanpa popup Midtrans;
   - [ ] daftar program gratis (harga 0): langsung lunas;
   - [ ] laporan referral & cashback: urutkan setiap kolom, tidak error;
   - [ ] sebagai admin biasa: hapus peserta bersertifikat terbit → ditolak; hapus/edit sertifikat terbit → ditolak;
   - [ ] cari sertifikat batch lama di halaman publik → muncul;
   - [ ] `/sertif-dummy` → 404.

## Kriteria Selesai Backlog

- [ ] BL-1 s.d. BL-8 merged, masing-masing dengan test, CI hijau.
- [ ] `git grep -n "getMessage()" app` hanya tersisa di dalam pemanggilan `Log::*`.
- [ ] Checklist deploy di atas dipindahkan ke README sebagai checklist rilis permanen.
