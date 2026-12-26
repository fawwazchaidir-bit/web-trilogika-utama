# Kontrak integrasi APL: LSP → web utama

Dokumen ini **sama persis di dua repo**: LSP (`new-lsp.trilogikaedutama`) dan web utama (`web-trilogika-utama`). Bila salah satu diubah, ubah yang lain pada waktu yang sama (lihat [Test dan perubahan kontrak](#test-dan-perubahan-kontrak)).

Ditulis dan diperiksa terhadap kode `main` kedua repo pada 25 Desember 2026; setiap nama variabel, alamat, field, dan kode jawaban di bawah sudah dicocokkan dengan kodenya. Tidak ada kunci, nilai `.env`, alamat server, atau data peserta di sini.

## Tujuan

Sertifikat peserta LSP diterbitkan di web utama (keputusan pemilik, 11 Desember 2026). Karena itu, peserta yang pendaftarannya **diterima** di LSP dikirim ke web utama lewat satu panggilan API dari server LSP ke server web utama. Yang dikirim hanya data diri peserta dan skemanya, bukan dokumen dan bukan hasil asesmen.

Web utama pemilik data peserta yang sudah ada di sana (nama dan NIK tampil di sertifikat). Kiriman dari LSP karena itu hanya **melengkapi isian yang kosong** dan tidak pernah menimpa. Arahnya satu: LSP memanggil web utama; web utama tidak memanggil LSP.

## Konfigurasi

| Sisi | Variabel `.env` | Fungsi |
| --- | --- | --- |
| LSP | `WEB_UTAMA_INTEGRASI` | Sakelar, bawaan **mati**. Hanya `true`, `1`, `on`, atau `yes` yang menyalakan; nilai lain berarti mati. Selama mati tidak ada yang dikirim sekalipun alamat dan kunci terisi, dan kolom "Web Utama" serta tombol "Kirim ulang" tidak tampil. |
| LSP | `WEB_UTAMA_API_URL` | Alamat dasar web utama (`https://<domain-web-utama>`), tanpa `/api` di belakangnya. |
| LSP | `APL_API_KEY` | Kunci yang dikirim di header `X-API-Key`. |
| Web utama | `APL_API_KEY` | Kunci yang diterima. **Harus sama persis** dengan `APL_API_KEY` di LSP. Bila kosong, semua permintaan ke `/api/peserta/*` ditolak 401. |

Di LSP nilainya dibaca lewat `config/services.php` (`services.web_utama.enabled`, `.url`, `.api_key`); di web utama lewat `config/services.php` (`services.apl.api_key`). Isi tanpa tanda kutip, lalu jalankan `php artisan config:cache` di server yang bersangkutan.

`APL_API_KEY` **bukan** kunci LMS. Web utama memakai satu kunci per klien (`ValidateApiKey`): `APL_API_KEY` hanya membuka `/api/peserta/*`, dan `PESERTA_API_KEY` hanya membuka endpoint LMS yang berkunci (`POST /api/lms/certificates` dan `GET /api/lms/certificates/by-email`). Kunci yang satu tidak membuka endpoint yang lain. Aplikasi tidak memeriksa bahwa kedua kunci berbeda; pakailah nilai berbeda supaya bocornya satu kunci tidak membuka kedua kelompok endpoint.

## Kapan dikirim

- **Otomatis:** saat admin mengubah status pendaftaran di Review APL 01 dari bukan `diterima` menjadi `diterima`. Menyimpan `diterima` sekali lagi tidak mengirim ulang. Status tetap tersimpan sekalipun pengiriman gagal.
- **Manual:** tombol **Kirim ulang** di kolom "Web Utama" Review APL 01, hanya untuk pendaftaran berstatus `diterima`. Bila sakelar mati, alamatnya menjawab 404.
- Tidak ada pengiriman lain: tidak ada antrean dan tidak ada percobaan ulang otomatis. Pendaftaran yang diterima selama sakelar mati, atau yang pengirimannya gagal, harus dikirim dengan "Kirim ulang".

## Permintaan

```
POST {WEB_UTAMA_API_URL}/api/peserta/from-apl
X-API-Key: <APL_API_KEY>
Accept: application/json
Content-Type: application/json
```

Batas waktu 10 detik, tanpa percobaan ulang. Selain itu web utama menyediakan dua endpoint baca dengan header yang sama, dipakai untuk menguji sambungan saat deploy (perintahnya ada di `docs/DEPLOY.md` repo LSP): `GET /api/peserta/check-email?email=…` dan `GET /api/peserta/check-nik?nik=…`. Keduanya menjawab 404 dengan pesan "Peserta tidak ditemukan" bila tidak ada, 422 bila parameternya kosong atau tidak sah, dan tidak pernah memuat data pribadi. Kode LSP sendiri tidak memanggilnya.

## Field

LSP memeriksa kolom "LSP" di bawah sebelum mengirim (konstanta `ATURAN` di `WebUtamaPesertaService`). Bila gagal, tidak ada permintaan ke web utama: pendaftaran ditandai Gagal beserta **nama** isian yang bermasalah (nilainya tidak ditulis). Kolom "Web utama" adalah validasi penerima (`PesertaController::storeFromApl`).

| Field | Tipe dan batas | Wajib di LSP | Wajib di web utama | Disimpan di web utama |
| --- | --- | --- | --- | --- |
| `user_id` | integer (ID akun di LSP) | ya | ya | tidak, hanya dicatat di log web utama |
| `nama` | string, maks. 255 | ya | ya | ya |
| `nik` | string, maks. 255 | tidak | tidak, tetapi `nik` atau `email` wajib salah satu | ya |
| `email` | email, maks. 255 | ya | tidak, tetapi `nik` atau `email` wajib salah satu | ya |
| `telepon` | string, maks. 255 | tidak | tidak | ya |
| `tanggal_lahir` | tanggal `YYYY-MM-DD` (LSP: `date_format:Y-m-d`; web utama: `date`, lebih longgar) | tidak | tidak | ya |
| `tempat_lahir` | string, maks. 255 | tidak | tidak | ya |
| `jenis_kelamin` | `L` atau `P` | ya | tidak, tetapi bila diisi harus `L` atau `P` | ya |
| `warga_negara` | string, maks. 255 | tidak | tidak | ya |
| `pendidikan` | string, maks. 255 | tidak | tidak | ya |
| `alamat` | string, maks. 255 | ya | ya | ya |
| `kode_pos` | string, maks. 255 | tidak | tidak | ya |
| `nama_sekolah` | string, maks. 255 | tidak | tidak | ya |
| `kode_skema` | string, maks. 255 (nomor skema LSP, kode skema bersama) | ya | tidak | ya |
| `nama_skema` | string, maks. 255 (judul skema) | tidak | tidak | tidak, divalidasi lalu dibuang |

Catatan:

- `jenis_kelamin`: `L` laki-laki, `P` perempuan. LSP mengirim nilainya apa adanya; nilai lain ditolak LSP sebelum dikirim dan oleh web utama (422), tidak diubah diam-diam.
- Nilai `null` atau kosong tidak pernah menghapus isian yang sudah ada di web utama.
- `status` dan `program_id` **tidak pernah diterima dari LSP**: dikirim pun diabaikan. Peserta baru dibuat berstatus `active` tanpa program.
- Isi kiriman diambil dari data diri peserta (APL-01), email akun login peserta, dan skema pendaftarannya.

Contoh isi kiriman: lihat `tests/Fixtures/apl-peserta-CONTOH.json`. Berkas itu ada di kedua repo dengan isi yang sama dan seluruhnya data rekaan (CONTOH); jangan menyalin data peserta nyata ke dokumen atau test.

## Aturan penerimaan di web utama

1. Validasi sesuai tabel di atas. Gagal: 422.
2. Peserta dicari berdasarkan NIK, lalu email, hanya dari isian yang terisi. Pencarian mencocokkan string persis seperti tersimpan di web utama, tanpa normalisasi, dan NIK `-` dihitung terisi sehingga tetap dipakai sebagai kunci cari. Akibatnya NIK yang sama dengan penulisan berbeda (misalnya dengan titik atau spasi) tidak ditemukan lewat NIK; bila emailnya juga berbeda, dibuat peserta baru. Bila NIK dan email menunjuk **dua peserta berbeda**, kiriman ditolak (422 pada `nik`) supaya NIK tidak berganda dan salah satu peserta tidak tertimpa.
3. Peserta yang ditemukan dibandingkan dengan kiriman (normalisasi di bawah hanya berlaku pada perbandingan ini, bukan pada pencarian). Kiriman ditolak (422) bila tampaknya milik orang lain:
   - **NIK berbeda.** Kedua NIK dibandingkan tanpa spasi, titik, dan tanda hubung; NIK kosong atau hanya tanda hubung dianggap tidak ada.
   - **Nama berbeda**, kecuali NIK dan email sama-sama cocok. Nama dibandingkan tanpa beda huruf besar, spasi, dan tanda baca.
4. Peserta sudah ada dan lolos pemeriksaan: **hanya kolom yang masih kosong yang diisi** (alamat `-` dianggap kosong). Isian yang sudah ada tidak pernah diganti. Jawaban 200.
5. Peserta belum ada: dibuat dengan semua field yang diterima, berstatus `active`. Jawaban 201.

Jawaban sukses sengaja tanpa data pribadi: hanya `success`, `message`, `exists`, `peserta_id`, dan `status`.

## Kode jawaban

| Kode | Arti | Isi (bentuk) |
| --- | --- | --- |
| 200 | Peserta sudah ada; isian kosong dilengkapi | `{"success": true, "message": "Peserta sudah ada; hanya isian kosong yang dilengkapi", "exists": true, "peserta_id": 1, "status": "active"}` |
| 201 | Peserta baru dibuat | sama, dengan `"message": "Peserta berhasil dibuat"` |
| 401 | Kunci salah, kosong di permintaan, atau `APL_API_KEY` web utama kosong | `{"success": false, "message": "Unauthorized"}` |
| 422 | Validasi atau pemeriksaan penerimaan gagal | `{"success": false, "message": "Validation failed", "errors": {"nik": ["NIK berbeda dengan peserta beremail sama di web utama."]}}` |
| 429 | Terlalu banyak permintaan. Batas 60 per menit per alamat IP berlaku untuk seluruh rute `/api` (kecuali notifikasi Midtrans) dan dicek sebelum kunci diperiksa, sehingga permintaan yang ditolak 401 pun ikut menghabiskan jatah. Belum ada test otomatis untuk 429 di endpoint ini | jawaban standar Laravel |
| 500 | Galat di web utama | `{"success": false, "message": "Terjadi kesalahan pada server. Silakan coba lagi."}` |
| 503 | Web utama sedang maintenance, misalnya saat deploy (`php artisan down`) | tanpa isi `errors`; LSP mencatat "Web utama menjawab dengan kesalahan." dan tidak mengulang, jadi kirim ulang manual setelah web utama naik |

Pesan 422 lain yang dibuat kode penerima: `nik` "NIK sudah terdaftar pada peserta lain dengan email berbeda."; `nama` "Nama berbeda dengan peserta ber-NIK atau email sama di web utama."; `email` "Email atau NIK wajib diisi salah satu.". Kunci `errors` selalu nama isian; LSP hanya memakai nama isiannya.

### Cara LSP mencatat dan menampilkannya

Hasil tiap percobaan disimpan di baris pendaftaran (`data_sertifikasis`): `kirim_status` (`berhasil` atau `gagal`), `kirim_kode_http`, `kirim_pesan` (maks. 255 karakter), `kirim_at`, dan `web_utama_peserta_id` (dari `peserta_id` jawaban). Mencatat hasil ini tidak mengubah `updated_at` pendaftaran. Di Review APL 01 kolom "Web Utama" menampilkan **Terkirim**, **Gagal** (beserta kode HTTP dan pesannya), atau **Belum dikirim**, jam percobaan terakhir, dan tombol "Kirim ulang".

| Keadaan | Kode HTTP tercatat | Pesan di kolom "Web Utama" |
| --- | --- | --- |
| Peserta belum mengisi APL-01 | tidak ada | Peserta belum mengisi data diri (APL-01). |
| Data gagal aturan LSP | tidak ada | Data belum lengkap atau tidak sah: *nama isian*. |
| Alamat atau kunci di `.env` LSP kosong | tidak ada | Alamat atau API key web utama belum diisi di server. |
| Tidak tersambung atau melewati batas waktu | tidak ada | Tidak bisa terhubung ke web utama. |
| 401 | 401 | API key ditolak web utama. |
| 422 pada `nik` atau `nama` | 422 | Berbeda dengan peserta di web utama (isian: …). Samakan datanya, lalu Kirim ulang. |
| 422 pada isian lain | 422 | Ditolak web utama pada isian: …. |
| Kode gagal lain (429, 500, …) | kodenya | Web utama menjawab dengan kesalahan. |

Log LSP memuat ID pendaftaran, kode HTTP, dan teks hasilnya (teks tetap ditambah nama isian yang bermasalah); nilai data peserta dan isi jawaban web utama tidak ditulis ke log. Di web utama, log galat 500 (`Error storing peserta from APL`) memuat pesan pengecualian dan jejaknya; bila galatnya dari basis data, pesan itu dapat memuat nilai yang sedang disimpan, jadi log web utama harus dijaga seperti data pribadi.

## Batasan yang diketahui

- **Satu peserta, satu `kode_skema`.** Satu baris peserta di web utama hanya menyimpan satu `kode_skema`. Karena kiriman hanya mengisi kolom kosong, peserta yang sudah punya `kode_skema` tidak berubah walau dikirim untuk skema lain.
- **Kolom "Web Utama" tidak lengkap untuk kiriman lama.** Label "Belum dikirim" tidak berarti belum pernah dikirim: kiriman dari pengirim lama, sebelum pencatatan hasil ini ada, tidak tercatat di kolom itu (`docs/DEPLOY.md` repo LSP menyebut kiriman Januari 2026; rentang pastinya belum diperiksa dari data server). "Kirim ulang" untuk mereka tidak menimpa data yang sudah ada, tetapi juga tidak membetulkannya (misalnya jenis kelamin yang terlanjur keliru): koreksi data sesudah kiriman pertama dilakukan di web utama.
- **Tidak ada percobaan ulang otomatis.** Kiriman yang gagal tetap Gagal sampai admin memakai "Kirim ulang".

## Rotasi kunci

1. Buat kunci baru: `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Jangan memakai kunci LMS dan jangan menaruh kunci di chat, repo, atau tiket.
2. Pasang kunci yang **sama** di `APL_API_KEY` pada `.env` web utama dan `.env` LSP.
3. Jalankan `php artisan config:cache` di keduanya.

Selama kedua sisi belum sama, kiriman gagal dengan 401 ("API key ditolak web utama.") dan dapat dikirim dengan "Kirim ulang" setelah kuncinya sama. Uji sambungan sesudahnya dengan endpoint `check-email` di atas, memakai email rekaan.

## Test dan perubahan kontrak

- LSP: `tests/Feature/Integrasi/WebUtamaTest.php` (bentuk kiriman, pencatatan hasil, pesan) dan `tests/Feature/Integrasi/IntegrasiNonaktifTest.php` (sakelar mati).
- Web utama: `tests/Feature/Api/KontrakAplLspTest.php` (penerimaan, batas panjang, kode jawaban) dan `tests/Feature/Api/PesertaDariAplT3Test.php`.
- Kedua repo membaca berkas contoh yang sama, `tests/Fixtures/apl-peserta-CONTOH.json`. Isinya harus tetap identik di kedua repo.

Perubahan kontrak (field, batas panjang, kosakata, aturan penerimaan, kode jawaban) wajib mengubah **kedua repo pada waktu yang sama**: berkas contoh, test, dokumen ini, dan kodenya. Mengubah satu sisi saja membuat kiriman ditolak atau datanya salah tanpa ada yang gagal di sisi yang tidak diubah.

## Sumber di kode

| Hal | Letak |
| --- | --- |
| Sakelar, alamat, kunci (LSP) | `config/services.php`, bagian `web_utama` |
| Kunci penerima (web utama) | `config/services.php`, bagian `apl`; `app/Http/Middleware/ValidateApiKey.php` |
| Kapan dikirim | LSP: `DataSertifikasiController::updateStatus` dan `kirimUlang` |
| Permintaan, aturan LSP, pencatatan | LSP: `app/Services/WebUtamaPesertaService.php` (`ATURAN`, `payload()`, `kirim()`) |
| Rute | Web utama: `routes/api.php`, grup `peserta` |
| Validasi dan aturan penerimaan | Web utama: `app/Http/Controllers/API/PesertaController.php` (`storeFromApl` dan method bantunya) |
