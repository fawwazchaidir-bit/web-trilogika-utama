<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Seeding akun bawaan (`UserSeeder`)

`UserSeeder` membuat tiga akun bawaan (super-admin `superadmin@trilogika.id`, admin `trilogikaedutamayk@gmail.com`, dan guest `test@gmail.com`). **Tidak ada password di dalam kode.** Isi lewat `.env` (lihat `.env.example`):

```
SEED_SUPERADMIN_PASSWORD=
SEED_ADMIN_PASSWORD=
SEED_GUEST_PASSWORD=
```

- **Production:** jika ada akun bawaan yang belum ada dan variabel-nya kosong, seeding **berhenti** dengan pesan jelas dan tidak membuat akun apa pun. Jalankan `php artisan config:clear` setelah mengubah `.env` bila config di-cache.
- **Non-production:** variabel kosong -> dibuat password acak 20 karakter yang dicetak **sekali** ke konsol seeder (tidak ke log). Simpan saat itu juga.
- Seeder idempoten dan **tidak pernah menimpa password** akun yang sudah ada, meskipun variabel diisi/berubah. Untuk mengganti password akun lama, pakai *Lupa Password* atau `php artisan tinker`.
- **Data backup** (`database/seeders/backup/trilogika_laravel.json`, tidak ada di repo): password/`remember_token` dari backup hanya dipakai saat akun **dibuat**; akun yang sudah ada tidak ditimpa. Bila backup memuat hash yang cocok dengan password bawaan lama (bocor): akun bawaan memakai password dari `SEED_*_PASSWORD`; akun lain di production membuat seeding **berhenti** (ganti/hapus hash itu di backup), di non-production diganti password acak yang dicetak sekali.

### PERINGATAN untuk produksi

Versi lama seeder memakai password literal yang tertulis di repo. Password itu **harus dianggap sudah bocor**. Di server produksi, jalankan sekali:

```
php artisan users:audit-default-passwords            # laporan akun yang masih memakai password default lama
php artisan users:audit-default-passwords --rotate   # ganti dengan password acak (dicetak sekali)
php artisan users:audit-default-passwords --all      # periksa SELURUH user (per chunk, termasuk semua admin & super-admin)
php artisan users:audit-default-passwords --all --rotate
```

Tanpa `--all`, hanya 3 akun bawaan seeder yang diperiksa. Perintah ini tidak pernah mencetak hash maupun password lama; password baru hasil `--rotate` dicetak sekali saja.

**Setelah `--rotate`, sesi login lama harus dihapus** (rotasi tidak menghapusnya): kosongkan isi `storage/framework/sessions` (`SESSION_DRIVER=file`) atau tabel `sessions` (`SESSION_DRIVER=database`), supaya pemakai akun yang password lamanya bocor otomatis keluar.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains over 2000 video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the Laravel [Patreon page](https://patreon.com/taylorotwell).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Cubet Techno Labs](https://cubettech.com)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[Many](https://www.many.co.uk)**
- **[Webdock, Fast VPS Hosting](https://www.webdock.io/en)**
- **[DevSquad](https://devsquad.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[OP.GG](https://op.gg)**
- **[WebReinvent](https://webreinvent.com/?utm_source=laravel&utm_medium=github&utm_campaign=patreon-sponsors)**
- **[Lendio](https://lendio.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
