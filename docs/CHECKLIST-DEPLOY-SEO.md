# Checklist deploy: perbaikan SEO

Urutan di server produksi (cPanel).

## 0. URUTAN WAJIB: `migrate` SEBELUM kode baru aktif

Kode baru langsung membaca/menulis kolom dan tabel dari dua migrasi rilis ini. Kalau kode aktif lebih dulu dari
migrasinya, yang rusak sampai migrasi selesai:

| Gejala | Penyebab |
|---|---|
| Simpan/ubah **artikel, kategori, portofolio, program** di admin → error 500 | Kolom `meta_title`, `meta_description`, `image_alt` belum ada; tabel `slug_redirects` belum ada (dicatat tiap ada slug baru/berubah). |
| Webhook LMS `course.created` → error 500 | `LmsWebhookController` membuat `Category` + `Program` → memicu pencatatan `slug_redirects`. Kategori `lms` bisa sempat terbuat tanpa program (yatim). |
| Slug yang tidak dikenal → 500 alih-alih 404 | Pencarian slug lama ke `slug_redirects` gagal. |

Dua migrasi itu **aditif** (kolom baru nullable + tabel baru), jadi menjalankannya lebih dulu **aman untuk kode lama**
(kode lama tetap berjalan normal di skema baru; dicek dengan menjalankan tes versi lama di skema baru). Karena itu urutannya selalu:

1. **Backup database.**
2. `php artisan migrate:status` lalu `php artisan migrate --pretend`: pastikan yang pending **hanya** dua migrasi ini
   (`2026_12_06_100000_add_seo_fields_to_content_tables` dan `2026_12_06_100100_create_slug_redirects_table`). Bila ada migrasi lain
   yang ikut pending, tinjau dulu (lihat README, Checklist rilis, langkah 2).
3. Pilih **salah satu** cara:
   - **A. Tanpa downtime (disarankan):** unggah **hanya dua berkas migrasi tadi** ke `database/migrations/`, jalankan
     `php artisan migrate --force`, baru unggah/`git pull` sisa kode. Selama jeda itu kode lama masih melayani pengunjung dengan normal.
   - **B. Mode pemeliharaan:** `php artisan down` → unggah/`git pull` kode → `composer install --no-dev --optimize-autoloader`
     → `php artisan migrate --force` → `php artisan up`. Webhook LMS yang masuk selama `down` dijawab 503 (lihat langkah 5).
4. **Jangan** unggah/`git pull` seluruh kode lalu menjalankan `migrate` belakangan. README (Checklist rilis, langkah 3-4) menuliskan
   urutan umum kode → migrate; untuk rilis ini urutan itu **dibalik**, sesuai catatan di langkah 4 README.
5. Setelah migrasi selesai, minta tim LMS **mengirim ulang** `course.created` yang gagal selama jeda, dengan **tanda tangan dan
   timestamp baru** (tanda tangan lama hanya berlaku 300 detik). Cek tidak ada kategori `lms` kosong/yatim.

**Sudah terlanjur kode aktif sebelum migrasi?** Jalankan `php artisan migrate --force` **sekarang juga**; error berhenti begitu
migrasi selesai. Lalu lakukan langkah 5. Bila `migrate` gagal di tengah, `up()` tidak idempotent di MySQL: periksa manual kolom/tabel
mana yang sudah ada sebelum menjalankannya lagi.

**Rollback:** mengembalikan kode ke versi lama **aman tanpa** me-rollback migrasi (kolom baru nullable, tabel baru tidak dipakai kode lama).
Jangan menjalankan `php artisan migrate:rollback` selagi kode baru masih aktif (kode baru langsung error 500 karena kolom/tabelnya hilang).

## 1. Urutan sisa langkah (setelah migrasi)

```bash
php artisan optimize:clear
php artisan images:webp --dry-run    # lihat dulu yang akan dibuat
php artisan images:webp              # salinan .webp untuk gambar yang sudah ada (program, artikel, portofolio, kategori, mitra)
php artisan config:cache             # SETELAH .env final (bagian 2): SEO_BASE_URL dibaca di sini
php artisan route:cache              # wajib: rute baru /sitemap.xml dan /robots.txt
php artisan view:cache
```

`config:cache` harus dijalankan **setelah** `.env` terisi final (bagian 2). Bila `SEO_BASE_URL` belum diisi saat config di-cache,
canonical, sitemap, dan Open Graph mengikuti host permintaan (mis. versi `www`) sampai config di-cache ulang.

`images:webp` tidak mengubah/menghapus gambar asli (hasilnya `foto.jpg.webp` di sebelahnya); bila PHP GD server
tidak mendukung WebP, perintah berhenti dengan pesan jelas dan situs tetap memakai gambar asli. Aman diulang.
Gambar yang diunggah admin sesudah ini otomatis dibuatkan `.webp`-nya.

## 2. `.env` produksi (isi SEBELUM `config:cache`)

| Kunci | Isi | Catatan |
|---|---|---|
| `SEO_BASE_URL` | `https://trilogikaedutama.id` | Satu bentuk saja (www atau tanpa www, sama dengan redirect server). Dipakai canonical, sitemap, OG, JSON-LD. |
| `SEO_ALLOW_INDEXING` | `true` | `false` hanya untuk staging: semua halaman noindex dan `robots.txt` = `Disallow: /`. |
| `SEO_TWITTER_SITE` | opsional | Mis. `@trilogikaedutama`. |
| `CONTACT_WHATSAPP` | `6285711196319` | Nomor admisi: tombol chat dan formulir kontak. |
| `CONTACT_PHONE` | `6285701246319` | Hotline: tautan telepon dan teks tampilan. |
| `CONTACT_EMAIL` | `info@trilogikaedutama.id` | |

Pastikan `public/robots.txt` (berkas statis lama) sudah terhapus: sekarang `/robots.txt` dan `/sitemap.xml` dibuat dinamis oleh Laravel.

## 3. Verifikasi cepat setelah deploy

- `https://trilogikaedutama.id/robots.txt` memuat baris `Sitemap: https://trilogikaedutama.id/sitemap.xml`.
- `https://trilogikaedutama.id/sitemap.xml` terbuka (XML), berisi halaman statis (termasuk `/visi-misi`), kategori yang punya program aktif, program aktif, artikel, portofolio. Tidak ada `/daftar/`, `/pay-program/`, `/login`.
- Nomor halaman di luar jangkauan (mis. `/programs?page=999`) menjawab 404, bukan halaman kosong.
- Simpan satu artikel dan satu kategori di admin: tidak error (bukti migrasi sudah jalan).
- Lihat sumber halaman beranda: ada `<link rel="canonical">`, `og:image`, dan blok `application/ld+json`.
- Buka `/pay-program/...` atau `/login`: header `X-Robots-Tag: noindex, nofollow` dan `<meta name="robots" content="noindex, nofollow">`.
- Uji dengan Rich Results Test (Google) untuk satu halaman program (Course) dan satu artikel (Article).

## 4. Search Console (dikerjakan manual oleh pemilik properti)

1. Properti `trilogikaedutama.id` sudah terverifikasi → menu **Sitemap** → kirim `sitemap.xml`.
2. Menu **Inspeksi URL** untuk beranda dan 2-3 program utama → **Minta pengindeksan**.
3. Setelah beberapa hari: laporan **Halaman** (indexing). Halaman `/daftar`, `/pay-program`, `/login` yang muncul sebagai
   "Dikecualikan oleh tag noindex" itu normal dan memang yang diinginkan.
4. Ekspor **Halaman → Tidak ditemukan (404)** dan **Dialihkan**: URL lama yang masih punya tautan masuk dimasukkan ke
   `config/seo.php` → `'redirects'` (format `'/path-lama' => '/path-baru'`) supaya dialihkan 301.

## 5. Yang perlu diisi tim (tanpa developer)

Form admin Artikel, Portofolio, Kategori, dan Program punya blok **SEO & Gambar**: Meta Title (maks. 60), Meta Description
(maks. 160), Teks Alt Gambar. Boleh dikosongkan: judul dan deskripsi dibuat otomatis dari judul + ringkasan isi.
Mengubah judul/slug tidak mematikan tautan lama: slug lama dialihkan 301 otomatis ke slug baru.

## 6. Catatan

- FAQ rich result di Google kini dibatasi (umumnya hanya situs pemerintah/kesehatan); FAQPage tetap dipasang karena valid
  dan membantu pemahaman halaman, tetapi jangan menjanjikan tampilan FAQ di hasil pencarian.
- Gambar OG sengaja JPG/PNG (WhatsApp/Facebook belum andal membaca WebP); `og-default.jpg` 1200x630 dipakai bila konten tak punya gambar.
- Foto alumni/testimoni (`storage/`) dan gambar di dalam isi editor belum dikonversi ke WebP.
