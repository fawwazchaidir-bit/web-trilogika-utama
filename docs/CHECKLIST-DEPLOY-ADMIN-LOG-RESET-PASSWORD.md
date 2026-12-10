# Checklist deploy: log aktivitas, kelola admin, reset password

Instruksi sumber: `docs/TUGAS-DEVELOPER-ADMIN-LOG-RESET-PASSWORD.md`. Tiga PR berurutan (A → B → C); bagian di bawah ditambah per PR.
Server: cPanel, `QUEUE_CONNECTION=sync`, cron `schedule:run` aktif.

---

## PR-A: Log aktivitas

### A.0 URUTAN WAJIB: `migrate` SEBELUM kode baru aktif

Kode baru menulis ke tabel `activity_log` setiap ada perubahan data penting, **termasuk dari webhook Midtrans dan LMS** (perubahan
status `PesanProgram`). Bila kode aktif lebih dulu dari migrasinya, aksinya tetap berhasil (kegagalan menulis log tidak menggagalkan
aksi, lihat A.1c), **tetapi baris log untuk aksi di jendela itu hilang** dan tiap aksi menambah laporan error di log aplikasi. Log
yang hilang tidak bisa dipulihkan, jadi urutan `migrate` dulu tetap wajib.

Migrasi PR-A **aditif** (tabel baru), jadi menjalankannya lebih dulu aman untuk kode lama. Keempat migrasi **mandiri**: tidak
membaca `config/activitylog.php`, tidak memakai kelas paket `spatie/laravel-activitylog` maupun kelas aplikasi, dan nama tabelnya
punya cadangan literal `activity_log`. Itu yang membuat urutan di bawah bisa jalan saat server masih memakai kode, `vendor/`, dan
config lama. (Versi sebelumnya bergantung pada `config('activitylog.table_name')`, yang bernilai kosong di saat itu, dan `migrate`
gagal di MySQL/MariaDB dengan error 1103 `Incorrect table name ''`.)

**Prasyarat**

- Akun database aplikasi (yang dipakai `.env`) punya hak `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX` pada database; `DROP`
  hanya perlu untuk rollback (A.2). Pembacaan `information_schema` (cek keberadaan kolom/indeks) tidak butuh hak tambahan. Di cPanel,
  menambahkan user ke database dengan **ALL PRIVILEGES** sudah mencakup semuanya. Yang diuji hanya ALL PRIVILEGES; hak yang lebih
  sempit belum diuji.
- Di `.env`, **jangan** mengisi `ACTIVITY_LOGGER_TABLE_NAME` dan `ACTIVITY_LOGGER_DB_CONNECTION` (biarkan komentar seperti di
  `.env.example`). Migrasi yang jalan sebelum config baru ada selalu membuat tabel `activity_log` di koneksi bawaan.
- **Ketahui topologi dan siapkan `TRUSTED_PROXIES` sebelum deploy.** Apakah situs diakses langsung (cPanel biasa) atau di belakang
  Cloudflare/proxy? Bila di belakang proxy, siapkan daftar IP/CIDR-nya (lihat `docs/TUGAS-DEVELOPER.md`, bagian *Syarat Deploy:
  Reverse Proxy*). Alasannya ada di **A.1, syarat go/no-go**: batas login per IP (A.1b) menjadi senjata bagi penyerang bila IP
  pengunjung yang terbaca salah.

**Langkah**

1. Backup database.
2. Unggah **hanya keempat berkas migrasi** ke `database/migrations/`:
   `2026_12_07_151737_create_activity_log_table.php`, `2026_12_07_151738_add_event_column_to_activity_log_table.php`,
   `2026_12_07_151739_add_batch_uuid_column_to_activity_log_table.php`, `2026_12_07_160000_add_ip_and_user_agent_to_activity_log_table.php`.
3. `php artisan migrate:status`: yang berstatus **Pending** hanya keempat migrasi itu. Lalu `php artisan migrate --pretend`: SQL
   `create table` yang tampil harus menyebut tabel bernama `activity_log`. Bila nama tabelnya kosong, berhenti dan periksa berkas
   migrasi yang terunggah (itu gejala versi lama yang bergantung pada config).
4. `php artisan migrate --force`. Hasil yang benar: empat baris `DONE`.
   **Bila berhenti di tengah** (koneksi putus, timeout): DDL MySQL tidak bisa dibatalkan, tetapi keempat migrasi aman diulang.
   Cukup jalankan `php artisan migrate --force` lagi sampai empat baris selesai. Jangan menghapus tabel atau kolom secara manual.
5. **Verifikasi pasca-migrasi** (phpMyAdmin tab SQL, atau klien `mysql`):

   ```sql
   SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS kolom
   FROM information_schema.statistics
   WHERE table_schema = DATABASE() AND table_name = 'activity_log'
   GROUP BY index_name ORDER BY index_name;
   ```

   Harus ada enam baris: `PRIMARY` (id), `subject` (subject_type,subject_id), `causer` (causer_type,causer_id),
   `activity_log_log_name_index` (log_name), `activity_log_causer_created_idx` (causer_id,created_at),
   `activity_log_logname_created_idx` (log_name,created_at).

   ```sql
   SELECT column_name FROM information_schema.columns
   WHERE table_schema = DATABASE() AND table_name = 'activity_log'
     AND column_name IN ('event', 'batch_uuid', 'ip_address', 'user_agent');
   ```

   Harus mengembalikan empat baris. Terakhir `php artisan migrate:status`: keempat migrasi log berstatus **Ran**.
6. Baru sesudah itu pasang sisa kode, lalu `composer install --no-dev --optimize-autoloader` (paket baru
   `spatie/laravel-activitylog`).
   - **Server memakai git: hapus dulu keempat berkas migrasi dari langkah 2, baru `git pull`.** Berkas yang diunggah manual itu
     untracked di mata git, sehingga `git pull` menolak (`error: The following untracked working tree files would be overwritten by
     merge ... Aborting`). Tidak ada data yang rusak, tetapi deploy berhenti di sini. Hapus keempat berkas itu (isinya identik dengan
     yang akan datang dari git; migrasi tetap berstatus Ran karena yang dicatat tabel `migrations` hanya namanya):

     ```bash
     cd database/migrations && rm 2026_12_07_151737_create_activity_log_table.php \
       2026_12_07_151738_add_event_column_to_activity_log_table.php \
       2026_12_07_151739_add_batch_uuid_column_to_activity_log_table.php \
       2026_12_07_160000_add_ip_and_user_agent_to_activity_log_table.php && cd ../..
     git pull
     ```

     Alternatif: `git fetch origin && git reset --hard origin/<cabang-deploy>` (menimpa berkas bentrok tanpa perlu menghapus, tetapi
     juga **membuang perubahan lokal di berkas terlacak**; periksa `git status` dulu). Jangan memakai `git checkout -f <commit>`: itu
     berhasil menimpa berkas bentrok, tetapi meninggalkan HEAD terlepas (detached) sehingga `git pull` berikutnya gagal.
     Bila kode diunggah lewat zip/FTP, cukup timpa; tidak ada yang perlu dihapus.
   - Sesudahnya `git status` tidak boleh menampilkan berkas migrasi sebagai untracked/modified, dan `php artisan migrate:status`
     tetap menampilkan keempat migrasi log berstatus **Ran**.
7. `php artisan config:clear && php artisan route:clear && php artisan view:clear` (config baru `activitylog`). Langkah ini **wajib**
   bila config pernah di-cache (`config:cache`), dan **harus menyusul langkah 6 tanpa jeda**. Config lama yang ter-cache tidak punya
   bagian `activitylog` (paket melewati `mergeConfigFrom` saat config ter-cache). Sebelum perbaikan putaran 2, selama kode baru sudah
   aktif dan cache belum dibersihkan, **setiap penulisan log melempar error** yang ikut menggagalkan aksinya (simulasi: di SQLite,
   menyimpan satu `Setting` gagal dengan `ErrorException: Trying to access array offset on null`; di MariaDB, simulasi review,
   `QueryException 1146 Table 'activities' doesn't exist`). **Sekarang** `AppServiceProvider` mengisi bagian `activitylog` yang
   hilang dari `config/activitylog.php` (diuji: config `activitylog` dikosongkan, `Setting` dan reset password alumni tetap berhasil dan
   barisnya tertulis ke `activity_log`), dan kegagalan menulis log apa pun tidak lagi menggagalkan aksi (A.1c). Jadi jendela antara
   `git pull` dan `config:clear` tidak lagi membuat webhook pembayaran atau aksi admin menjawab 500. `config:clear` tetap wajib:
   `config/audit.php` dan perubahan `.env` hanya terbaca setelah cache dibersihkan.
   Supaya jendela itu hilang: jalankan langkah 6 dan 7 sebagai satu rantai perintah dan, bila memungkinkan, di dalam mode
   pemeliharaan (pengunjung dan webhook mendapat 503, bukan 500):

   ```bash
   php artisan down
   git pull && composer install --no-dev --optimize-autoloader \
     && php artisan config:clear && php artisan route:clear && php artisan view:clear \
     && php artisan up
   ```

   Bila rantai berhenti di tengah, `php artisan up` memang tidak dijalankan: perbaiki penyebabnya, selesaikan sisa langkah 6-7, baru
   `php artisan up`. Sesudah deploy, buka dashboard Midtrans dan pastikan tidak ada notifikasi pembayaran yang tertunda atau gagal
   terkirim selama jendela deploy.

**Yang sudah diuji (MariaDB 10.11.14, bukan MySQL):** (a) simulasi urutan di atas pada worktree tanpa paket dan tanpa
`config/activitylog.php`: `migrate --force` sukses, `migrate:rollback --step=4` sukses, `migrate` lagi sukses, dan hasilnya
identik; (b) `migrate:fresh` penuh; (c) kegagalan buatan di enam titik berbeda (setelah `CREATE TABLE`, setelah indeks pertama,
setelah kolom `event`, `batch_uuid`, `ip_address`/`user_agent`, dan setelah indeks pertama migrasi terakhir), lalu `migrate` diulang
dan sukses dengan skema identik; (d) skema akhir identik dengan skema migrasi versi lama, dan `SHOW CREATE TABLE` / `SHOW INDEX`
sesuai daftar langkah 5; (e) bentrokan `git pull` pada langkah 6 direproduksi di repo git percobaan (bukan di cPanel): `git pull`
di atas berkas migrasi yang diunggah manual berhenti dengan error di atas, sedangkan menghapus berkasnya lalu `git pull`, atau
`git fetch` + `git reset --hard origin/<cabang>`, berhasil dan meninggalkan `git status` bersih; `git checkout -f <commit>` berhasil
tetapi membuat HEAD terlepas; (f) risiko cache config lama pada langkah 7 (lihat di sana). **Belum diuji:** MySQL 5.7/8.0 dan hak
akses database yang lebih sempit dari ALL PRIVILEGES.

**Catatan ukuran indeks (analisis, bukan hasil uji di MySQL).** `log_name` `varchar(255)` utf8mb4 bernilai 1020 byte, dan indeks
gabungan `(log_name, created_at)` sekitar 1025 byte. Itu muat di batas 3072 byte format baris `DYNAMIC` (bawaan MySQL 5.7 ke atas dan
MariaDB 10.2 ke atas), tetapi melebihi batas 767 byte per kolom pada format `COMPACT` (bawaan MySQL 5.6 dan MariaDB 10.1). Di MariaDB
10.11, tabel `COMPACT` memang menolak `varchar(255)` utf8mb4 yang diindeks (error 1709; MySQL menyebutnya error 1071). Risiko ini bukan
hal baru: `users.email` (unique), `categories.slug`, `e_sertifs.uuid`, dan beberapa tabel lain yang sudah berjalan di produksi memakai
kolom `varchar(255)` utf8mb4 yang diindeks, sama lebarnya dengan indeks bawaan paket (`log_name`, `subject_type`, `causer_type`).
Karena itu kolom tidak diperkecil (skemanya tetap sama dengan bawaan paket). Bila `migrate` tetap berhenti dengan error 1071 atau
1709, jangan dipaksa: itu berarti server memakai format `COMPACT`; laporkan versi dan format baris tabelnya.

### A.1 Setelah deploy

- Login sebagai super-admin: menu **Setting → Log Aktivitas** harus muncul, dan baris `login` Anda harus tampil.
- Login sebagai admin biasa: menu itu tidak tampil dan `/admin/activity-log` menjawab 403.
- **SYARAT GO/NO-GO, cek IP (`TRUSTED_PROXIES`), SEGERA setelah deploy (jangan menunggu sehari):** `POST /login` dibatasi 30 per
  menit per IP (A.1b). Bila situs di belakang proxy/Cloudflare dan `TRUSTED_PROXIES` kosong, `request()->ip()` berisi IP proxy,
  seluruh pengunjung berbagi satu jatah, dan satu orang yang mengirim 30 percobaan login per menit bisa memblokir login semua orang.
  Caranya: (1) login sebagai super-admin dari perangkat Anda, buka **Log Aktivitas**, dan lihat kolom IP baris `login` terbaru;
  nilainya harus sama dengan IP publik Anda (cek di situs "what is my IP"), **bukan** IP proxy/Cloudflare; (2) ulangi dari jaringan
  lain (mis. data seluler): IP baris barunya harus sama dengan IP publik jaringan itu. Cek (1) yang menentukan; cek (2) hanya
  pelengkap (di belakang Cloudflare, dua jaringan bisa lewat node berbeda sehingga IP yang berbeda saja belum membuktikan apa-apa).
  Bila salah satunya gagal, status **NO-GO**: isi
  `TRUSTED_PROXIES` di `.env` dengan IP/CIDR proxy (jangan `*` kecuali proxy dijamin menimpa `X-Forwarded-For`), jalankan
  `php artisan config:clear`, lalu ulangi pengecekan. Rilis belum dianggap selesai sebelum kedua cek lolos. Cek lagi sehari kemudian
  (kolom IP tidak boleh didominasi satu alamat).
- **Cek kebocoran (sekali):** buka halaman Log Aktivitas dengan DevTools > Network, lalu lihat respons `activity-log?...`. Tiap baris
  hanya boleh berisi kunci `created_at`, `pelaku`, `jenis`, `event`, `objek`, `ip_address`, `detail`, `DT_RowIndex`; tidak boleh ada
  `subject`, `causer`, atau `properties` di luar `detail`. Pastikan juga `APP_DEBUG=false` di `.env` produksi. Nilai Setting hanya
  dicatat untuk kunci di daftar putih `AuditLog::LOGGABLE_SETTING_KEYS` (`sertifikat_pejabat_nama`, `sertifikat_pejabat_instansi`,
  `referral_cashback_percentage`); untuk kunci lain (mis. `midtrans_server_key`, atau kunci baru yang belum didaftarkan) nilainya
  tampil `[disembunyikan]` di kolom Detail. Menambah Setting baru yang nilainya perlu terlihat di log berarti menambahkan kuncinya
  ke daftar itu, setelah memastikan nilainya bukan rahasia atau data pribadi. Daftar putih yang sama dipakai **saat membaca**:
  baris log Setting yang sudah ada di tabel (mis. di staging/dev yang pernah menjalankan versi awal PR ini, yang mencatat `value`
  polos) tetap tampil `[disembunyikan]` bila kuncinya tidak terdaftar. Itu hanya penyamaran tampilan; isi kolom `properties` di
  database tidak berubah. Produksi tidak terdampak (tabel `activity_log` baru dibuat oleh rilis ini). Untuk lingkungan lain yang
  databasenya pernah memuat versi awal, hapus barisnya bila nilai polosnya tidak boleh tersisa:
  `DELETE FROM activity_log WHERE subject_type = 'App\\Models\\Setting';` (MySQL membaca `\\` sebagai satu backslash).
- Retensi berjalan otomatis lewat cron yang sudah ada: log otentikasi 180 hari (`audit:prune-auth`), semua log 365 hari
  (`activitylog:clean`). Cek sekali: `php artisan schedule:list`. Baris ringkasan `login_gagal_ditekan` (lihat A.1b) berlog
  `auth`, jadi ikut dipangkas pada 180 hari.

### A.1b Batas penulisan log login gagal (anti-banjir)

`login_gagal` dan `login_terkunci` bisa dipicu siapa pun tanpa login. Supaya tabel `activity_log` tidak bisa dibanjiri, jumlah
**baris rinci** dibatasi di `config/audit.php` (kunci `login_gagal`); semua angka punya bawaan yang wajar dan **tidak wajib diisi**
di `.env`:

| Pengaturan (`.env`) | Bawaan | Arti |
|---|---|---|
| `AUDIT_LOGIN_GAGAL_PER_IP_PER_MENIT` | 10 | Baris rinci dari satu IP per menit (email tak dikenal atau akun non-staff) |
| `AUDIT_LOGIN_GAGAL_GLOBAL_PER_JAM` | 500 | Total baris (rinci + ringkasan per IP) per jam, semua IP, untuk kelompok yang sama |
| `AUDIT_LOGIN_GAGAL_STAFF_PER_IP_PER_MENIT` | 30 | Sama, untuk percobaan pada akun **admin/super-admin yang nyata** (jatah terpisah) |
| `AUDIT_LOGIN_GAGAL_STAFF_GLOBAL_PER_JAM` | 500 | Sama, total per jam kelompok staff |

- Kelompok staff dan umum punya jatah terpisah supaya banjir email acak tidak menyembunyikan serangan pada akun admin.
- **Tidak ada percobaan yang hilang tanpa terhitung.** Di atas batas, percobaan dihitung di baris ringkasan **`login_gagal_ditekan`**
  (halaman Log Aktivitas, filter event): satu baris **per IP per jam** yang di-update (properti `jumlah`, `periode_mulai`,
  `periode_selesai`, `terakhir`). Bila jatah global jam itu habis (serangan dari banyak IP), sisanya masuk satu baris ringkasan
  global per kelompok per jam (`cakupan = global`, kolom IP kosong). Jadi untuk permintaan yang berurutan, baris baru per jam paling
  banyak batas global + 1; di bawah konkurensi tinggi angka ini kasar (lihat butir "Hitungan disimpan di cache" di bawah).
- Baris ringkasan = tanda **ada serangan atau salah ketik massal**: lihat IP dan `jumlah`-nya. Sebelum 1 jam berlalu, nilainya terus naik.
- Email yang dicatat paling panjang 100 karakter. Isian yang **bukan format email** (sering kali password yang salah diketik di
  kolom email, atau berisi karakter kontrol/CR-LF/UTF-8 rusak) tidak disimpan mentah: hanya tertulis `[bukan format email, N karakter]`.
- Hitungan disimpan di cache (`CACHE_DRIVER=file` di produksi cukup). Setelah `php artisan cache:clear` hitungan mulai dari nol
  (jatah jam itu bisa terpakai sekali lagi); itu tidak berbahaya.
- **Batas ini kasar, bukan batas keras.** Di driver `file`, penambahan hitungan adalah baca-ubah-tulis tanpa kunci. Bila banyak
  percobaan login gagal tiba benar-benar bersamaan (konkurensi tinggi), sebagian hitungan saling menimpa dan baris rinci yang lolos
  bisa beberapa kali lipat batas. Pengukuran: 8 proses PHP paralel, batas 500, yang lolos sekitar 750 sampai 2.200 baris per jam per
  kelompok; tidak ada batas atas yang dijamin. Jumlahnya tidak ikut naik sebanding dengan jumlah percobaan (3.200 dan 24.000
  percobaan menghasilkan angka yang sebanding), jadi tabel tetap tidak bisa dibanjiri: ribuan baris per jam per kelompok, bukan
  ratusan ribu; `POST /login` juga dibatasi per IP (butir di bawah). Jangan membaca angka batas di tabel di atas sebagai jaminan
  jumlah baris. Bila suatu saat perlu batas yang ketat, pakai cache yang atomik: `CACHE_DRIVER=database` (diuji: 8 proses
  paralel, batas 500, tepat 500 yang lolos) atau `redis`, tanpa mengubah kode pembatas; atau penghitung SQL `UPDATE ... SET n = n + 1`.
  Catatan: repo ini belum punya migrasi tabel cache. Sebelum mengganti ke `CACHE_DRIVER=database`, buat tabelnya dulu
  (`php artisan cache:table` lalu `php artisan migrate`); bila hanya `.env` yang diganti, setiap akses cache (termasuk throttle
  login) gagal sampai tabel itu ada.
- Di sisi permintaan, `POST /login` dibatasi **30 per menit dan 300 per jam per IP** (limiter `login`, konstanta di
  `RouteServiceProvider`), di atas batas lama 5 percobaan per kombinasi email + IP. Lewat batas: halaman 429 berbahasa Indonesia.
  Pengguna sah di belakang satu NAT kantor/kampus tidak terganggu pada angka ini; bila ada lokasi dengan >30 login per menit
  (jarang), naikkan konstanta `LOGIN_PER_MINUTE`. `POST /register` memakai limiter form publik (60 per menit, 500 per jam per IP).
  **Semua batas per IP bergantung pada IP yang benar** (lihat A.1, syarat go/no-go `TRUSTED_PROXIES`): bila situs di belakang
  proxy/Cloudflare dan `TRUSTED_PROXIES` belum diisi, seluruh pengunjung terlihat sebagai satu IP, sehingga mereka berbagi satu jatah
  login (30 per menit) dan satu jatah baris rinci log, dan satu penyerang cukup untuk membuat login semua orang menjawab 429.
  (Batas lama per kombinasi email + IP hanya bisa mengunci satu akun, bukan login semua orang.) Jalankan cek go/no-go di A.1 SEBELUM mengandalkan batas ini.
- Pembuatan user lewat pendaftaran publik/login Google **tidak lagi** menulis baris log (barisnya sendiri di tabel `users` sudah
  menjadi catatan). User yang dibuat admin tetap tercatat (`user_dibuat`). Webhook Midtrans/LMS dan API server-to-server hanya menulis
  log setelah signature/API key valid, dan perubahan status pembayaran dari webhook **tetap tercatat**.
- Setelah deploy: `php artisan config:clear` (ada `config/audit.php` baru; sudah tercakup di langkah 7 A.0). Cek sehari kemudian:
  filter event `login_gagal_ditekan` di halaman log. Banyak baris dengan `cakupan = global` berarti ada serangan dari banyak IP,
  atau batas global terlalu kecil untuk trafik Anda.

### A.1c Kegagalan menulis log tidak menggagalkan aksi (perilaku dan cara memeriksa)

**Perilaku.** Log ditulis SESUDAH aksinya terjadi (password sudah berganti, sertifikat sudah terbit, pengguna sudah login). Karena itu
kegagalan menulis log (tabel hilang, database menolak INSERT, hook gagal, cache pembatas rusak, config rusak) **tidak boleh** berujung
error 500 atau membatalkan transaksi aksinya (satu pengecualian, lihat di bawah: deadlock dan koneksi putus pada transaksi bisnis). Yang dijamin: aksi bisnis tetap berhasil dan tersimpan, tidak ada baris log setengah
jadi, dan kegagalannya **dilaporkan** (bukan ditelan diam-diam). Yang **tidak** dijamin: baris log yang gagal ditulis itu hilang
(tidak ada antrean ulang), sehingga jejak audit bisa bolong. Karena itu laporan di bawah harus diperiksa, bukan diabaikan.

**Mekanisme (satu penjaga per jalur tulis).**

| Jalur tulis | Penjaga |
|---|---|
| Log otomatis model (`Program`, `PesanProgram`, `PromoCode`, `Setting`, `ESertif`, `User`, dst.), termasuk yang jalan di dalam `DB::transaction` (mis. publish sertifikat) | `App\Support\ActivityLoggerAman` (menggantikan `ActivityLogger` paket di `AppServiceProvider`) membungkus `log()`: `tapActivity`, hook `saving`, dan INSERT; serta `getActivity()`: pembuatan model `Activity` dan penentuan pelaku (callback pelaku yang melempar, `activity_model` tidak valid) |
| `AuditLog::record()` (reset password, hapus user, publish surat, ekspor, dst.) | `AuditLog::tahanGagal()` |
| Listener otentikasi (login, logout, login gagal, terkunci, reset password) beserta pembatas penulisannya | Setiap handler `LogAuthActivity` dibungkus `AuditLog::tahanGagal()` |

Kegagalan di dalam transaksi bisnis hanya menggagalkan satu statement INSERT log: transaksi aksinya jalan terus sampai commit (diuji di
SQLite dan MariaDB 10.11: statement sebelum dan sesudah log yang gagal tetap tersimpan, level transaksi tidak berubah). **Pengecualian:
deadlock dan koneksi putus.** Pada deadlock InnoDB (SQLSTATE `40001`, MySQL 1213) server membatalkan SELURUH transaksi korban, dan pada
koneksi putus transaksinya hilang bersama koneksinya. Bila INSERT log menjadi korban di dalam transaksi bisnis, kegagalannya
**dilempar ulang** (`AuditLog::mematikanTransaksi()`), bukan ditelan: Laravel membatalkan transaksinya dengan bersih (tidak ada tulis
separuh) dan, bila `DB::transaction()` dipanggil dengan argumen `$attempts` di tingkat terluar, mengulangnya. Dampaknya bagi pengguna:
aksi itu menjawab error (bukan sukses semu) dan cukup diulang, sama seperti deadlock pada statement bisnis mana pun. Bila ditelan, yang
terjadi (direproduksi di MariaDB 10.11 dengan dua proses): update sebelum log hilang, update sesudah log tersimpan tanpa transaksi, lalu
commit gagal `There is no active transaction`. Di luar transaksi, dan untuk lock wait timeout (1205, bawaan hanya membatalkan statement
itu), kegagalan log tetap ditelan. Kegagalan
**sanitasi** properti (`tapActivity`) sengaja tidak ditelan di tempat: bila ditelan, spatie tetap menyimpan baris dengan properti
mentah (nilai rahasia Setting akan masuk log). Penjaga di `log()` membatalkan seluruh baris itu (gagal tertutup).
Kegagalan **sebelum** tahap tulis (pelaku tidak bisa ditentukan, `activity_model` salah) diperlakukan sama pada kedua jalur: seluruh baris
dibatalkan (bukan ditulis tanpa pelaku, yang tampak seperti aksi sistem), kegagalannya dilaporkan satu kali, dan aksi bisnisnya jalan terus.

**Cara memeriksa (rutin, dan SEGERA setelah deploy A.0):**

```bash
# Setiap kegagalan menulis log meninggalkan satu baris WARNING berpenanda tetap, diikuti exception-nya (ERROR) dengan jejak lengkap.
grep -c "Log aktivitas gagal ditulis" storage/logs/laravel-*.log
grep -h -A3 "Log aktivitas gagal ditulis" storage/logs/laravel-$(date +%F).log | head -40
```

- Hasil yang benar setelah deploy normal: **0** baris. Angka di atas 0 berarti ada baris log yang hilang; baca exception yang menyusul
  baris penanda. Penyebab yang lazim: tabel `activity_log` belum ada atau namanya salah (migrasi A.0 belum jalan), akun database tanpa hak
  `INSERT` pada tabel itu, `CACHE_DRIVER=database` tanpa tabel cache (pembatas log gagal login), atau disk penuh.
- Tabel yang rusak tetap memunculkan satu baris peringatan per aksi, jadi angkanya bisa besar; itu tanda untuk memperbaiki penyebabnya,
  bukan menaikkan batas. `LOG_LEVEL=warning` (bawaan `.env.example`) sudah cukup untuk mencatat keduanya.
- Penanda `konteks` pada baris peringatan menyebut event yang gagal (mis. `event updated`, `event reset_password_alumni`,
  `otentikasi: login_gagal`).

**Uji di staging (bukan produksi):** ganti nama tabel sementara, jalankan satu aksi admin, lalu kembalikan.

```sql
RENAME TABLE activity_log TO activity_log_sementara;
-- Di aplikasi: ganti password alumni, atau publish satu surat draf. Aksinya harus BERHASIL (bukan error 500).
RENAME TABLE activity_log_sementara TO activity_log;
```

Setelah itu `grep` di atas harus menunjukkan baris baru, dan halaman Log Aktivitas tidak memuat baris untuk aksi yang baru kamu jalankan
(itu yang dimaksud "jejak bolong").

### A.2 Rollback

Rollback kode aman. Tabel `activity_log` boleh dibiarkan (data audit). Hanya bila benar-benar perlu membuang tabelnya:
`php artisan migrate:status` dulu, lalu `php artisan migrate:rollback --step=4` **hanya bila** keempat migrasi log adalah empat migrasi
terakhir yang berstatus Ran (bila ada migrasi lain sesudahnya, mis. dari PR-B/PR-C, `--step=4` akan membatalkan migrasi yang salah).
Rollback ini membuang seluruh data log. Diuji di MariaDB 10.11 (lihat A.0).

---

## PR-B: Super-admin kelola admin (undangan, suspend, pengaman)

PR ini ditumpuk di atas PR-A (butuh `AuditLog`). Setelah PR-A merge, ganti base PR-B ke `main` sebelum merge.

### B.0 SMTP produksi WAJIB jalan SEBELUM PR-B live

Menambah user kini **tidak lagi memakai password yang diketik**: sistem mengirim email undangan. Tanpa SMTP yang berfungsi, user baru
tidak bisa mengaktifkan akunnya. Sebelum deploy:

1. Isi `MAIL_*` di `.env` produksi (akun email cPanel, mis. `noreply@trilogikaedutama.id`, port 465/SSL atau 587/TLS) dan `MAIL_FROM_ADDRESS`.
2. Uji kirim: `php artisan tinker` → `Mail::raw('uji', fn ($m) => $m->to('email-anda@...')->subject('Uji SMTP'));` dan pastikan masuk **Inbox**, bukan Spam.
3. Pasang **SPF** dan **DKIM** untuk domain pengirim di cPanel (Email Deliverability). Tanpa itu email undangan sering masuk Spam.
4. Fallback bila email tetap bermasalah, **berbeda per role** (pesan peringatan setelah Tambah User menyebut tombol yang sesuai):
   - staf (admin/super-admin): tombol **Salin Link Undangan** atau **Kirim Ulang Undangan** di daftar user (link tampil sekali, berlaku 24 jam);
   - alumni/guest, **setelah PR-C live**: tombol **Salin Link Reset** (ikon tautan) di baris user itu (link tampil sekali, berlaku 60 menit). Pesan
     peringatan menunjuk tombol ini karena link dibuat tanpa mengirim email, jadi tetap jalan saat SMTP mati. **Lupa Password** hanya jalur kedua
     (pemilik akun mengatur password sendiri setelah SMTP pulih), sebab ia butuh SMTP yang sama dengan yang baru gagal;
   - alumni/guest, **bila PR-B live lebih dulu dari PR-C**: tombol Salin Link Reset belum ada, jadi pesan versi PR-B hanya menyuruh memperbaiki SMTP lalu
     meminta pemilik akun memakai **Lupa Password**. Pesan itu sengaja tidak menyebut tombol yang belum ada, sehingga **urutan deploy PR-B lalu PR-C
     tidak perlu tanpa jeda** untuk hal ini. Halaman "Link undangan ini sudah tidak berlaku" (sama untuk semua role) tidak menjanjikan tombol khusus
     staf: arahannya netral, "hubungi administrator untuk meminta undangan baru".

### B.1 Migrasi (aditif; jalankan SEBELUM kode baru aktif)

| Migrasi | Isi |
|---|---|
| `2026_12_07_170000_add_suspend_and_password_set_to_users_table` | kolom `users.password_set_at`, `suspended_at`, `suspended_by` (FK `users.id`, `nullOnDelete`) + indeks `suspended_at`; **backfill** `password_set_at = COALESCE(updated_at, created_at)` untuk user yang sudah punya password |
| `2026_12_07_170100_create_admin_invitation_tokens_table` | tabel token undangan (terpisah dari `password_reset_tokens`) |

Urutan: backup DB → `php artisan migrate --pretend` (pastikan hanya dua migrasi ini yang pending) → unggah dua berkas migrasi →
`php artisan migrate --force` → baru unggah sisa kode → `php artisan config:clear && php artisan route:clear && php artisan view:clear`
(broker `invites` baru di `config/auth.php`, route baru).

Kode lama aman terhadap kolom baru (semua nullable). **Backfill penting**: tanpa itu semua admin lama tampil "Belum aktivasi".

### B.2 Verifikasi setelah deploy

- `/admin/user` sebagai super-admin: muncul kolom **Status** (Aktif / Belum aktivasi / Ter-suspend). Admin lama harus berstatus **Aktif**.
- Tambah user uji (role `admin`, email Anda sendiri): email "Undangan Admin Trilogika Edutama" tiba, tombol **Atur Password** membuka halaman set password, setelah itu bisa login. Hapus akun uji sesudahnya.
- Pesan gagal-email (uji di staging dengan SMTP dimatikan, atau lewat tes `KelolaAdminTest`): Tambah User role `admin`/`super-admin` menyebut
  "Salin Link Undangan" dan "Kirim Ulang Undangan"; role `alumni`/`guest` menyebut tombol "Salin Link Reset" (setelah PR-C live; tombolnya benar-benar ada di baris akun baru itu
  dan jalan saat SMTP mati) dan "Lupa Password" sebagai jalur kedua. Sebelum PR-C live, pesan alumni/guest hanya menyebut SMTP dan "Lupa Password". Akunnya tetap dibuat.
- **Link undangan mati setelah password diatur (uji sekali):** undang akun uji (email Anda sendiri), JANGAN klik tombol di email. Buka
  "Lupa Password" untuk email itu dan selesaikan reset dari email kedua. Lalu buka lagi link dari email pertama: harus tampil
  "Link undangan ini sudah tidak berlaku" tanpa form. Hapus akun uji sesudahnya.
- Cek jadwal: `php artisan schedule:list` memuat `auth:clear-resets invites` (harian 02:30, membersihkan token undangan kedaluwarsa;
  butuh cron `schedule:run` yang sudah ada).
- Suspend akun uji lain: login ditolak dengan pesan "Akun Anda dinonaktifkan. Hubungi super-admin."; sesi yang sedang terbuka terlempar pada klik berikutnya.
- Login sebagai admin biasa: tombol Tambah User, Role, Suspend, Hapus, dan undangan **tidak tampil**; tombol Edit hanya untuk akun alumni/guest.

### B.3 Perubahan perilaku yang perlu diketahui tim

- Form **Tambah User** tidak punya field password lagi (semua role, termasuk alumni/guest, menerima undangan). Form **Edit User** juga tidak lagi bisa mengganti password; reset ada di PR-C.
- **Hapus permanen** hanya super-admin dan hanya untuk akun yang tidak punya data terkait. Ditolak bila `User::hasTransactionalData()` (promo/referral/surat buatannya,
  pendaftaran alumni, data sertifikasi, atau aktivitas non-login di log) **atau** `DataTerkaitAkun::ada()` (order yang cocok lewat email, sertifikat lewat data peserta,
  dst.; kontrak T1 dari main). Penolakan dijawab **HTTP 409** `{"message": "Akun ini punya data terkait. Gunakan fitur Suspend."}` (bukan 422); penolakan super-admin
  aktif terakhir tetap 422. Pemeriksaan dan penghapusan satu transaksi dengan kunci baris super-admin; log `user_dihapus` hanya ditulis bila semua pemeriksaan lolos.
  FK `created_by` kini `SET NULL` (migrasi T1), jadi menghapus pembuat tidak lagi ikut menghapus promo/referral/surat; guard di atas tetap berlaku. Untuk akun seperti itu gunakan **Suspend**.
- **Hapus permanen gagal tertutup bila log aktivitas tidak bisa dibaca.** Menulis log yang gagal tidak menggagalkan aksi (A.1c), tetapi hapus permanen tidak bisa
  dibatalkan dan pengamannya membaca log: tabel `activity_log` yang hilang/rusak berarti jejak akun tidak bisa dipastikan kosong, jadi hapus ditolak **HTTP 503**
  `{"message": "Riwayat aktivitas akun tidak bisa diperiksa saat ini, jadi hapus permanen ditolak demi keamanan. Gunakan Suspend, atau coba lagi setelah log aktivitas pulih."}`
  (versi non-ajax: flash error yang sama). Akun yang jelas punya data lewat FK tetap dijawab 409. Kegagalan bacanya dilaporkan seperti kegagalan log lain:
  satu baris `Log aktivitas gagal ditulis` di log aplikasi dengan `konteks` = `cek jejak aktivitas akun sebelum hapus` (kalimat "aksi bisnis tetap dilanjutkan" pada baris itu
  tidak berlaku di sini: hapusnya justru ditolak). Uji di staging: ganti nama tabel `activity_log` sementara, coba hapus akun uji, harus 503 dan akunnya tetap ada; kembalikan nama tabel.
- **Pengaman "super-admin aktif terakhir" tahan balapan di MySQL/MariaDB.** Hapus, suspend, dan ubah role berjalan dalam transaksi yang diawali **satu locking read** atas
  seluruh super-admin aktif (`User::kuerySuperAdminAktifTerkunci()`, join tanpa subquery, `FOR UPDATE`), lalu mengunci baris akun yang dituju; keputusan "terakhir" diambil dari daftar id hasil
  pembacaan terkunci itu (dua pengaman yang masing-masing sudah cukup; di MariaDB invarian baru pecah lagi bila KEDUANYA dilepas, 8 dari 8 percobaan). Alasannya: isolasi bawaan InnoDB (REPEATABLE READ) membentuk snapshot pada SELECT biasa pertama dalam transaksi. Versi sebelumnya memulai dengan SELECT biasa
  (scope `role()` mencari tabel `roles`), sehingga setelah menunggu kunci, `refresh()` dan `COUNT` membaca data lama. Diuji di MariaDB 10.11 dengan `php -S` 6 worker dan sesi nyata
  (dua super-admin aktif saling hapus/suspend/turunkan role bersamaan, dua DELETE ke akun bersih yang sama, dan permintaan yang menunggu kunci saat sesi lain menghapus aktornya):
  sebelum perbaikan saling hapus melanggar invarian 6 dari 8 percobaan, saling suspend 6 dari 6, saling turunkan role 6 dari 6, permintaan yang menunggu kunci 6 dari 6
  (semuanya berakhir dengan **0 super-admin aktif**), dan DELETE ganda ke akun bersih 5 dari 6 (`user_dihapus` ganda); sesudahnya 0 dari 8 pada semua skenario, termasuk varian yang
  membuat kedua permintaan antre di kunci yang sama. DELETE ganda ke akun yang sama: yang kedua dijawab 404 "Akun ini sudah tidak ada ..." dan hanya satu baris `user_dihapus`.
  SQLite (tes otomatis) tidak punya kunci baris, jadi balapan sungguhan tidak ikut diuji di CI; tes otomatis menjaga bentuk kuerinya (satu SELECT, `FOR UPDATE`, pernyataan pertama transaksi)
  dan jalur penolakan 422.
- Admin biasa tidak bisa menghapus user dan tidak bisa menyunting akun admin/super-admin lain. **Sudah diputuskan pemilik (8 Desember 2026): admin biasa tidak boleh menyunting akun admin lain.** Rinciannya terhadap `main`:
  **Edit nama/email akun admin lain**: tombol Edit dulu tampil untuk admin biasa dan kini hilang. Alasannya keamanan: admin biasa yang bisa mengganti email admin lain dapat mengambil alih akunnya lewat Lupa Password;
  **hapus permanen** (**sudah diputuskan pemilik, 9 Desember 2026: admin biasa tidak bisa menghapus akun admin lain**; dijaga tes `admin biasa tidak bisa menghapus akun admin lain maupun super-admin` di `KelolaAdminTest`): tombolnya memang sudah tersembunyi untuk admin biasa, yang kini ditutup adalah jalur langsung (`DELETE /admin/user/{id}` dulu lolos policy untuk akun non-super-admin, kini 403). Bila admin biasa kelak harus boleh menghapus akun alumni/guest,
  ubah `UserPolicy::delete` dan tampilkan tombolnya di `UserController@index`;
  **Ubah Role**: tidak berubah (rutenya sudah khusus super-admin di `main`, tombolnya dulu tampil tetapi dijawab 403). Admin biasa tetap boleh menyunting akun alumni/guest.
- **Link undangan hanya hidup sampai password akun ditetapkan, lewat jalur apa pun** (link undangan itu sendiri, Lupa Password, ganti password di
  profil, link reset dari super-admin, tinker/command). Pencabutan dipasang di model `User` (event `updated`), jadi berlaku untuk semua jalur.
  Token undangan dan token Lupa Password atas email itu juga dicabut saat **email diganti**, akun **di-suspend**, atau akun **dihapus**.
  Konsekuensi: setelah akun yang belum aktivasi di-suspend lalu diaktifkan kembali, super-admin harus memakai **Kirim Ulang Undangan**.
- Form undangan menolak akun yang `password_set_at`-nya sudah terisi (balasan sama dengan token tidak valid), dan halaman link undangan yang
  sudah mati tidak menampilkan form. Ini lapis kedua untuk perubahan yang melewati event model.
- **Token hanya bisa dipakai sekali, juga bila dikirim bersamaan.** Dua request dengan token yang sama (link bocor ditekan pada detik yang sama dengan
  pemiliknya) dulu bisa sama-sama berhasil dan password terakhir menang. Sekarang pemakaian token berjalan dalam satu transaksi: baris akun dikunci,
  lalu token diambil lewat satu `DELETE` yang hasilnya diperiksa. Berlaku untuk link undangan dan link Lupa Password. Diuji dengan 6 request
  serentak ke MariaDB: tepat 1 yang berhasil.
- **Batasan yang diketahui:** `password_set_at` kosong berarti pemilik belum pernah memilih password sendiri. Akun yang mendaftar sendiri sudah
  diisi saat mendaftar. Akun alumni yang dibuat sistem dengan password acak, dan akun yang hanya pernah masuk lewat Google (tanpa password), tetap kosong:
  bila dinaikkan jadi admin mereka tampil **Belum aktivasi** dan bisa dibuatkan link undangan, itu disengaja karena memang belum punya password pilihan sendiri.
- **Catatan operasional:** mengubah password lewat SQL mentah / query builder (`UPDATE users SET password = ...`) TIDAK memicu event model. Bila
  terpaksa, isi juga `password_set_at` dan hapus barisnya: `DELETE FROM admin_invitation_tokens WHERE email = '...'` (juga `password_reset_tokens`).
- Akun ter-suspend dicek di setiap request web (middleware `EnsureUserIsActive` di grup `web`): berlaku untuk admin, alumni, login Google, dan "ingat saya". Token API (Sanctum) dicabut saat suspend.

### B.4 Rollback

Rollback kode aman. Kolom/tabel baru boleh dibiarkan. Jika harus kembali: `php artisan migrate:rollback --step=2` (hanya bila PR-C belum
dipasang). Ingat: setelah rollback, akun ter-suspend bisa login lagi; aktifkan kembali lewat database bila perlu
(`UPDATE users SET suspended_at = NULL`).

---

## PR-C: Reset password aman

PR ini ditumpuk di atas PR-B (memakai `password_set_at`, `isSuspended()`, dan pola link sekali tampil). Setelah PR-B merge, ganti base PR-C ke `main` sebelum merge.
**Tidak ada migrasi baru di PR-C.**

### C.0 Syarat sebelum live

1. **SMTP produksi sudah jalan** (lihat B.0). Reset password mandiri dan tombol "Kirim link reset" sama-sama bergantung pada email.
2. `php artisan config:clear && php artisan route:clear && php artisan view:clear && php artisan cache:clear`
   (route baru, berkas bahasa baru `lang/`, view email baru di `resources/views/vendor/mail`).
3. Pastikan `lang/id/*.php`, `lang/id.json`, dan `resources/views/vendor/mail/html/header.blade.php` ikut terunggah.
4. **Throttle memakai IP.** Bila situs di belakang proxy/Cloudflare, `TRUSTED_PROXIES` harus benar (lihat A.1). Kalau tidak, semua pengunjung dianggap satu IP dan jatah 5 percobaan/menit habis bersama.

### C.1 Yang berubah untuk pengguna

- **Lupa password:** respons selalu "Jika email terdaftar, link reset sudah kami kirim." (email terdaftar atau tidak, ter-suspend atau tidak). Pengiriman dilakukan setelah respons dikirim, jadi waktu respons juga tidak membocorkan. Maksimal 5 permintaan/menit/IP (`forgot-password` dan `reset-password` punya jatah terpisah); kelebihan dibalas 429.
- **Email dan halaman reset berbahasa Indonesia**, header email memakai logo Trilogika (`public/image/te-logo-1.png`). Pesan login (`auth.failed`, `auth.throttle`) dan validasi akun (wajib diisi, konfirmasi, min/max, aturan password) juga Indonesia. Terjemahan validasi bersifat sebagian; kunci lain tetap bahasa Inggris sampai ditambahkan di `lang/id/validation.php`.
- **Aturan password baru (daftar, reset lewat link, aktivasi undangan, ganti password di Profil, dan ganti password di Pengaturan alumni):** minimal 8 karakter, mengandung huruf dan angka, dan bukan password bocor/umum (`password`, `password123`, tiga password bawaan lama, `trilogika123`, dst. di `App\Support\LeakedDefaultPasswords`). Daftar itu juga menolak pola kata umum/nama lembaga + angka atau simbol di belakang, apa pun kapitalnya, mis. `Trilogika2026`, `Qwerty12345`, `P@ssw0rd!`; termasuk varian leetspeak (`P4ssword`, `Pa55word123`), nama peran (`Alumni2026`), pola papan ketik (`1q2w3e4r`) dan potongan lurus baris papan ketik sepanjang 5 huruf atau lebih (`Qwertyui1`), kata umum yang disambung (`Superpassword1`, `Ilovealumni1`, `Admin@Trilogika1`, `Welcome-to-Trilogika-1`; paling banyak empat kata, sedikitnya satu kata dasar), dan password yang hanya 1-2 huruf dengan deretan angka (`Aa123456`, `12345678a`); frasa panjang yang kebetulan memuat kata umum tetap diterima. Daftarnya dikurasi, bukan jaminan: minimal 8 karakter sengaja tidak dinaikkan (sesuai spesifikasi); bila ingin lebih ketat, naikkan `Password::min()` di `AppServiceProvider`. Semua form memakai satu sumber aturan (`Password::defaults()` di `AppServiceProvider`); form Pengaturan alumni dulu hanya `min:8` sehingga `password123` lolos, kini sama dengan form lain. Pengecekan lokal, tanpa layanan luar. **Password lama pengguna tidak diperiksa ulang**; aturan berlaku saat password dibuat/diganti. Password acak buatan sistem (undangan, akun alumni baru) tidak melewati aturan ini. Pesan penolakan password umum berbahasa Indonesia dan menyebut alasannya (terlalu umum, mudah ditebak) beserta arahannya (kunci `validation.password.leaked` di `lang/id/validation.php`); tampil di kelima form dan dikunci oleh `tests/Feature/Auth/PesanPasswordUmumTest.php`.
- **Tombol "Kirim Link Reset Password" (ikon kunci)** dan **"Salin Link Reset"** di daftar user: super-admin untuk semua akun, admin biasa hanya alumni/guest. Admin tidak membuat dan tidak melihat password. Akun ter-suspend atau belum aktivasi tidak ditawari (ada tombol Aktifkan / Kirim Ulang Undangan).
- **Reset alumni** (halaman Kode Referral) sekarang mengirim link ke email alumni; modal "Password Baru" dihapus.
- **Tidak ada layar admin yang menampilkan password sebagai teks.** Hasil penyapuan seluruh view dan controller; tiga tempat yang dulu menampilkan password kini diganti:
  - **Jadikan Alumni** (halaman Pendaftar Program dan Pendaftar Webinar): akun baru dibuat dengan password acak 40 karakter yang tidak pernah ditampilkan atau dikirim. Alumni langsung menerima **email undangan** (tombol "Atur Password", berlaku 24 jam) dan mengatur passwordnya sendiri. Modal "Alumni Berhasil Dibuat!" kini hanya berisi email dan status undangan. **Bila email gagal terkirim**, modal menampilkan **link atur password** (token kedaluwarsa, bukan password) beserta tombol "Copy Pesan Siap Kirim"; link hanya tampil sekali dan dihapus dari halaman saat modal ditutup. Respons JSON tidak lagi memuat kunci `password` (dulu password 8 karakter). Tercatat di log: `user_dibuat`, `undangan_dikirim` atau `undangan_gagal_dikirim` + `undangan_link_disalin`, tanpa URL/token.
  - **Buat Kode Referral dengan akun alumni baru**: pesan sukses dulu memuat "Email: ... | Password: ..." (tampil di toast dan banner). Kini akun baru diundang lewat email yang sama; bila email gagal, pesan menunjuk tombol "Salin Link Reset" di Daftar User.
  - **[Digantikan oleh PR LMS T-2..T-5, lihat `docs/CHECKLIST-DEPLOY-FINAL.md`: website tidak lagi membaca atau menampilkan password LMS sama sekali; blok kredensial, tombol *Copy Semua*, dan header `no-store` dihapus.]** **LMS Enrollment** (kredensial user LMS): password dibuat dan dikelola sistem LMS sehingga **tetap harus sampai ke peserta**, tetapi sekarang tampil **tersamar** (titik-titik, tombol mata untuk melihat, tombol Copy tetap berfungsi). Baris teks polos "Password: ..." dihapus. Kredensial hanya hidup di flash sesi untuk satu tampilan (muat ulang = hilang), halaman itu dikirim dengan `Cache-Control: no-store` supaya tidak muncul lagi lewat tombol kembali, dan kredensial tidak masuk log aplikasi maupun log aktivitas.
  - Penjaga regresi: `tests/Feature/Security/LayarPasswordTeksTest.php` memindai semua view dan controller (tidak boleh ada input teks bernama/ber-id password, teks "Password: {{ }}", respons JSON berisi `password`, atau pesan yang menempelkan password) dan `LayarPasswordBrowserTest.php` memeriksa tampilannya di Chromium.
  - Di luar layar web (sengaja tidak diubah): perintah konsol `users:audit-default-passwords --rotate` dan `UserSeeder` mencetak password acak **sekali** ke terminal operator server.
- **Reset password LMS**: **[digantikan oleh PR LMS T-2..T-5: LMS hanya mengirim email tautan atur password, tidak ada password yang tampil.]** Sebelumnya password tetap dibuat sistem LMS, tetapi tampil tersamar (lihat di atas) dan log dipastikan tidak memuat `credentials`.
- **Sesi lama putus** setelah password berubah (reset mandiri, reset lewat link, ganti password di profil, atau di pengaturan alumni): middleware `auth.session` dipasang di grup admin, alumni, dashboard, dan route login lainnya (verifikasi email, konfirmasi password, ganti password, logout). Tidak ada logout massal saat deploy: hash password di sesi baru disimpan pada request pertama setelah deploy. Yang terputus hanya sesi yang hash password-nya sudah tidak cocok dengan password akun. Hash password kini juga dicatat ke sesi pada saat login (`App\Listeners\CatatHashPasswordDiSesi`, event `Login`), jadi perangkat yang sudah login tetapi belum sempat membuka halaman terlindungi pun ikut terputus ketika pemilik mengganti password di perangkat lain; dulu perangkat seperti itu lolos karena hash yang dicatat pertama kali adalah hash password BARU. Pengecualian yang tersisa hanya sesi yang sudah login sebelum deploy dan belum membuka halaman apa pun sejak itu (hash-nya tercatat pada request pertama setelah deploy).
- **Pemilik akun yang sedang ganti password tidak ikut terlempar** (profil dan pengaturan alumni, lewat `App\Support\GantiPasswordAktif`): hash di sesi perangkat ini diperbarui eksplisit, `remember_token` dirotasi, dan cookie "Ingat saya" perangkat ini dibuat ulang dengan token + hash baru. Perangkat lain (sesi maupun cookie "Ingat saya" lama) putus. Sebelumnya admin yang mengganti password di profil langsung dilempar ke halaman login, karena `Auth::logoutOtherDevices()` mengubah hash password sekali lagi sedangkan hash di sesi ini tetap hash lama.

### C.2 Verifikasi setelah deploy

1. Dari halaman login, "Lupa password" dengan email Anda: email berbahasa Indonesia tiba (cek Inbox, bukan Spam), tombol membuka halaman berbahasa Indonesia, password baru dengan huruf dan angka diterima, `password123` ditolak.
2. Ulangi dengan email yang tidak terdaftar: pesan di layar harus **identik**, dan tidak ada email.
3. Tekan Kirim 6 kali berturut-turut dalam semenit: percobaan ke-6 mendapat halaman 429.
4. Login dua peramban dengan akun yang sama (satu kali dengan "Ingat saya" dicentang); ganti password di peramban A (Profil): peramban A **tidak** dilempar ke login (klik menu lain 2-3 kali), peramban B diminta login ulang pada klik berikutnya. Ulangi dengan akun alumni lewat menu Pengaturan alumni. Terakhir tutup peramban A lalu buka lagi (sesi habis, cookie "Ingat saya" tersisa): tetap masuk.
5. Super-admin: klik ikon kunci pada akun alumni uji, email link reset tiba; **tidak ada** layar yang menampilkan password.
6. Super-admin, halaman Pendaftar Program: klik **Jadikan Alumni** pada peserta uji (email Anda sendiri): modal hanya menampilkan email dan "Email undangan sudah dikirim" (**tanpa kolom password**), email "Undangan Akun Trilogika Edutama" tiba, tombol **Atur Password** membuka halaman set password, setelah itu alumni bisa login. Ulangi di halaman Pendaftar Webinar.
7. Matikan SMTP sementara (atau pakai email palsu di server uji) lalu **Jadikan Alumni** peserta lain: modal menampilkan peringatan "gagal terkirim" dan **link atur password**; tutup modal lalu buka lagi: link sudah hilang. Link itu bisa dibuka di peramban lain untuk mengatur password.
8. ~~Halaman **LMS Enrollment**: Enroll peserta uji (atau Reset Password): kotak password tampil **titik-titik**, ikon mata menampilkan/menyembunyikan, Copy menyalin password asli, dan **tidak ada** teks "Password: ..." di halaman. Muat ulang halaman: kredensial hilang. Tekan tombol kembali peramban setelah pindah halaman: kredensial tidak muncul lagi.~~ **Digantikan** oleh langkah 5 dan 6 bagian *LMS · T-2..T-5* di `docs/CHECKLIST-DEPLOY-FINAL.md`: halaman LMS Enrollment tidak lagi memuat kotak password, ikon mata, atau Copy yang menyalin password. Yang diperiksa kini: tidak ada password di halaman sama sekali, ada kartu alamat login (`/login`) dengan tombol Copy, dan tombol *Copy Pesan untuk Peserta* pada peserta yang sudah *Enrolled* menyalin teks tanpa password.
9. Buat Kode Referral dengan "Buat Akun Affiliate Baru": pesan sukses tidak memuat password; alumni menerima email undangan.
10. `/admin/activity-log`: baris `reset_password_dikirim` (pelaku = admin, objek = akun target) dan `password_direset` (pelaku = pemilik akun) muncul, begitu pula `user_dibuat` dan `undangan_dikirim` untuk alumni baru, tanpa token, URL, atau password pada detail.

### C.3 Rollback

Rollback kode aman (tanpa migrasi). Efek samping: pesan dan email kembali ke bahasa Inggris, dan aturan password kembali ke bawaan Laravel.
