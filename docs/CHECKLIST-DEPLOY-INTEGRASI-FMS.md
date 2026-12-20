# Checklist deploy: Integrasi FMS (invoice otomatis dari pembayaran Midtrans)

Bagian dokumen ini ditulis pada tahap **email peserta dan UI admin**. Bagian skema, kredensial, dan prosedur go-live dilengkapi
pada tahap dokumentasi akhir; tanda **[diisi tahap dokumentasi akhir]** menandai tempatnya.
Server: cPanel, MySQL/MariaDB, `QUEUE_CONNECTION=sync`, cron `* * * * * php artisan schedule:run` (wajib tiap menit untuk integrasi ini).

**Fitur ini MATI secara bawaan** (`FMS_ENABLED=false`, `FMS_EMAIL_ENABLED=false`, `FMS_GO_LIVE_DATE` kosong). Dengan bawaan itu
situs, webhook Midtrans, dan semua halaman admin berperilaku persis seperti sebelum integrasi ada: tanpa kolom, menu, atau badge
baru dan tanpa query tambahan di daftar pendaftar dan sidebar. Konfigurasi FMS **tidak** masuk daftar rahasia wajib produksi:
kredensial kosong berarti fitur mati, bukan situs mati.

---

## 0. Ringkasan: apa yang ditambahkan tahap ini

| Area | Isi |
|---|---|
| Email peserta | Mailable `App\Mail\InvoicePesertaMail` (Markdown, tema dan logo `resources/views/vendor/mail` yang sudah ada) dengan dua templat: **INVOICE** (umumnya DP) dan **KWITANSI** (umumnya lunas). Templat dipilih menurut `documentType` pada PDF dari FMS, bukan menurut jenis pembayaran di web. |
| Lampiran | PDF **diambil ulang dari FMS saat email dikirim** (selalu versi terkini), diverifikasi (base64 ketat, sha256, awalan `%PDF`, maksimal 8 MB), dilampirkan dari memori. **PDF tidak disimpan** di database maupun disk; yang tercatat hanya nomor dokumen, jenis, ukuran, dan sha256 di riwayat percobaan. |
| Command | `fms:kirim-email` tiap menit (`withoutOverlapping`), batas `FMS_EMAIL_BATCH` (10) per putaran dan `FMS_ANGGARAN_DETIK` (40 dtk). Hanya berjalan bila `FMS_ENABLED` **dan** `FMS_EMAIL_ENABLED` menyala. |
| Pencegah email ganda | Klaim atomik (`UPDATE` bersyarat, tanpa `SKIP LOCKED`) dan `email_sent_at`. Sifatnya **at-least-once**: bila proses mati tepat setelah SMTP menerima email dan sebelum `email_sent_at` tertulis, email dikirim sekali lagi (celah ini diterima dan dicatat di docblock `FmsPengirimEmail`). |
| Kegagalan email | Backoff sendiri (1 mnt, 5 mnt, 15 mnt, 1 jam, lalu 6 jam) maksimal 8 percobaan, lalu `status_email = NEEDS_ADMIN`. **Tidak pernah menyentuh `status_sinkron`**: invoice di FMS tidak ikut gagal karena email peserta bermasalah. |
| UI admin | Kolom lencana **FMS** dan filter `?fms=` di daftar pendaftar PBK dan webinar; panel **Sinkron FMS** di detail pesanan; halaman **Pembayaran > Sinkron FMS** (perlu tindakan); badge jumlah di sidebar. |
| Tindakan admin | Kirim ulang, Kirim ulang email, Bangun ulang & kirim, Tandai ditangani manual, Perbaiki email peserta; semuanya tercatat di Log Aktivitas dengan 5 event baru berlabel Indonesia. |

Yang **tidak** berubah: pencatatan uang (`PembayaranService`, webhook, callback), arti kolom pesanan, dan semua tes lama.

---

## 1. Teks email peserta: DRAF, perlu persetujuan pemilik (keputusan D3 dan D7)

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

## 2. UI admin: akses, perilaku, dan keputusan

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
- Jendela sebelum `migrate`: bila kode baru terpasang tetapi tabel `fms_outbox` belum ada, halaman admin tetap terbuka (kolom, menu,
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

## 3. Uji di produksi / staging (bagian email dan UI)

1. Dengan `FMS_ENABLED=false`: buka daftar pendaftar, detail pesanan, dan sidebar sebagai admin dan super-admin. **Tidak boleh ada**
   kolom FMS, filter FMS, menu Sinkron FMS, atau panel FMS (tampilan sama seperti sebelum rilis).
2. Nyalakan integrasi di staging **[diisi tahap dokumentasi akhir]**; setelah satu pembayaran uji tercatat: kolom FMS menampilkan
   `Invoice terbit`, panel memuat nomor invoice, X-Request-Id, dan riwayat.
3. Paksa satu kegagalan (mis. pesanan uji beremail tidak sah): muncul di **Pembayaran > Sinkron FMS** dengan alasan `EMAIL_TIDAK_VALID`,
   badge sidebar bertambah satu; perbaiki email lalu "Bangun ulang & kirim"; baris hilang dari daftar setelah terbit.
4. Email: lihat bagian 1 (uji ke alamat sendiri). Ulangi "Kirim ulang email" dan pastikan konfirmasi diminta.
5. Pastikan admin biasa tidak melihat tombol Bangun ulang, Tandai ditangani manual, dan Perbaiki email (dan mendapat 403 bila
   memanggil URL-nya langsung).

---

## 4. Rollback

- **Hentikan email saja:** `FMS_EMAIL_ENABLED=false`, lalu `php artisan config:cache`. Email yang sedang menunggu tidak dikirim; baris tetap aman.
- **Hentikan seluruh integrasi:** `FMS_ENABLED=false`, lalu `php artisan config:cache`. Hook outbox berhenti menulis, command berhenti,
  UI daftar/sidebar hilang; panel di detail pesanan tetap menampilkan riwayat bagi pesanan yang sudah punya baris.
- Tidak ada perubahan skema pada tahap ini.

---

## 5. Keputusan pemilik (D1 sampai D15): default yang dipakai, perlu persetujuan

Semua nilai di bawah adalah **default konservatif yang dipakai pengembang**; belum disetujui pemilik kecuali ditulis lain.

| Id | Keputusan | Default yang dipakai, perlu persetujuan | Status implementasi |
|---|---|---|---|
| D1 | Tanggal go-live web | `FMS_GO_LIVE_DATE` = tanggal yang sama dengan go-live kredensial di FMS, diisi bersamaan **terakhir** setelah semua checklist hijau; sebelum itu hook tidak menulis | konfigurasi ada; prosedur **[diisi tahap dokumentasi akhir]** |
| D2 | Izin tombol | Tabel di bagian 2 | dikerjakan di tahap ini |
| D3 | Templat email | Bagian 1: pengirim `MAIL_FROM_ADDRESS`, Reply-To `CONTACT_EMAIL`, dua templat, tanpa BCC, sakelar `FMS_EMAIL_ENABLED=false` | dikerjakan di tahap ini; **teks menunggu persetujuan** |
| D4 | Perbaiki email yang tidak sah | Aksi super-admin "Perbaiki email peserta" (tercatat di Log Aktivitas) lalu "Bangun ulang & kirim" | dikerjakan di tahap ini |
| D5 | Nama peserta | Lebih dari 150 karakter: lipat spasi lalu potong 150; kurang dari 2 karakter: perlu tindakan admin | dikerjakan pada pembangun payload |
| D6 | Ledger berubah setelah invoice terbit | Tidak diblokir; peringatan baca-saja di panel; SOP memberi tahu Finance | dikerjakan di tahap ini |
| D7 | Email otomatis | Untuk DP (invoice) dan pembayaran penuh (kwitansi) | dikerjakan di tahap ini |
| D8 | Retensi | Riwayat percobaan 90 hari; payload beku dikosongkan setelah 365 hari | dikerjakan pada `fms:prune` |
| D9 | Latensi | Cukup cron per menit (invoice dan email 1 sampai 3 menit setelah bayar), tanpa pengiriman segera | dikerjakan |
| D10 | Pemberitahuan perlu tindakan | Badge sidebar dan filter daftar saja | dikerjakan di tahap ini |
| D11 | Pembayaran antara go-live FMS dan deploy web | `fms:cocokkan-outbox --dry-run --sejak=YYYY-MM-DD`; baris susulan **tidak** diemail | dikerjakan pada pencocok |
| D12 | Penamaan dan menu | Tabel `fms_outbox`; item "Sinkron FMS" di grup Pembayaran, terlihat admin dan super-admin | dikerjakan di tahap ini |
| D13 | ID transaksi Midtrans | Disimpan permanen di buku pembayaran (kolom nullable baru); baris lama memakai fallback ke API Midtrans | dikerjakan pada pencatatan |
| D14 | Jadwal self-paced | Tanggal jadwal dihilangkan (dikirim tanpa jadwal) | dikerjakan pada pembangun payload dan email |
| D15 | Pertanyaan hosting | Daftar di bawah; belum dijawab | **perlu dijawab sebelum staging** |

### D15: pertanyaan untuk penyedia hosting (belum dijawab)

1. Apakah **IP keluar** server web tetap dan dapat didaftarkan di allowlist IP FMS (shared hosting sering memakai IP keluar berbeda dari IP masuk)?
2. Versi **PHP** dan **MySQL/MariaDB** produksi (kode dijaga kompatibel PHP 8.1 dan SQL portabel)?
3. Apakah cron dapat berjalan **tiap menit** (bukan 5 atau 15 menit)? Bila tidak, latensi invoice dan email naik sebanding.
4. **Batas email per jam** dan kualitas SMTP (SPF, DKIM, DMARC)?
5. Apakah fungsi `exec`/proses latar belakang diizinkan (untuk `runInBackground` bila tugas terjadwal terasa lambat)?
6. Apakah jam server disinkronkan NTP (FMS menolak selisih jam lebih dari 5 menit)?
