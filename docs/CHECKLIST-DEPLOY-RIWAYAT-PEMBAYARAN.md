# Checklist deploy: Riwayat Pembayaran (DP, pelunasan, refund, rekonsiliasi)

Instruksi sumber: `docs/TUGAS-DEVELOPER-RIWAYAT-PEMBAYARAN.md`. Satu PR (cabang `claude/riwayat-pembayaran`, ditumpuk di PR #50 "jejak audit
dan sinkron Midtrans sebelum Tandai batal massal"; **gabungkan #50 lebih dulu**).
Server: cPanel, MySQL, `QUEUE_CONNECTION=sync`, cron `schedule:run` aktif.

---

## 0. Ringkasan: apa yang berubah

| Area | Sebelum | Sesudah |
|---|---|---|
| Data pembayaran | Satu angka `pesan_programs.harga` + `paid_at` per pesanan | Tabel baru `pembayaran_pesanan`: satu baris per pembayaran (DP, pelunasan, penuh, refund), baris tidak pernah dihapus (salah input di-void) |
| Ringkasan di pesanan | tidak ada | Kolom `total_tagihan`, `total_dibayar`, `lunas_at` (cache, hanya ditulis `PembayaranService`) |
| Omzet dashboard | `SUM(harga)` pesanan lunas menurut `paid_at` | **Basis kas**: jumlah pembayaran yang berlaku menurut tanggal uang diterima (`dibayar_at`); refund mengurangi di bulan refund |
| Estimasi sisa DP | Perkiraan (harga program - diskon - DP) | Kartu **Piutang DP**: `total_tagihan - total_dibayar` nyata |
| Tombol status admin | Hanya mengganti status | Paid DP / Paid Full / Canceled mencatat pembayaran (nominal, tanggal, metode, kwitansi, bukti) |
| Super-admin | - | Void pembayaran, catat refund, "anggap lunas", halaman **Pembayaran > Perlu Rekonsiliasi** (Konfirmasi, Ubah tanggal/nominal, **Bukan pelunasan (harga program naik)**) |
| Ekspor Excel | Satu sheet | Dua sheet: **Pendaftar** (kolom lama tidak bergeser, 4 kolom baru di ujung) dan **Pembayaran** |
| Log Aktivitas | - | 11 event pembayaran berlabel Indonesia, bisa difilter |

Yang **tidak** berubah: pengecekan nominal Midtrans di `markPaid` (`harga + admin_fee` vs `gross_amount`), arti kolom `harga`,
nilai `status` dan `paid_at`, Enrollment LMS, cashback, Meta Pixel, dan kuota kode promo (tetap dihitung sekali saat lunas).

---

## 1. Prasyarat

- **Backup database** (cPanel → phpMyAdmin → Export, atau backup penuh) sebelum langkah apa pun. Backfill menulis ke tabel pesanan.
- Akun database aplikasi (yang dipakai `.env`) punya hak `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES` (kunci asing
  ke `pesan_programs` dan `users`).
- Tabel `pesan_programs` dan `users` berengine **InnoDB** dengan `id` bertipe `bigint unsigned` (bawaan migrasi aplikasi). Bila `migrate`
  berhenti dengan error 1215 "Cannot add foreign key constraint", periksa `SHOW CREATE TABLE pesan_programs` dan laporkan; jangan
  memaksa membuat tabel tanpa kunci asing.
- `storage/app/bukti-bayar` harus **bisa ditulis** oleh PHP. Folder dibuat otomatis saat bukti pertama diunggah (`bukti-bayar/Y/m/`),
  jadi cukup pastikan `storage/app` bisa ditulis (izin 775 atau setara di cPanel). Folder itu **privat**: bukan di `public/`, tidak
  punya URL, dan hanya bisa diunduh admin lewat halaman detail pesanan.
- Tidak ada paket Composer baru, tidak ada perubahan `.env` atau `config/`, tidak ada jadwal cron baru.
- Siapkan pembanding omzet: rekap keuangan internal bulan berjalan dan bulan lalu (dipakai di langkah 9).

---

## 2. URUTAN WAJIB: `migrate` SEBELUM kode baru aktif, `backfill` SESUDAH kode aktif

Dua migrasi **aditif** (tidak mengubah atau menghapus kolom lama), jadi aman dijalankan lebih dulu untuk kode lama:

- `2026_12_09_100000_add_tagihan_columns_to_pesan_programs_table.php`: kolom `total_tagihan` (NULL), `total_dibayar` (0), `lunas_at` (NULL).
- `2026_12_09_100100_create_pembayaran_pesanan_table.php`: tabel `pembayaran_pesanan`.

Keduanya idempoten (melewati kolom/tabel yang sudah ada, mis. bila pernah dibuat manual lewat phpMyAdmin), tidak memakai `->change()`
maupun `doctrine/dbal`, dan nama indeks di bawah 64 karakter.

1. **Backup** (bagian 1).
2. Unggah berkas kedua migrasi saja ke `database/migrations/` (bila kode belum di-`git pull`), lalu:
   `php artisan migrate:status`: yang **Pending** hanya kedua migrasi itu. Lanjut `php artisan migrate --pretend` dan periksa SQL-nya.
3. `php artisan migrate --force`. Hasil benar: dua baris `DONE`. Bila berhenti di tengah, kedua migrasi aman diulang
   (`php artisan migrate --force` lagi); jangan menghapus tabel atau kolom manual.
4. **Verifikasi pasca-migrasi** (phpMyAdmin tab SQL):

   ```sql
   SELECT column_name, column_type, is_nullable, column_default
   FROM information_schema.columns
   WHERE table_schema = DATABASE() AND table_name = 'pesan_programs'
     AND column_name IN ('total_tagihan', 'total_dibayar', 'lunas_at');
   ```

   Harus tiga baris: `total_tagihan bigint unsigned NULL`, `total_dibayar bigint unsigned NOT NULL default 0`, `lunas_at datetime NULL`.

   ```sql
   SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS kolom
   FROM information_schema.statistics
   WHERE table_schema = DATABASE() AND table_name = 'pembayaran_pesanan'
   GROUP BY index_name ORDER BY index_name;
   ```

   Harus enam baris: `PRIMARY` (id), `pembayaran_pesanan_midtrans_order_id_unique` (midtrans_order_id),
   `pembayaran_pesanan_pesanan_batal_index` (pesan_program_id,dibatalkan_at), `pembayaran_pesanan_bayar_batal_index`
   (dibayar_at,dibatalkan_at), `pembayaran_pesanan_jenis_index` (jenis), plus indeks kunci asing
   `pembayaran_pesanan_dicatat_oleh_foreign` dan `pembayaran_pesanan_dibatalkan_oleh_foreign`. Kunci asing `pesan_program_id` memakai
   indeks gabungan `pembayaran_pesanan_pesanan_batal_index`, dan aturannya `RESTRICT` (pesanan yang punya pembayaran tidak bisa dihapus
   permanen; soft delete tetap jalan). Kunci asing ke `users` berlaku `SET NULL`.
5. Pasang kode baru (`git pull`; bila berkas migrasi tadi diunggah manual, hapus dulu keduanya agar `git pull` tidak menolak, sama seperti
   langkah A.0 di `docs/CHECKLIST-DEPLOY-ADMIN-LOG-RESET-PASSWORD.md`). Tanpa `composer install` baru, tetapi `composer dump-autoload -o`
   tidak merugikan. Lalu **tanpa jeda**:

   ```bash
   php artisan config:clear && php artisan route:clear && php artisan view:clear && php artisan cache:clear
   ```

   (`route:clear` wajib: ada route baru. `cache:clear` hanya merapikan: kunci cache dashboard sudah berganti ke `dashboard:v3:`, jadi angka
   lama tidak terpakai, dan cache dashboard dilupakan otomatis setiap kali pembayaran ditulis.)
6. **Jendela antara kode aktif dan backfill selesai** (usahakan singkat; lihat 3 untuk apa yang terjadi):
   - Pesanan baru langsung menyimpan `total_tagihan` dan pembayarannya tercatat di riwayat.
   - Pesanan lama (total_tagihan NULL) yang **disentuh** webhook Midtrans, sinkron `payments:sync-pending`, atau tombol admin dimigrasikan
     otomatis dengan aturan yang sama persis dengan backfill (jejak log `pembayaran_backfill`, pemicu `sentuhan_pertama`); hasilnya identik.
   - Pesanan lama yang belum tersentuh **belum masuk omzet** dan dashboard menampilkan peringatan merah "N pesanan lunas belum punya
     catatan pembayaran ... tidak terhitung di omzet"; kartu Piutang DP menampilkan "N pesanan lama belum dimigrasi ... angkanya perkiraan".
     Beri tahu tim keuangan agar tidak memakai omzet dashboard sampai langkah 8 selesai.
7. `php artisan pembayaran:backfill --dry-run` (**tidak menulis apa pun**; lihat bagian 4 untuk membaca hasilnya). **Kirim seluruh keluarannya
   ke CEO dan tunggu persetujuan sebelum langkah 8.** Bila keluarannya memuat blok **PERINGATAN: Lunas penuh, dulunya DP**, **nilai dulu tiap
   barisnya terhadap riwayat kenaikan harga program (bagian 4 butir 2 dan bagian 3)**: sebagian bisa jadi bukan pelunasan sama sekali. Catat
   dua angka dari keluaran itu: **Perlu rekonsiliasi (N)** (menjadi antrean halaman rekonsiliasi, bagian 6) dan **Status tidak cocok (N)**. Status pesanan yang tidak cocok **tidak diperbaiki otomatis oleh backfill**: tiap
   pesanan di daftar itu perlu keputusan dan, bila memang lunas, **Koreksi** manual oleh super-admin (bagian 4 butir 4 dan bagian 11 butir 4).
8. `php artisan pembayaran:backfill` (sungguhan). Aman diulang: hanya pesanan ber-`total_tagihan` NULL yang diproses dan pesanan yang
   sudah punya baris tidak dibuatkan baris lagi. Keluaran akhir harus sama dengan dry-run. Bila ada baris `gagal` (kode keluar bukan 0),
   jalankan ulang; yang sudah selesai dilewati.
9. `php artisan cache:clear`, lalu cek bagian 5.
10. Pastikan `storage/app` bisa ditulis (catat satu pembayaran uji dengan bukti, lihat 5).

Bila memungkinkan, jalankan langkah 5-8 dalam mode pemeliharaan (`php artisan down` ... `php artisan up`) supaya webhook dan pengunjung
mendapat 503, bukan melihat angka setengah jadi. Setelah deploy, buka dashboard Midtrans dan pastikan tidak ada notifikasi yang tertunda atau
gagal terkirim selama jendela deploy.

---

## 3. Dampak ke omzet historis (jelaskan ke CEO sebelum backfill)

- Omzet masa lalu dari backfill **sama dengan sekarang**: pesanan lunas penuh dan DP dicatat pada `paid_at`-nya dengan nominal `harga`.
- **Satu pengecualian disengaja, dan INILAH yang harus dinilai:** pesanan yang dulu DP lalu statusnya diubah admin menjadi Full (`paid_full`
  tetapi `harga` < harga program - diskon). Dulu pelunasannya tidak pernah tercatat; sekarang dibuat baris `pelunasan` bernilai selisih,
  **bertanggal `updated_at`** dan bertanda `perlu_rekonsiliasi`. Omzet **bertambah** sebesar selisih itu pada tanggal tersebut. Tanggalnya bisa
  dibetulkan admin di halaman rekonsiliasi (bagian 6), dan omzet ikut berpindah bulan.
- **Kategori itu bisa PALSU.** Aturannya hanya membandingkan harga pesanan dengan harga program **saat backfill**. Bila harga program **naik**
  sesudah sebuah pesanan lunas, pesanan itu ikut terbaca "dulu DP" padahal tidak pernah ada pelunasan, dan omzet historis bertambah palsu
  sebesar selisih kenaikan harga. Keluaran dry-run mencetak peringatan dan daftar bahan penilaian (bagian 4 butir 2). Jalan keluar bagi yang
  palsu: aksi **Bukan pelunasan (harga program naik)** di halaman rekonsiliasi (bagian 6). Jangan memakai "void lalu Anggap lunas" untuk
  kasus ini: itu mengubah kenaikan harga menjadi potongan harga palsu, menetapkan tanggal lunas hari ini, dan pesanan sempat berstatus `paid_dp`.
- Program yang hilang atau harganya kosong: baris dibuat dari `harga` dan ikut bertanda `perlu_rekonsiliasi`.
- Pesanan batal dan yang belum bayar tidak dibuatkan baris.
- Pesanan gratis (`payment_type = free`): `total_tagihan` 0, tanpa baris, tidak masuk omzet (seperti sebelumnya).
- Status dan `paid_at` **tidak pernah diubah** oleh backfill. Pesanan yang statusnya berbeda dari hitungan pembayaran hanya dilaporkan
  di bagian "Status tidak cocok" keluaran command.

---

## 4. Membaca keluaran `pembayaran:backfill --dry-run`

1. **Ringkasan per kategori** (selalu tujuh baris, kategori kosong bernilai 0): Gratis; Belum lunas / batal; Lunas penuh; DP (paid_dp);
   Lunas penuh yang dulunya DP (2 baris); Lunas dengan program hilang / harga program kosong; Lunas tanpa nominal. Kolom: jumlah pesanan,
   total tagihan, total nominal baris, jumlah baris yang akan dibuat. Baris TOTAL = jumlah semua pesanan ber-`total_tagihan` NULL
   (termasuk pesanan yang sudah dihapus lunak).
2. **PERINGATAN: Lunas penuh, dulunya DP (N pesanan) BISA PALSU** (hanya tercetak bila N > 0; dry-run dan run sungguhan sama). Tabelnya
   adalah bahan penilaian untuk CEO: per pesanan **Harga pesanan**, **Diskon**, **Harga program sekarang**, **Selisih (pelunasan fiktif)**
   (= nominal baris `pelunasan` yang akan dibuat), tanggal lunas (`paid_at`), dan tanggal terakhir diubah (`updated_at`). Cara menilai:
   - Cari riwayat harga program (brosur, invoice, pengumuman kenaikan harga). Bila **harga program pada tanggal lunas pesanan sama dengan
     Harga pesanan** (atau Harga pesanan + diskon), pesanan itu **lunas sejak awal** dan selisihnya adalah **kenaikan harga**: itu bukan pelunasan.
   - Bila harga program pada tanggal lunas **lebih tinggi** dari Harga pesanan dan peserta memang membayar dua kali (DP lalu pelunasan, mis. ada
     kwitansi kedua), itu DP yang dilunasi: biarkan, lalu tanggalnya dikonfirmasi atau dikoreksi di rekonsiliasi.
   - Ragu: biarkan dulu, backfill tetap aman dijalankan; bagian 6 menyediakan jalan keluar untuk kedua kemungkinan sesudahnya.
   Catat Order ID yang **bukan pelunasan**: sesudah backfill sungguhan, setiap pesanan itu diselesaikan dengan aksi **Bukan pelunasan (harga
   program naik)** (bagian 6). Total omzet palsu yang dipertaruhkan tercetak di peringatan.
3. **Perlu rekonsiliasi (N pesanan)**: daftar ID, Order ID, Nama. Tiap pesanan menghasilkan satu baris bertanda, jadi N inilah
   yang nanti tampil di halaman Perlu Rekonsiliasi.
4. **Status tidak cocok (N pesanan; status TIDAK diubah)**: pesanan lunas yang statusnya berbeda dari hitungan pembayaran (mis. `paid_dp`
   padahal DP sama dengan tagihan). Tinjau manual; backfill tidak menyentuh status. Pesanan di daftar ini **tetap dibiarkan** walau tersentuh
   hitung ulang yang tidak membawa uang baru (sentuhan pertama sebelum backfill maupun sesudahnya): status dan `paid_at`-nya (termasuk yang
   kosong, dan penulisan lama `dp`/`full`) tidak berubah, hanya `total_dibayar` dan `lunas_at` yang diisi, sama seperti backfill. Status baru
   mengikuti uang begitu ada pembayaran nyata di atasnya (catat, koreksi, refund, void, Midtrans). Untuk pesanan `paid_dp` yang tagihannya
   sama dengan DP, sisanya 0 sehingga **tombol "Anggap lunas" dan pencatatan pelunasan tidak berlaku** (ditolak: tidak ada sisa). Bila
   sudah dipastikan memang lunas, super-admin memakai **Koreksi** pada baris migrasinya (nominal sama, alasan wajib): itu tindakan
   eksplisit, jadi statusnya ikut menjadi `paid_full`, dan `paid_at` serta `lunas_at` mengikuti **tanggal koreksi** (pesanan itu pindah
   ke bulan tanggal koreksi di hitungan "Lunas"; isi tanggal koreksi dengan tanggal uang sebenarnya diterima).
5. Baris "Pesanan yang sudah punya total_tagihan ... (dilewati)": pesanan baru atau yang sudah dimigrasikan otomatis.
6. Run sungguhan yang tidak memproses satu pesanan pun (mis. run kedua) **tidak menulis event ringkasan** ke Log Aktivitas; hanya keluarannya.

Bandingkan **Total nominal baris** kategori Lunas/DP dengan perkiraan Anda sendiri sebelum mengirimnya ke CEO.

---

## 5. Verifikasi setelah deploy dan backfill

1. **Omzet.** Dashboard (super-admin): "Omzet bulan ini" dan "bulan lalu" dibandingkan dengan rekap keuangan internal. Selisih yang
   wajar: pelunasan "DP lalu Full" yang kini terhitung (bagian 3). Peringatan merah "belum punya catatan pembayaran" harus hilang.
2. **Piutang DP.** Kartu Piutang DP: jumlah pesanan harus sama dengan jumlah pesanan `paid_dp` yang masih punya sisa, tanpa pesanan batal
   atau terhapus. Tautan "Lihat daftar pendaftar" pada kartu membuka daftar pendaftar terfilter "Ada sisa tagihan" dengan jumlah yang sama.
3. **Perlu Rekonsiliasi.** Login super-admin: menu **Pembayaran > Perlu Rekonsiliasi** tampil dengan angka badge; jumlahnya sama dengan
   hasil dry-run. Admin biasa **tidak** melihat menu itu dan `/admin/pembayaran/rekonsiliasi` menjawab 403.
4. **Daftar pendaftar.** Kolom **Dibayar / Tagihan** terisi, badge "Sisa Rp X" pada `paid_dp`, filter "Ada sisa tagihan" bekerja.
5. **Detail pesanan.** Panel **Pembayaran** memuat riwayat hasil backfill dengan sumber "Migrasi data lama".
6. **Ekspor.** Klik Export di daftar PBK: berkas memuat sheet **Pendaftar** (kolom lama tetap di huruf kolomnya; kolom Total Tagihan,
   Total Dibayar, Sisa Tagihan, Tanggal Lunas Penuh di ujung kanan) dan sheet **Pembayaran**. Jumlah kolom **Nilai Omzet** di sheet
   Pembayaran untuk satu bulan harus sama dengan kartu omzet bulan itu.
7. **Alur Midtrans.** Bayar satu pesanan uji (sandbox atau nominal kecil): satu baris sumber **Midtrans** muncul, status `paid_dp` atau
   `paid_full` sama seperti biasa, Enrollment LMS dan Meta Pixel tetap jalan. Kirim ulang webhook yang sama: tetap satu baris.
8. **Alur manual.** Pada satu pesanan uji, tombol Paid DP lalu Paid Full: form pelunasan terisi default **sisa tagihan**, hasilnya baris
   `pelunasan`, status `paid_full`, `lunas_at` terisi, `paid_at` tidak berubah. Unggah satu bukti (JPG/PNG/PDF maks 2 MB) dan unduh kembali.
9. **Log Aktivitas.** Filter event: `Backfill riwayat pembayaran` (satu baris ringkasan hasil command) dan `Pembayaran dicatat` tampil;
   isinya tanpa nama, email, atau no. HP peserta.
10. **Halaman bayar peserta** pesanan `paid_dp`: "DP Rp X sudah diterima. Sisa pelunasan Rp Y."

---

## 6. Halaman rekonsiliasi: cara pakai (super-admin)

Menu **Pembayaran > Perlu Rekonsiliasi** menampilkan baris hasil backfill yang tanggal atau nominalnya tidak pasti, beserta catatan alasannya,
terurut dari tanggal bayar terlama (25 per halaman). Tiap pembayaran tampil sebagai satu **kartu**: nama peserta, program, dan Order ID
ringkas (8 karakter pertama; ID lengkap muncul saat kursor diarahkan dan terbuka lewat tautan ke detail pesanan) di atas, lalu jenis,
nominal, tanggal bayar, catatan, dan tombol aksi. Formulir aksi terbuka selebar kartu di bawah barisnya. Per baris:

- **Konfirmasi**: tanggal dan nominal sudah benar; baris ditandai selesai, tidak ada angka yang berubah.
- **Ubah tanggal/nominal**: isi nominal, tanggal bayar, dan **alasan (wajib)**. Total dibayar dan status pesanan dihitung ulang, omzet
  berpindah ke tanggal baru. Pembayaran Midtrans dan baris yang sudah di-void tidak bisa dikoreksi.
- **Bukan pelunasan (harga program naik)** (hanya pada baris **pelunasan** hasil backfill; di bawah nama pesanan tampil harga pesanan dan harga
  program sekarang sebagai bahan menilai): pakai bila pesanan itu **sudah lunas sejak awal** dan yang berubah hanya harga program. Isi
  **alasan (wajib)**, lalu **Buang pelunasan ini**. Efeknya, dalam satu transaksi:
  - baris pelunasan palsu di-**void** (tetap ada di riwayat dengan alasannya) dan tidak lagi menunggu rekonsiliasi;
  - **Total tagihan turun menjadi uang yang benar-benar diterima** (pembayaran masuk lain yang berlaku; refund yang sudah dicatat tidak
    dihapus, jadi tetap terlihat sebagai sisa seperti refund pada pesanan lunas lainnya);
  - **potongan harga (`discount_amount`) tidak berubah** (kenaikan harga bukan diskon). Status diturunkan **sekali** dari angka akhir, tanpa
    pernah singgah di `paid_dp` lebih dulu: pesanan tanpa refund tetap `paid_full`, tetapi **bila sudah ada refund sebagian, status menjadi
    `paid_dp`** (total dibayar = uang masuk dikurangi refund, sehingga masih di bawah tagihan baru) dan sisanya tampil sebagai Piutang DP
    (lihat catatan desain di bawah). Tanggal bayar pertama (`paid_at`) tidak berubah; `lunas_at` = tanggal bayar pembayaran yang tersisa;
  - baris yang tersisa dan berjenis DP kini berjenis **Pembayaran Penuh** (uang itu memang pembayaran seluruh tagihan);
  - omzet historis kembali ke nilai sebelum backfill dan cache dashboard dilupakan.
  Aksi ditolak (dengan pesan) bila:
  - baris bukan pelunasan hasil backfill, sudah dikonfirmasi, atau sudah di-void;
  - tidak ada pembayaran lain yang berlaku, atau pembayaran lain itu sudah memenuhi tagihan (bukan pelunasan fiktif: gunakan **Batalkan
    pembayaran** biasa);
  - **refund yang sudah tercatat melebihi uang yang akan tersisa** bila pelunasan ini dibuang, sehingga total dibayar akan negatif. Pesannya:
    "Pelunasan ini belum bisa dibuang karena refund yang sudah tercatat melebihi uang yang akan tersisa ... Periksa dulu baris refund dan
    pembayaran yang dibatalkan (void) di halaman pesanan, batalkan refund yang keliru, lalu ulangi aksi ini." Langkahnya: buka halaman
    pesanan (tautan Order ID di kartu), periksa baris refund dan void di panel Pembayaran, batalkan refund yang keliru (super-admin), lalu
    ulangi **Bukan pelunasan**. Refund yang pas sebesar uang yang tersisa (buku bersih nol) masih diterima.

  Admin biasa mendapat 403.

  **Catatan desain:** pesanan yang lunas sejak awal lalu di-refund sebagian tetap tampil sebagai **Piutang DP** sesudah **Bukan pelunasan**
  (tagihan baru = uang yang diterima, refund tetap mengurangi total dibayar, jadi selisihnya muncul sebagai sisa). Ini sama dengan perilaku
  refund sebagian pada pesanan lunas mana pun dan sudah menjadi keputusan kebijakan yang tercatat (bagian 11 butir 3). Bila refund itu
  sebenarnya potongan harga, tutup sisanya dengan **Anggap lunas** sesudah aksi ini.

Semua aksi tercatat di Log Aktivitas (`Rekonsiliasi dikonfirmasi`, `Pembayaran dikoreksi`, `Pelunasan keliru dibuang (harga program naik)`,
lengkap dengan nilai sebelum dan sesudah). **Void biasa** (Batalkan pembayaran) kini juga mengosongkan flag rekonsiliasi pada baris yang
di-void. Bila
daftar kosong, halaman menampilkan **"Tidak ada pembayaran yang perlu direkonsiliasi. Backfill tuntas."** (tanda backfill selesai).
Baris yang sudah di-void tidak ikut daftar maupun badge menu.

---

## 7. Perubahan perilaku yang perlu diketahui tim

- **Omzet = uang yang diterima, bukan status pesanan.** Pembayaran yang berlaku tetap terhitung walaupun pesanannya kemudian di-Canceled;
  uang baru keluar dari omzet bila super-admin mencatat **refund** (mengurangi di bulan refund) atau **void** (membatalkan baris). Dashboard
  menampilkan peringatan "pesanan batal yang masih menerima uang" sebagai pengingat. Pesanan batal **lama** tidak dibuatkan baris saat
  backfill, jadi omzet historis tidak berubah karena hal ini.
- **"Lunas" (jumlah pesanan) tetap menurut status** dan `paid_at` (pembayaran pertama). Omzet menurut `dibayar_at`. Pesanan yang DP-nya
  November dan pelunasannya Desember dihitung "Lunas" di November tetapi omzetnya terbagi: DP di November, pelunasan di Desember.
- **Rata-rata nilai transaksi** kini omzet dibagi jumlah pembayaran masuk (bukan jumlah pesanan lunas).
- **Program favorit** (super-admin) memakai omzet dari pembayaran per program.
- Nominal pembayaran manual **boleh diubah** admin (diskon kesepakatan); sisa tetap tercatat dan status tetap `paid_dp` sampai lunas. Nominal
  yang melebihi sisa ditolak. Menutup sisa sebagai potongan ("Anggap lunas") hanya super-admin dengan alasan.
- Pesanan yang sudah punya pembayaran **tidak bisa dihapus permanen**; soft delete super-admin tetap bisa dan pembayarannya tetap terhitung.
  **Menghapus tidak mengeluarkan uang dari omzet** (omzet basis kas tidak memandang status maupun penghapusan pesanan), dan sesudah dihapus
  refund tidak bisa dicatat lagi (pembayaran pada pesanan terhapus ditolak). Karena itu tombol hapus di daftar pesanan yang sudah menerima
  uang menampilkan peringatan di dialog konfirmasi (juga lewat pesan sesudah hapus): **catat refund dulu, baru hapus**. Pesanan terhapus yang
  masih berduit tidak punya kartu peringatan di dasbor (hanya yang Canceled); bila CEO menginginkan omzet tidak menghitung pesanan terhapus,
  itu keputusan kebijakan terpisah, bukan bagian dari fitur ini.
- Refund sebagian pada pesanan lunas menurunkan `total_dibayar` di bawah tagihan, sehingga status turun ke `paid_dp` dan pesanan masuk
  Piutang DP. Itu perilaku yang disengaja (status diturunkan dari pembayaran), tetapi **sisa itu bukan piutang sungguhan bila refund-nya
  potongan harga** (peserta tidak berutang lagi). Karena itu form refund pada pesanan lunas menampilkan peringatan, pesan sesudah refund
  menyebut sisa yang muncul, dan jalan keluarnya adalah **Anggap lunas** (super-admin, alasan wajib): sisa dijadikan potongan, total tagihan
  turun, status kembali `paid_full`. Lakukan sesudah refund-nya; pelaku keduanya sama-sama super-admin.
- Refund **penuh** mengembalikan pesanan ke `process_*` (menunggu pembayaran), bukan `canceled`. Bila pendaftaran dibatalkan, tandai pesanan
  Canceled (pembayaran dan refund tetap tercatat).
- **Ekspor:** semua kolom lama tetap di posisinya; angka 0 kini tertulis sebagai 0 (bukan sel kosong). Sel teks yang berawalan
  `=`, `+`, `-`, `@` (mis. nama dari formulir publik) diberi apostrof di depan supaya tidak dibaca Excel sebagai rumus; apostrof itu tampak di sel.
  Sheet Pembayaran difilter menurut **tanggal uang diterima**, bukan tanggal pesanan dibuat.
- **Log Aktivitas:** selain kunci event lama, dropdown dan kolom Event kini menampilkan label Indonesia untuk event pembayaran.
- **Uang Midtrans yang tidak bisa dibukukan otomatis kini dilaporkan, tidak hilang diam-diam** (bagian 9): bila settlement datang untuk pesanan
  yang sudah dilunasi lewat jalur lain, sudah Canceled, pembayarannya sudah di-void, atau sudah di-refund penuh, hasilnya `needs_review` dan
  muncul event **Uang Midtrans perlu ditinjau** di Log Aktivitas.
- **Pembayaran manual kembar ditolak.** Pembayaran dengan pesanan, jenis, nominal, metode, dan tanggal yang sama persis dengan baris yang baru
  dicatat dalam 15 detik terakhir dianggap klik ganda dan ditolak ("baru saja dicatat"). Dua cicilan sungguhan yang identik cukup dicatat
  dengan selang lebih dari 15 detik.
- **Tanggal bayar paling awal 1 Januari 2000** (tahun yang salah ketik seperti 0026 sebelumnya membuat halaman error di MySQL).

---

## 8. Rollback

- Kedua migrasi aditif: kode **lama** mengabaikan kolom dan tabel baru, jadi mengembalikan kode ke versi sebelumnya aman dan tidak perlu
  `migrate:rollback`. `status`, `paid_at`, dan `harga` tidak pernah berubah arti.
- **JANGAN `migrate:rollback` (atau `DROP TABLE pembayaran_pesanan`) setelah ada pembayaran baru yang dicatat lewat fitur ini.**
  Pembayaran manual, pelunasan, dan refund hanya tersimpan di tabel itu; menjatuhkannya menghilangkan riwayat uang yang tidak ada di tempat
  lain. Bila rollback skema benar-benar perlu, **backup dulu** dan ekspor sheet Pembayaran untuk rentang yang diperlukan.
- Sesudah rollback kode, omzet dashboard kembali memakai `harga` + `paid_at`; pesanan yang dilunasi bertahap selama fitur ini aktif akan tampil
  sebagai satu angka `harga` (nominal DP) di dashboard lama. Itu alasan rollback kode sebaiknya cepat atau dihindari bila sudah ada pelunasan.
- Backfill tidak punya perintah "urung". Pemulihan data lewat backup yang dibuat di bagian 1.

---

## 9. Uang Midtrans yang tidak bisa dibukukan otomatis

Webhook dan sinkron Midtrans membukukan uang hanya ke pesanan yang **masih menunggu bayar**. Bila settlement datang untuk pesanan yang tidak
lagi menunggu bayar, hasilnya `needs_review`: **tidak ada baris pembayaran dibuat dan status tidak berubah** (sengaja, supaya total dibayar
tidak melebihi tagihan diam-diam), dan kejadiannya dicatat sebagai event **Uang Midtrans perlu ditinjau** di Log Aktivitas (satu catatan per
pesanan per sebab per 24 jam, plus peringatan di log aplikasi). Pesanan yang uangnya pernah masuk dari Midtrans juga tampil di kartu "Perlu
dicek" dashboard (bukan kandidat "Tandai batal massal"). **Periksa Log Aktivitas dengan filter event itu tiap minggu**, dan setiap kali saldo
Midtrans tidak cocok dengan omzet.

| Sebab (di rincian log) | Artinya | Tindakan |
|---|---|---|
| `sudah_lunas_tanpa_catatan_midtrans` | Pesanan sudah dilunasi lewat jalur lain (mis. admin mencatat tunai atau transfer), lalu peserta ternyata membayar lewat Midtrans juga: uang masuk ganda. | Kembalikan kelebihannya lewat dashboard Midtrans. Pesanan tetap lunas oleh pembayaran manual. |
| `pesanan_tidak_menunggu_bayar` | Pesanan sudah Canceled (atau bukan menunggu bayar) tetapi uang masuk. | Kembalikan lewat dashboard Midtrans. **Belum ada aksi "buka kembali" untuk pesanan Canceled** (kebijakan belum diputuskan); bila pendaftaran tetap dikehendaki, daftarkan ulang peserta dan catat pembayaran manual dengan catatan yang menyebut Order ID lama. |
| `pembayaran_midtrans_di_void` | Pembayaran Midtrans pesanan ini pernah di-void super-admin, tetapi Midtrans masih mengabarkan settlement. | Cocokkan dengan dashboard Midtrans. Pembayaran yang di-void tidak dihidupkan lagi; bila uangnya ternyata tidak dikembalikan, catat pembayaran manual baru dengan catatan yang menyebut Order ID Midtrans. |
| `seluruh_pembayaran_dikembalikan` | Pembayaran Midtrans pesanan ini sudah di-refund penuh (status kembali menunggu bayar), lalu sinkron melihat settlement lama. | Bila pendaftaran dibatalkan, tandai pesanan **Canceled**. Pesanan ini tidak lagi ditanyakan ke Midtrans oleh cron `payments:sync-pending`. |

Pesanan **lama** (sebelum fitur ini) tidak dituduh: baris migrasi dianggap mewakili pembayaran lama, dan pesanan yang belum di-backfill dibiarkan
apa adanya.

**Batas yang diketahui (tidak diperbaiki; tidak terjangkau lewat aplikasi):** pesanan `process_dp` lama yang baris programnya benar-benar tidak ada
di database menjadi `paid_full` (bukan `paid_dp`) begitu settlement DP-nya datang, karena tanpa harga program tagihan dianggap sama dengan DP
(kategori "program hilang"). Program memakai soft delete dan tidak ada penghapusan permanen program lewat aplikasi, jadi kasus ini hanya bisa muncul
dari penghapusan langsung di database. Bila ditemui, laporkan ke developer: pesanan itu perlu ditangani manual karena tagihan sebenarnya tidak dapat dihitung dari data.

---

## 10. Yang sudah diuji dan yang belum

**Sudah diuji** (MariaDB 10.11.14 untuk berkas tes pembayaran dan tes yang tersentuh, ditambah SQLite untuk suite penuh): omzet menurut
`dibayar_at` (DP November + pelunasan Desember, void, refund), Piutang DP, ekspor dibaca kembali dari berkas `.xlsx` sungguhan, halaman
rekonsiliasi (hak akses, daftar, paginasi tanpa N+1, konfirmasi, koreksi, log, dampak ke omzet, pesan daftar kosong), label dan filter event
log, backfill idempoten dan `--dry-run` tidak menulis, webhook ganda tetap satu baris, nominal Midtrans tidak cocok tetap ditolak.

**Belum diuji:** MySQL 5.7/8.0 asli (yang diuji MariaDB), hak akses database yang lebih sempit dari yang tercantum di bagian 1, dan data produksi
sungguhan; **`--dry-run` pada produksi adalah gerbang terakhirnya**, itu sebabnya hasilnya wajib diperiksa sebelum backfill.

---

## 11. Keputusan kebijakan yang masih terbuka (minta CEO memutuskan sebelum produksi)

Bukan cacat kode: perilaku di bawah konsisten dengan prinsip "status diturunkan dari uang" dan sudah dijaga tes, tetapi keputusan
bisnisnya belum dikunci. Bila perilaku sekarang disetujui, cukup catat persetujuannya di sini.

1. **Pesanan Canceled yang ternyata dibayar lewat Midtrans.** Settlement untuk pesanan Canceled hanya dilaporkan (`needs_review`, event
   **Uang Midtrans perlu ditinjau**, tanpa baris pembayaran dan tanpa mengubah status). **Belum ada aksi "buka kembali" pesanan Canceled
   maupun "catat uang Midtrans untuk pesanan Canceled"**; prosedur manualnya di bagian 9. Putuskan: perlukah aksi super-admin untuk itu?
2. **Omzet basis kas tetap menghitung pembayaran pesanan Canceled dan pesanan yang dihapus lunak.** Uang hanya keluar dari omzet lewat
   refund atau void (bagian 7). Putuskan: tetap kas murni, atau pesanan terhapus dikecualikan dari omzet?
3. **Refund sebagian pada pesanan lunas menurunkan status ke `paid_dp`** dan menambah Piutang DP walau tidak ada piutang sungguhan bila
   refund-nya potongan harga. Dimitigasi peringatan di form refund, pesan sesudah refund, dan jalan keluar **Anggap lunas** (bagian 7).
   Berlaku juga bagi pesanan yang lunas sejak awal lalu di-refund sebagian lalu diselesaikan dengan **Bukan pelunasan** (bagian 6): sisanya
   tetap tampil sebagai Piutang DP. Putuskan: cukup begitu, atau refund sebagian tidak boleh menurunkan status?
4. **Koreksi eksplisit pada pesanan lama yang statusnya tidak cocok** menaikkan status (mis. `paid_dp` menjadi `paid_full`) dan memindahkan
   `paid_at`/`lunas_at` ke tanggal koreksi; backfill, hitung ulang, dan Konfirmasi tidak melakukannya (bagian 4 butir 4). Putuskan: setujui,
   atau `paid_at` lama harus dipertahankan.
5. **Uang Midtrans yang datang setelah pesanan dilunasi manual, Canceled, atau di-refund penuh hanya dilaporkan di Log Aktivitas**, tanpa
   antrean di tampilan (bagian 9). Aman (tidak ada hitung ganda dan tidak hilang diam-diam), tetapi staf harus mencarinya di log. Usulan
   tindak lanjut: daftar event terbuka itu di halaman pesanan atau dasbor.

Sementara belum diputuskan: tim membaca bagian 9 dan memeriksa filter event **Uang Midtrans perlu ditinjau** tiap minggu.

---

## 12. Seeder impor data (hanya dev/staging; bukan bagian deploy produksi)

`PesanProgramSeeder` dan `JsonDataSeeder` memulihkan `pesan_programs` dari backup JSON (berkas di `database/seeders/backup/`, tidak ikut Git).
Backup itu tidak membawa riwayat pembayaran, dan `JsonDataSeeder` malah mengosongkan `pembayaran_pesanan`. Karena itu kedua seeder
**membuang kolom ringkasan** (`total_tagihan`, `total_dibayar`, `lunas_at`) dari baris yang dipulihkan: pesanan dianggap "lama" dan
`pembayaran:backfill` yang membangun riwayat dan ringkasannya. Status, harga, dan `paid_at` dipulihkan apa adanya.

Sesudah seeding: `php artisan pembayaran:backfill --dry-run`, lalu `php artisan pembayaran:backfill` (urutan dan cara membaca keluarannya seperti
bagian 2 dan 4). Tanpa langkah ini pesanan lunas tidak masuk omzet dan dasbor menampilkan peringatan "pesanan lunas belum punya catatan
pembayaran". **Jangan menjalankan kedua seeder di produksi**: `JsonDataSeeder` mengosongkan `pesan_programs` dan `pembayaran_pesanan`.

---

## 13. Penjaga "satu pintu tulis" di log aplikasi

Selain pemindai di tes, `PesanProgramObserver` mencatat peringatan **"Penulisan ringkasan pembayaran pesanan di luar PembayaranService (satu
pintu tulis dilanggar)"** di log aplikasi (`storage/logs`) bila kode aplikasi menulis status lunas, `paid_at`, `total_dibayar`, `lunas_at`,
atau `total_tagihan` pada pesanan tanpa lewat `PembayaranService`; konteksnya memuat `pesan_program_id`, kolom, dan berkas:baris penulisnya.
Penulisan tetap berjalan (penjaga tidak menolak), jadi peringatan ini **tidak mengubah hasil**, tetapi artinya ada kode baru yang melangkahi
buku pembayaran: laporkan ke developer dan periksa pesanan itu (panel Pembayaran: total dibayar harus sama dengan jumlah riwayatnya). Batas: hanya
penulisan lewat instance model; query massal dan `DB::table()` tidak terlihat (itu dijaga pemindai di tes). Selama deploy normal peringatan ini
tidak boleh muncul sama sekali.
