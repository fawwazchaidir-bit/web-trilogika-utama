# Checklist deploy: perbaikan SEO

Urutan di server produksi (cPanel). Semua langkah aman diulang.

## 1. Sebelum/sesudah upload kode

```bash
php artisan migrate --force          # kolom meta_title/meta_description/image_alt + tabel slug_redirects
php artisan config:clear && php artisan route:clear && php artisan view:clear
php artisan images:webp              # salinan .webp untuk gambar yang sudah ada (program, artikel, portofolio, kategori, mitra)
```

`images:webp` tidak mengubah/menghapus gambar asli (hasilnya `foto.jpg.webp` di sebelahnya); bila PHP GD server
tidak mendukung WebP, perintah berhenti dengan pesan jelas dan situs tetap memakai gambar asli. `--dry-run` untuk melihat dulu.
Gambar yang diunggah admin sesudah ini otomatis dibuatkan `.webp`-nya.

## 2. `.env` produksi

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
- `https://trilogikaedutama.id/sitemap.xml` terbuka (XML), berisi halaman, program aktif, artikel, portofolio. Tidak ada `/daftar/`, `/pay-program/`, `/login`.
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
