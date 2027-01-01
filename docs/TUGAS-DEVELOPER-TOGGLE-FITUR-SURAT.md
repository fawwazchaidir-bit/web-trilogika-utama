# Tugas Developer: Tombol ON/OFF fitur Surat Digital (khusus super-admin)

**Tanggal:** 13 Des 2026
**Base:** `main` terbaru (≥ `c969d8b`). Satu PR, **tanpa migrasi** (tabel `settings` sudah ada).
**Judul PR:** `Modul: tombol aktif/nonaktif fitur Surat Digital oleh super-admin`
**Estimasi:** ±0,5–1 hari kerja.

## 0. Latar

Pembuatan surat kini dikerjakan di Portal (aplikasi lain). Menu **Surat Digital** di web utama perlu bisa dimatikan super-admin dengan satu tombol, **tanpa menghapus data**, dan bisa dinyalakan lagi kapan saja.

Kode yang terlibat (sudah dicek di `main`):
- Route admin: `routes/web.php:249-253` (`surat` resource, `check-nomor`, `preview`, `download`) dan `:267` (`surat/{id}/publish`, super-admin).
- Route publik verifikasi QR: `routes/web.php:288-291` (`/surat/verify/{uuid}`, `/render`, `/api/surat/verify/{uuid}`).
- Menu: `resources/views/layouts/admin/sidebar.blade.php:192-194` (admin) dan `:355-357` (super-admin).
- Penyimpanan pengaturan: model `App\Models\Setting` (`getValue`/`setValue`, sudah tercatat di log aktivitas lewat `AuditsChanges`).

## 1. Perilaku yang ditetapkan

| Bagian | Fitur **AKTIF** (bawaan) | Fitur **NONAKTIF** |
|---|---|---|
| Menu "Surat Digital" | Seperti sekarang | **Admin:** disembunyikan. **Super-admin:** tampil sebagai "Surat Digital (arsip)" |
| Buat / edit / hapus / publish / cek nomor | Seperti sekarang | **Ditolak untuk semua role**, termasuk super-admin |
| Daftar, detail, preview, unduh PDF | Seperti sekarang | **Super-admin saja, baca-saja (arsip).** Admin ditolak. Halaman memuat banner "Fitur Surat nonaktif sejak {tanggal} oleh {nama}. Pembuatan surat dilakukan di Portal." Tombol Buat/Edit/Hapus/Publish disembunyikan. |
| **Verifikasi publik QR** (`/surat/verify/...`) | Jalan | **Tetap jalan.** Surat yang sudah terbit dan tercetak ber-QR harus tetap bisa diverifikasi. Mematikan ini merusak kredibilitas surat yang sudah beredar. |
| Data surat dan penomoran | Tidak berubah | **Tidak dihapus, tidak diubah.** Saat dinyalakan lagi semuanya kembali, penomoran melanjutkan aturan yang ada (S5). |

**Nilai bawaan bila pengaturan belum ada = AKTIF.** Jadi deploy tidak mengubah apa pun sampai super-admin menekan tombol.

Penolakan:
- Permintaan halaman → redirect ke dashboard dengan flash `warning`: "Fitur Surat Digital sedang nonaktif. Pembuatan surat dilakukan di Portal."
- Permintaan AJAX/JSON → `403` dengan `{"message": "Fitur Surat Digital sedang nonaktif."}`.

## 2. Dibuat generik: "Modul" (supaya bisa dipakai modul lain)

Dibuat sebagai pola umum, bukan khusus surat. Modul APL juga sedang direncanakan dimatikan (branch `perbaikan/paket-8b-matikan-modul-apl` di catatan #55), jadi pola ini langsung terpakai lagi.

### 2.1 `App\Support\FiturModul`
```php
final class FiturModul
{
    public const SURAT = 'surat';

    /** Daftar modul yang bisa di-ON/OFF: kunci => [label, deskripsi]. */
    public const DAFTAR = [
        self::SURAT => ['Surat Digital', 'Pembuatan, penerbitan, dan arsip surat. Verifikasi QR publik tetap aktif.'],
    ];

    public static function aktif(string $modul): bool;                    // bawaan true bila belum diatur
    public static function atur(string $modul, bool $aktif, User $oleh): void;
    public static function info(string $modul): array;                    // aktif, diubah_at, diubah_oleh (nama)
}
```
- Kunci setting: `fitur_{modul}_aktif` (`type` = `boolean`, nilai `'1'`/`'0'`). Simpan juga `fitur_{modul}_diubah_oleh` (user id) dan `fitur_{modul}_diubah_at`.
- **Cache:** sidebar memanggil `aktif()` di setiap halaman admin. Pakai `Cache::rememberForever("fitur_modul:{$modul}", …)` dan `Cache::forget` di `atur()`. Jangan query DB di setiap render.
- Modul tak dikenal (bukan di `DAFTAR`) → `InvalidArgumentException`.

### 2.2 Middleware `fitur:{modul}` (`App\Http\Middleware\EnsureFiturAktif`)
- Parameter: `modul`, opsional `arsip`. Contoh: `->middleware('fitur:surat')` atau `fitur:surat,arsip`.
- `fitur:surat` → nonaktif = tolak semua.
- `fitur:surat,arsip` → nonaktif = hanya **super-admin** yang lolos, dan request ditandai `$request->attributes->set('mode_arsip', true)` supaya view bisa menyembunyikan tombol ubah.
- Daftarkan alias di `app/Http/Kernel.php`.

### 2.3 Route
```php
// arsip (baca-saja saat nonaktif): index, show, preview, download
Route::middleware('fitur:surat,arsip')->group(function () {
    Route::get('surat', [SuratController::class, 'index'])->name('surat.index');
    Route::get('surat/{surat}', [SuratController::class, 'show'])->name('surat.show');
    Route::get('surat/{id}/preview', ...)->name('surat.preview');
    Route::get('surat/{id}/download', ...)->name('surat.download');
});
// ubah (ditolak saat nonaktif): create, store, edit, update, destroy, check-nomor, publish
Route::middleware('fitur:surat')->group(function () { ... });
```
Nama route **tidak boleh berubah** (`admin.surat.*`), karena dipakai view dan test. Perhatikan urutan: `surat/create` harus didaftarkan **sebelum** `surat/{surat}`. Route publik `/surat/verify/*` **tidak** diberi middleware.

### 2.4 Halaman pengaturan (super-admin)
- Route `GET admin/modul` (`admin.modul.index`) dan `POST admin/modul/{modul}` (`admin.modul.update`), di grup `role:super-admin`.
- Menu: **Setting → Modul & Fitur**, hanya di sidebar super-admin. Tambahkan `admin/modul*` ke `SidebarComposer` kunci `setting`.
- Isi halaman: satu kartu per modul di `FiturModul::DAFTAR` berisi:
  - switch ON/OFF;
  - status ("Aktif" atau "Nonaktif sejak {tanggal} oleh {nama}");
  - deskripsi.
- Mematikan memunculkan **dialog konfirmasi** (modal, bukan `confirm()` polos). Isinya: dampak (tabel bagian 1 dalam bahasa awam), dan **jumlah draft surat yang belum terbit** bila ada ("Ada 3 draft surat belum terbit; draft tetap tersimpan tetapi tidak bisa diterbitkan selama fitur nonaktif."). Kolom **alasan wajib**, maks 200 karakter.
- Menyalakan: konfirmasi singkat, alasan opsional.
- Simpan → `AuditLog::record('fitur_modul_diubah', null, ['modul' => 'surat', 'aktif' => false, 'alasan' => …])`. Tambah event ke `ActivityLogController::EVENTS`, dan kunci `fitur_surat_aktif` ke `AuditLog::LOGGABLE_SETTING_KEYS` supaya nilainya terbaca di log.
- Validasi: `aktif` boolean wajib; `alasan` `required_if:aktif,0|nullable|string|max:200`. Modul tak dikenal → 404.

### 2.5 Sidebar dan view surat
- Sidebar admin (`:192-194`): tampilkan item hanya bila `FiturModul::aktif('surat')`.
- Sidebar super-admin (`:355-357`): selalu tampil; label "Surat Digital (arsip)" + badge abu-abu "nonaktif" saat nonaktif.
- Lewatkan nilai lewat `SidebarComposer` (satu panggilan ber-cache), jangan memanggil helper di Blade berulang.
- `resources/views/surat/*`: saat `mode_arsip`, sembunyikan tombol Tambah/Edit/Hapus/Publish, dan tampilkan banner di bagian 1. DataTables kolom aksi hanya menyisakan Lihat/Preview/Unduh.

## 3. Test wajib (Feature, SQLite)

1. Tanpa setting tersimpan → fitur aktif; semua route surat berjalan seperti sekarang (test lama surat tetap hijau tanpa diubah).
2. Nonaktif → admin: menu tidak tampil; `index`, `create`, `store`, `edit`, `update`, `destroy`, `preview`, `download`, `check-nomor` semuanya redirect + flash (halaman) atau 403 (JSON).
3. Nonaktif → super-admin: `index`, `show`, `preview`, `download` 200 dengan banner arsip dan tanpa tombol ubah; `create`, `store`, `update`, `destroy`, `publish`, `check-nomor` ditolak.
4. **Nonaktif → `/surat/verify/{uuid}`, `/render`, `/api/surat/verify/{uuid}` tetap 200** untuk surat terbit.
5. Data tidak berubah: snapshot tabel `surats` sebelum = sesudah mematikan dan menyalakan lagi.
6. Halaman `admin/modul`: admin biasa 403; super-admin bisa mematikan (alasan wajib) dan menyalakan; modul tak dikenal 404.
7. Mematikan mencatat `fitur_modul_diubah` di `audit_logs` (modul, aktif, alasan, pelaku), dan muncul terbaca di halaman Log Aktivitas.
8. Cache: setelah `atur()`, `aktif()` langsung mengembalikan nilai baru (tanpa menunggu); query `settings` tidak terjadi di setiap render sidebar (hitung query di 2 request berurutan).
9. Dialog matikan menampilkan jumlah draft surat yang benar.
10. Menyalakan lagi: admin kembali bisa membuat dan publish surat; nomor surat berikutnya mengikuti aturan S5 (tidak reset, tidak bentrok).
11. Middleware dengan modul tak dikenal → exception terlihat di test (salah konfigurasi developer, bukan diam-diam lolos).

Full suite hijau, `vendor/bin/pint --test` bersih untuk file baru, CI hijau.

## 4. Checklist deploy

1. Deploy kode. Tidak ada migrasi.
2. `php artisan route:cache && php artisan config:cache && php artisan view:clear && php artisan cache:clear`.
3. Fitur tetap **aktif** setelah deploy (bawaan).
4. Super-admin membuka **Setting → Modul & Fitur**, mematikan Surat Digital, lalu mengisi alasan (mis. "Surat dipindah ke Portal per {tanggal}").
5. Cek:
   - login admin biasa: menu Surat hilang;
   - login super-admin: arsip bisa dibuka;
   - buka satu link verifikasi QR surat lama: tetap valid.

## 5. Di luar cakupan

- Menghapus kode atau data surat: tidak. Bila kelak pasti tidak dipakai lagi, buat PR terpisah setelah arsip diekspor.
- Memindahkan arsip ke Portal: keputusan terpisah.
- Mematikan modul APL: pakai pola ini di PR sendiri (cukup tambah entri di `FiturModul::DAFTAR` + middleware di route APL).

## 6. Format laporan PR

- Ringkasan + file yang diubah.
- Screenshot: halaman Modul & Fitur (aktif/nonaktif), dialog konfirmasi, sidebar admin vs super-admin saat nonaktif, halaman arsip.
- Daftar test, hasil full suite, dan pint.

## Prompt siap tempel untuk developer

```
Kerjakan docs/TUGAS-DEVELOPER-TOGGLE-FITUR-SURAT.md di repo web-trilogika-utama, base main terbaru, satu PR, tanpa migrasi.
Buat App\Support\FiturModul (setting fitur_{modul}_aktif, bawaan aktif, ber-cache), middleware fitur:{modul}[,arsip],
halaman Setting > Modul & Fitur khusus super-admin (switch + dialog konfirmasi + alasan wajib saat mematikan + AuditLog),
lalu pasang ke route surat sesuai bagian 2.3. Verifikasi QR publik /surat/verify/* TIDAK boleh ikut mati.
Nama route admin.surat.* tidak berubah. Tulis 11 test di bagian 3, jalankan full suite dan pint, laporkan dengan format bagian 6.
```
