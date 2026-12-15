# Checklist deploy: Tambah Pendaftar Manual

Instruksi sumber: `docs/TUGAS-DEVELOPER-PENDAFTAR-MANUAL.md` (bagian 9 dan 4). Satu PR (cabang `claude/pendaftar-manual`, dari `main`
yang sudah memuat #50 Tandai batal massal dan #51 Riwayat Pembayaran).
Server: cPanel, MySQL, `QUEUE_CONNECTION=sync`, cron `schedule:run` aktif.

---

## 0. Ringkasan: apa yang berubah

| Area | Sebelum | Sesudah |
|---|---|---|
| Input pendaftar oleh admin | Tidak ada (admin mengisi form publik atas nama peserta, lalu mengubah status) | Tombol **+ Tambah Pendaftar Manual** di halaman Pendaftaran PBK dan Webinar (admin dan super-admin) |
| Penanda pesanan | - | `payment_type = manual` dan `midtrans_status = manual`; biaya admin Rp0; **tidak pernah** menyentuh Midtrans |
| Pembayaran manual | - | Dicatat lewat `PembayaranService::catat()` (baris `dp` atau `penuh`, sumber `manual`); metode, no. kwitansi, bukti, dan catatan ada di baris pembayaran |
| Dashboard | Belum bayar masuk Menunggu/Menggantung | Manual belum bayar **dikecualikan** dari Menunggu bayar, Menggantung, daftar tindak lanjut, dan Tandai batal massal; kartu baru **Belum bayar (manual)** (tagihan, tanpa batas umur) |
| Ekspor Excel | Sheet Pendaftar 26 kolom | 4 kolom baru di ujung: Sumber, Metode Bayar Manual, No Kwitansi, Diinput Oleh |

Yang **tidak** berubah: alur checkout publik, webhook Midtrans, kuota kode promo (dihitung sekali saat lunas oleh observer), Enrollment LMS,
Export to Peserta, Promote to Alumni.

---

## 1. Prasyarat

- **Backup database** sebelum `migrate`.
- Akun database aplikasi punya hak `ALTER` dan `REFERENCES` (kolom `dibuat_oleh` adalah kunci asing ke `users`, `ON DELETE SET NULL`).
- `storage/app/bukti-bayar` harus bisa ditulis PHP (izin 775 atau setara di cPanel). Folder yang sama dengan fitur Riwayat Pembayaran: dibuat
  otomatis saat bukti pertama diunggah (`bukti-bayar/Y/m/`), privat (bukan di `public/`), dan hanya bisa diunduh admin.
- Tidak ada paket Composer baru, tidak ada perubahan `.env` atau `config/`, tidak ada jadwal cron baru.

---

## 2. Langkah deploy

1. `php artisan migrate --force`: satu migrasi aditif, idempoten (melewati kolom dan index yang sudah ada):
   `2026_12_13_100000_add_kolom_pendaftar_manual_to_pesan_programs_table`. Tiga kolom nullable di `pesan_programs` (`catatan_admin`,
   `dibuat_oleh`, `alasan_harga_khusus`) dan index `payment_type`. Data lama tidak berubah.
2. **Bersihkan cache route dan view**, karena route `admin.pesan-program.create`/`store` baru. Dengan route cache lama, halaman Tambah
   Pendaftar Manual tidak terdaftar (404):
   `php artisan config:clear && php artisan route:clear && php artisan view:clear`
3. Dashboard memakai kunci cache baru (`dashboard:v4:`); kunci lama kedaluwarsa sendiri, tidak perlu tindakan.

---

## 3. Uji di produksi (satu pendaftar ke program uji)

1. Buka **Pendaftaran PBK**, klik **+ Tambah Pendaftar Manual**, isi satu peserta uji ke **program uji**, status **Sudah bayar**, metode
   **Tunai**, simpan. Cek halaman detail: metode, no. kwitansi, penginput, tanpa informasi Midtrans.
2. **Dashboard**: Lunas dan Omzet bertambah sesuai tanggal bayar; peserta uji tidak masuk Gratis.
3. Buat satu lagi dengan status **Belum bayar**: kartu **Belum bayar (manual)** langsung naik satu, dan tautannya membuka daftar yang
   terfilter (sumber Manual, belum bayar).
4. Ubah salah satunya ke **Canceled** lewat tombol pensil; tercatat di **Log Aktivitas**.
5. Hapus kedua pesanan uji (super-admin).

---

## 4. Catatan koordinasi (bagian 4 dokumen tugas)

- #50 sudah merge, jadi pengecualian manual dari `menggantung()`, `menungguAktif()`, dan kandidat **Tandai batal massal** ikut dalam PR ini
  (lengkap dengan pengaman tambahan di `periksaKeMidtrans`). Tidak ada tindak lanjut untuk developer #50.
- Pesanan manual **belum bayar** tidak pernah kedaluwarsa dan tidak ikut pembatalan otomatis: daftar tagihannya adalah kartu **Belum bayar
  (manual)**. Admin yang ingin membatalkannya memakai tombol pensil (Canceled).
- Kuota kode promo ber-kuota untuk pesanan manual belum bayar hanya "dipesan" 24 jam (aturan yang sama dengan pesanan online), lalu dihitung
  saat lunas. Pesanan yang dilunasi jauh sesudahnya dapat melampaui `max_usage` bila slotnya sudah dipakai pendaftar lain. Mengikuti
  spesifikasi ("kuota mengikuti aturan yang ada"), tidak diubah.

---

## 5. Rollback

Kode: kembalikan ke rilis sebelumnya, lalu `php artisan route:clear && php artisan view:clear`. Migrasi bersifat aditif dan **boleh dibiarkan**
(kolom nullable tidak mengganggu kode lama). Pesanan manual yang sudah dibuat tetap bisa dibuka kode lama, tetapi kode lama memperlakukannya
sebagai pesanan online: yang berstatus belum bayar ditanyakan ke Midtrans (transaksinya tidak ada di sana) dan bisa ikut Tandai batal massal
setelah 72 jam. Lunasi atau batalkan dulu semua pesanan manual belum bayar sebelum rollback.
