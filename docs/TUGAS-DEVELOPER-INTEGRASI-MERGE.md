# Instruksi Perbaikan Integrasi — Sebelum & Saat Merge PR #3–#25

Tanggal: 3 Desember 2026
Lanjutan dari `docs/TUGAS-DEVELOPER-PERBAIKAN-PR-PUTARAN-2.md`.

## Latar belakang

Setiap PR sudah lolos audit dan CI **secara terpisah**. Pada final check, semua PR digabung sesuai urutan merge lalu seluruh test dijalankan. Hasilnya ada **4 masalah integrasi**: 2 konflik kode dan 2 test rusak. Bila langsung di-merge, CI di `main` merah total.

Setelah keempat masalah ditambal di salinan percobaan: **973 test lolos** (5.274 assertion). Artinya tidak ada masalah lain. Cukup perbaiki 4 hal di bawah.

Aturan sama seperti sebelumnya: push ke branch PR masing-masing, tunggu CI hijau, kabari untuk dicek ulang.

---

## Aturan merge batch ini (WAJIB)

Sebagian besar PR bertumpuk (base-nya branch PR lain, bukan `main`).

1. Pakai **"Create a merge commit"**. **Jangan Squash, jangan Rebase.** Squash pada PR bertumpuk menimbulkan konflik palsu di semua PR sesudahnya.
2. Setelah setiap merge, klik **"Delete branch"**. GitHub otomatis memindahkan base PR berikutnya ke `main`.
3. **Sebelum klik Merge, pastikan base PR = `main`.** Bila base masih branch lain, kode masuk ke branch itu, bukan ke `main`.
4. Jangan lanjut ke PR berikutnya sebelum CI PR sebelumnya hijau di `main`.

---

## Tugas 1 — PR #4: nama fungsi test bentrok (kerjakan SEKARANG)

- **Masalah:** `tests/Feature/Performance/ProgramLazyLoadingTest.php` (#4) dan `tests/Feature/Pages/PublicPagesTest.php` (#8) sama-sama mendeklarasikan fungsi global `buatProgram()`. Pest memuat semua file test dalam satu proses, jadi begitu keduanya ada di `main`:
  ```
  PHP Fatal error: Cannot redeclare buatProgram()
  ```
  Seluruh test suite berhenti, tidak ada satu test pun yang jalan.
- **Fix (di branch #4):** ganti nama fungsi dan semua pemanggilnya di `ProgramLazyLoadingTest.php`, misalnya menjadi `buatProgramLazy()`.
- **Pencegahan:** cek tidak ada fungsi global ganda di folder `tests`:
  ```bash
  grep -rhn "^function \w*(" tests | sed 's/.*function \(\w*\)(.*/\1/' | sort | uniq -d
  ```
  Output harus kosong. Untuk helper test berikutnya, beri nama yang spesifik per file atau gunakan closure / trait.

## Tugas 2 — PR #6: konflik dengan #4

Kerjakan **setelah #3, #25, #4, #5 masuk `main`** dan base #6 sudah pindah ke `main`.

```bash
git checkout claude/s2-blade-bersih
git fetch origin main
git merge origin/main
```

Konflik di 2 file. **Pertahankan isi kedua sisi.**

### `app/Models/Program.php`
- Dari #6: `getNearestScheduleAttribute()`, `isScheduleOpenForRegistration()`, `getTipePelaksanaanInfoAttribute()`, `getKurikulumSectionsAttribute()`.
- Dari #4: blok komentar panjang di atas `getStartDateAttribute()` ("Accessor ini TIDAK memicu query sendiri …"), dan accessor `start_date` / `end_date` yang memakai `earliestLoadedSchedule()`.
- Hapus baris komentar pendek `// Fallback attributes to keep legacy views working after schedule fields moved` dari sisi #6 (sudah diwakili komentar #4).
- Urutan: method #6 dulu, lalu komentar #4, lalu `getStartDateAttribute()`.

### `app/Providers/AppServiceProvider.php`
Hasil akhir import:
```php
use App\Models\PesanProgram;
use App\Observers\PesanProgramObserver;
use App\Services\Payment\MidtransPaymentService;
use App\View\Composers\SidebarComposer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
```
Di `boot()`, keduanya tetap ada: `Model::preventLazyLoading(! $this->app->isProduction());` (#4) dan `View::composer('layouts.admin.sidebar', SidebarComposer::class);` (#6).

## Tugas 3 — PR #6: test yang bertentangan dengan #4

Kerjakan bersamaan dengan Tugas 2, dalam commit yang sama atau berikutnya.

- **Masalah:** `tests/Feature/Views/ProgramViewTest.php:389` menganggap aplikasi tidak menyalakan `preventLazyLoading`:
  ```php
  expect(Model::preventsLazyLoading())->toBeFalse();
  ```
  Padahal #4 menyalakannya di semua environment selain produksi, jadi di test nilainya `true` → 1 test gagal.
- **Fix:**
  ```php
  expect(Model::preventsLazyLoading())->toBe(! app()->isProduction());
  ```
  Perbarui juga komentar di baris 388: preventLazyLoading kini aktif dari `AppServiceProvider` di luar produksi; test ini memastikan nilai yang diubah test sebelumnya dikembalikan ke nilai bawaan aplikasi.
- **Cek:** `php artisan test` di branch #6 setelah merge `main` → semua hijau.

## Tugas 4 — PR #17: konflik README & `.env.example` dengan #3

Kerjakan **setelah #9 masuk `main`** (base #17 sudah pindah ke `main`).

```bash
git checkout claude/fix-seeder-password
git fetch origin main
git merge origin/main
```

### `.env.example`
- Pakai **seluruh versi dari `main`** (versi #3 yang lengkap dengan seksi-seksi).
- Tambahkan di **paling bawah**:
  ```
  # -----------------------------------------------------------------------------
  # Seeding akun bawaan (database/seeders/UserSeeder.php)
  # Wajib di production bila akun bawaan belum ada; kosong di non-production = password
  # acak dicetak sekali ke konsol. Seeder TIDAK menimpa password akun yang sudah ada.
  # -----------------------------------------------------------------------------
  SEED_SUPERADMIN_PASSWORD=
  SEED_ADMIN_PASSWORD=
  SEED_GUEST_PASSWORD=
  ```
- Hati-hati saat menyelesaikan konflik: baris pembatas `# =====…` di header file mirip penanda konflik `=======`. Pastikan tidak ada baris terhapus atau penanda tersisa.

### `README.md`
- Pakai **seluruh versi dari `main`** (README baru dari #3).
- Sisipkan bagian dari #17 tepat **sebelum** `## Konfigurasi (`.env`)`:
  - `### Seeding akun bawaan (`UserSeeder`)` beserta isinya;
  - `#### PERINGATAN untuk produksi` beserta perintah `users:audit-default-passwords` dan catatan hapus sesi setelah `--rotate`.
  - Turunkan level heading satu tingkat (`##` → `###`, `###` → `####`). Buang bagian `## Learning Laravel` dari README lama.
- Di bagian "Setup lokal → Catatan", ganti kalimat lama:
  > Seeder membuat beberapa akun contoh (super-admin, admin, guest); kredensialnya ada di `database/seeders/UserSeeder.php`.

  menjadi:
  > Seeder membuat akun bawaan (super-admin, admin, guest); password-nya dari `SEED_*_PASSWORD` di `.env` (lihat bagian *Seeding akun bawaan* di bawah). **Jangan jalankan `--seed` di produksi.**

### Cek
- `grep -n '<<<<<<<\|>>>>>>>' README.md .env.example` → kosong.
- `php artisan test` → semua hijau, termasuk `EnvExampleTest`.

---

## Urutan Merge dengan Titik Henti

| Langkah | Aksi | Siapa |
|---|---|---|
| 1 | Tugas 1 di #4, tunggu CI hijau | Developer |
| 2 | Merge **#3 → #25 → #4 → #5** | Pemilik repo |
| 3 | ⏸ Tugas 2 + 3 di #6, tunggu CI hijau | Developer |
| 4 | Merge **#6 → #7 → #8 → #20 → #9**, lalu **#12, #13, #15, #16, #22** | Pemilik repo |
| 5 | ⏸ Tugas 4 di #17, tunggu CI hijau, lalu merge **#17** | Developer → pemilik repo |
| 6 | Merge **#11 → #10 → #18 → #19 → #14 → #21 → #24** | Pemilik repo |
| 7 | CI di `main` hijau → deploy sesuai Checklist Deploy di `docs/TUGAS-DEVELOPER-BACKLOG-PASCA-MERGE.md` | Developer |

Di setiap langkah: bila tombol Merge menampilkan konflik yang **tidak** tercantum di dokumen ini, berhenti dan laporkan. Jangan diselesaikan sendiri tanpa cek ulang.

## Kriteria Selesai

- [ ] Tugas 1 di-push ke #4, CI hijau, perintah cek fungsi ganda kosong.
- [ ] Tugas 2 + 3 di-push ke #6 setelah merge `main`, CI hijau.
- [ ] Tugas 4 di-push ke #17 setelah merge `main`, CI hijau.
- [ ] Semua PR ter-merge dengan "Create a merge commit"; CI di `main` hijau setelah merge terakhir.
- [ ] `php artisan test` di `main` final: ±973 test lolos, 0 gagal.
