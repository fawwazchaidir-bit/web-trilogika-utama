# Tugas Developer: Pasang Desain Home Baru

Panduan ini untuk tim magang. Kerjakan **urut dari Langkah 1**. Kalau bingung lebih dari 30 menit di satu langkah, langsung tanya, jangan menebak.

## Tujuan

Desain di branch `Tampilan-Web-TE` sudah bagus. Tapi isinya masih contoh: harga, program, dan testimoni ditulis manual, dan banyak link kosong.

Tugas kita: **pindahkan tampilannya ke halaman home Laravel yang sudah ada**, supaya isinya otomatis diambil dari database.

## Aturan penting

1. **Jangan merge branch `Tampilan-Web-TE`.** Pakai hanya sebagai contoh tampilan.
2. **Jangan ubah** menu atas (`nav.blade.php`), footer (`footer.blade.php`), dan `main.css`. File itu dipakai semua halaman.
3. **Jangan mengarang isi.** Harga, nama orang, rating, jumlah peserta, dan testimoni harus dari database atau sudah disetujui atasan.
4. **Jangan tulis nomor WhatsApp langsung.** Selalu pakai `wa_url()`.
5. **Jangan pakai `href="#"`.** Kalau halamannya belum ada, jangan tampilkan link-nya.

## File yang dikerjakan

| File | Yang dilakukan |
|---|---|
| `app/Http/Controllers/PageController.php` | Ambil data dari database |
| `app/Helpers/helpers.php` | Tambah 1 fungsi kecil |
| `resources/views/guest/home.blade.php` | Ganti tampilan home |
| `public/newfront/assets/css/home-te.css` | File baru untuk CSS home |
| `public/newfront/assets/img/home/` | Folder baru untuk foto |
| `tests/Feature/Pages/PublicPagesTest.php` | Sesuaikan tes |

---

## Langkah 1: Siapkan branch

Pastikan website sudah bisa jalan di laptop (lihat bagian *Setup lokal* di `README.md`). Lalu buat branch baru dari `main`:

```bash
git checkout main
git pull origin main
git checkout -b tampilan-home-baru
```

Untuk melihat contoh desainnya, buka branch `Tampilan-Web-TE` di GitHub dan download `index.html`, `style.css`, dan `script.js` ke folder **di luar** project. Di sana gambarnya memang rusak, itu wajar.

## Langkah 2: Ambil data dari database

**2a.** Buka `app/Helpers/helpers.php`, tambahkan di paling bawah:

```php
if (!function_exists('youtubeId')) {
    /** Ambil ID video dari link YouTube. Hasilnya null bila link bukan link video. */
    function youtubeId(?string $url): ?string
    {
        preg_match('/(youtu\.be\/|youtube\.com\/(watch\?v=|embed\/))([^\&\?\/]+)/', (string) $url, $cocok);

        return $cocok[3] ?? null;
    }
}
```

**2b.** Buka `app/Http/Controllers/PageController.php`. Di bagian atas, tambahkan:

```php
use App\Models\Category;
```

Lalu ganti fungsi `home()` menjadi:

```php
    public function home()
    {
        $programs = Program::where('status', 'active')
            ->with('activeSchedules')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->take(6)
            ->get();
        $jumlahProgram = Program::where('status', 'active')->count();
        $kategoris = Category::whereNull('parent_id')->orderBy('name')->get();
        $testimonials = Testimonial::where('is_active', 1)
            ->whereNotNull('youtube_url')
            ->latest()
            ->get()
            ->filter(fn ($testi) => youtubeId($testi->youtube_url) !== null)
            ->take(3);
        $partners = Partner::orderBy('created_at', 'desc')->get();

        return view('guest.home', compact('programs', 'jumlahProgram', 'kategoris', 'testimonials', 'partners'));
    }
```

Kenapa diganti? Kode lama ikut mengambil program yang **sudah nonaktif**. Kode baru hanya mengambil program aktif.

## Langkah 3: Buat file CSS

Buat file `public/newfront/assets/css/home-te.css`. Mulai dari ini, lalu lengkapi sampai mirip desain:

```css
.te-home {
    --te-merah-tua: #9b1216;
    --te-merah: #d92626;
}

.te-home .te-hero,
.te-home .te-program {
    background: linear-gradient(135deg, var(--te-merah-tua), var(--te-merah));
    color: #fff;
}

.te-home .te-hero h1,
.te-home .te-program h2 {
    color: #fff;
}

.te-home .te-btn {
    display: inline-block;
    padding: 12px 22px;
    border-radius: 30px;
    border: 1px solid transparent;
    background: var(--te-merah-tua);
    color: #fff;
    font-weight: 600;
}

.te-home .te-btn-putih {
    background: #fff;
    color: var(--te-merah-tua);
}

.te-home .te-kartu {
    display: flex;
    flex-direction: column;
    height: 100%;
    overflow: hidden;
    border-radius: 14px;
    background: #fff;
    color: #111827;
}

.te-home .te-kartu img {
    width: 100%;
    aspect-ratio: 16 / 9;
    object-fit: cover;
}

.te-home .te-kartu-isi {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 8px;
    padding: 18px;
}

.te-home .te-kartu-isi h3 {
    font-size: 16px;
}

.te-home .te-kartu-isi .te-btn {
    margin-top: auto;
    text-align: center;
}

.te-home .te-kategori {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 16px 0 24px;
}

.te-home .te-kategori a {
    padding: 7px 14px;
    border: 1px solid #fff;
    border-radius: 30px;
    color: #fff;
}

.te-home .te-cari input {
    width: 100%;
    max-width: 440px;
    padding: 12px 20px;
    border: 0;
    border-radius: 30px;
}
```

> **Jangan copy-paste `style.css` dari desain begitu saja.** Di sana ada aturan untuk `header`, `nav`, `footer`, `.btn`, dan `.card`. Kalau ikut dipasang, menu dan footer website akan berantakan.
>
> Aturannya: setiap baris CSS diawali `.te-home`, dan setiap nama class baru diawali `te-`.

Pasang CSS-nya di `home.blade.php`, tepat **sebelum** `@section('content')`:

```blade
@section('style')
    <link rel="stylesheet" href="{{ asset('newfront/assets/css/home-te.css') }}">
@endsection
```

## Langkah 4: Ganti isi home

Buka `resources/views/guest/home.blade.php`.

**Jangan hapus bagian paling atas** (dari `@extends` sampai `@endphp`). Isinya untuk iklan Meta dan data FAQ yang dibaca Google. Kalau hilang, iklan dan pencarian Google bisa terganggu.

Yang diganti hanya isi di dalam `@section('content')`. Tag `<main>` diubah menjadi:

```blade
<main class="main te-home">
```

Urutan bagian dari atas ke bawah:

1. Hero (judul besar, tombol, foto)
2. Keunggulan (4 kotak)
3. Katalog program
4. Testimoni
5. FAQ
6. Logo mitra
7. Ajakan "Hubungi via WhatsApp"

Setiap bagian dibungkus seperti ini. Untuk hero pakai class `te-hero`, untuk katalog pakai `te-program`:

```blade
<section id="program" class="te-program">
    <div class="container">
        <h2>Katalog Program</h2>
        {{-- isi bagian di sini --}}
    </div>
</section>
```

### 4a. Hero

- Judul memakai `<h1>`. **Hanya boleh ada satu `<h1>`** di halaman ini. Judul bagian lain pakai `<h2>`.
- Untuk foto yang bisa digeser, pakai **Carousel Bootstrap** (sudah terpasang). Tidak perlu menyalin `script.js`.
- Kotak "4.9 / 5.0, 150+ instansi, 5.000+ peserta" **jangan ditampilkan dulu** sampai atasan memberi angka resmi.

Tombolnya:

```blade
<a href="{{ route('page.programs') }}" class="te-btn">Jelajahi Program Pelatihan</a>
<a href="{{ wa_url('Halo Trilogika, saya ingin konsultasi program pelatihan.') }}" target="_blank" rel="noopener" class="te-btn te-btn-putih">Konsultasi WhatsApp</a>
```

### 4b. Keunggulan

Salin 4 kotak dari desain, dengan perubahan ini:

- "100% VALID" ganti menjadi "SERTIFIKASI RESMI".
- Kalimat tentang instruktur "BUMN, multinasional" dan lokasi "Yogyakarta/Jakarta": tanya atasan dulu apakah benar.

### 4c. Katalog program

```blade
<form action="{{ route('page.programs') }}" method="GET" class="te-cari">
    <input type="search" name="q" placeholder="Cari program pelatihan..." aria-label="Cari program">
    <button type="submit" class="te-btn">Cari</button>
</form>

<div class="te-kategori">
    @foreach ($kategoris as $kategori)
        <a href="{{ route('page.category.program', $kategori->slug) }}">{{ $kategori->name }}</a>
    @endforeach
</div>

<div class="row g-4">
    @foreach ($programs as $item)
        <div class="col-12 col-md-6 col-lg-4">
            <a href="{{ route('program.slug', $item->slug) }}" class="te-kartu">
                <img src="{{ img_url('image/program/'.$item->image) }}"
                    alt="{{ filled($item->image_alt) ? $item->image_alt : $item->title }}"
                    loading="lazy" decoding="async"
                    onerror="this.onerror=null;this.src='{{ asset('image/templageimgcategory.webp') }}'">
                <div class="te-kartu-isi">
                    <h3>{{ $item->title }}</h3>
                    <p>{{ $item->tipe_pelaksanaan_info['label'] }}</p>
                    <p>
                        @if ($item->nearest_schedule?->start_time)
                            Mulai {{ $item->nearest_schedule->start_time->translatedFormat('d F Y') }}
                        @else
                            Jadwal: hubungi admin
                        @endif
                    </p>
                    <strong>{{ $item->harga_label }}</strong>
                    <span class="te-btn">Lihat Detail &amp; Daftar</span>
                </div>
            </a>
        </div>
    @endforeach
</div>

<a href="{{ route('page.programs') }}" class="te-btn te-btn-putih">Lihat Semua {{ $jumlahProgram }} Program</a>
```

> **Penting:** di `@foreach` pakai nama `$item`, **jangan `$program`**. Nama `$program` juga dipakai kode iklan Meta di layout. Kalau sama, data iklan bisa tercatat ke program yang salah.

Kotak pencarian dan tombol kategori akan membuka halaman katalog yang sudah ada, jadi tidak perlu JavaScript.

### 4d. Testimoni

Data diambil dari menu testimoni di admin. **Jangan pakai** nama Dian Lestari, Andi Setiawan, dan Fiqri Hidayat dari desain, karena videonya tidak ada.

```blade
@if ($testimonials->isNotEmpty())
    <section id="testimoni" class="te-testimoni">
        <div class="container">
            <h2>Cerita Alumni Kami</h2>
            <div class="row g-4">
                @foreach ($testimonials as $testi)
                    @php $videoId = youtubeId($testi->youtube_url); @endphp
                    <div class="col-12 col-md-4">
                        <a href="https://www.youtube.com/watch?v={{ $videoId }}" target="_blank" rel="noopener" class="te-kartu">
                            <img src="https://img.youtube.com/vi/{{ $videoId }}/hqdefault.jpg"
                                alt="Video testimoni {{ $testi->name }}" loading="lazy" decoding="async">
                            <div class="te-kartu-isi">
                                <h3>{{ $testi->name }}</h3>
                                <p>{{ $testi->position }}</p>
                                <p>{{ $testi->testimonial }}</p>
                            </div>
                        </a>
                    </div>
                @endforeach
            </div>
        </div>
    </section>
@endif
```

### 4e. FAQ dan logo mitra

- **FAQ:** pakai `@foreach ($faqs as $faq)` yang sudah ada di file lama. Cukup ubah tampilannya. Jangan tulis ulang pertanyaannya, karena Google juga membaca data itu.
- **Mitra:** pakai `@foreach ($partners as $partner)` yang sudah ada. Judulnya cukup "Mitra Kami", tanpa "50+".

### 4f. Ajakan WhatsApp

```blade
<a href="{{ wa_url('Halo Trilogika, saya ingin konsultasi in-house training.') }}" target="_blank" rel="noopener" class="te-btn te-btn-putih">Hubungi via WhatsApp</a>
```

Tombol WhatsApp hijau di pojok **tidak perlu dibuat**, karena sudah ada dari footer. Begitu juga tombol "kembali ke atas".

## Langkah 5: Foto

- **Jangan pakai** `gambar2.png`, `foto2.jpg`, dan `foto3.jpg` dari desain. Fotonya tampak seperti buatan AI, tulisannya kacau.
- Minta foto pelatihan asli ke atasan. Sambil menunggu, pakai foto asli yang sudah ada: `about-company-22.webp` dan `about-company-33.webp` di `public/newfront/assets/img/`.
- Foto baru: format **WebP**, ukuran file **di bawah 200 KB**, simpan di `public/newfront/assets/img/home/`.
- Setiap `<img>` wajib punya `alt` yang menjelaskan isi foto.

## Langkah 6: Sesuaikan tes

Tes lama akan gagal karena dulu home mengambil 3 program. Itu wajar.

Buka `tests/Feature/Pages/PublicPagesTest.php`, cari tes `beranda memuat 3 program terbaru dan semua partner`, lalu ganti **satu tes itu** dengan:

```php
test('beranda memuat 6 program aktif terbaru dan semua partner', function () {
    foreach (range(1, 8) as $i) {
        buatProgram("Program $i", 1000, 10 - $i);
    }
    buatProgram('Program Nonaktif Terbaru', 1, 0, ['status' => 'inactive']);

    $res = $this->get('/')->assertOk()->assertViewIs('guest.home');

    expect($res->viewData('programs')->pluck('title')->all())
        ->toBe(['Program 8', 'Program 7', 'Program 6', 'Program 5', 'Program 4', 'Program 3'])
        ->and($res->viewData('jumlahProgram'))->toBe(8)
        ->and($res->viewData('partners'))->not->toBeNull();

    $res->assertSee('Lihat Semua 8 Program')
        ->assertDontSee('Program Nonaktif Terbaru');
});

test('beranda hanya menampilkan testimoni yang punya link video YouTube asli', function () {
    $dasar = ['testimonial' => 'x', 'is_active' => 1, 'rating' => 5];
    Testimonial::create($dasar + ['name' => 'Alumni Asli', 'youtube_url' => 'https://youtu.be/abc123']);
    Testimonial::create($dasar + ['name' => 'Alumni Kosong', 'youtube_url' => 'https://www.youtube.com/']);

    $this->get('/')->assertOk()->assertSee('Alumni Asli')->assertDontSee('Alumni Kosong');
});
```

Jalankan:

```bash
php artisan test tests/Feature/Pages tests/Feature/Seo
```

Kalau sudah hijau, jalankan semua tes:

```bash
php artisan test
```

Kalau ada tes **lain** yang gagal, jangan hapus atau ubah tesnya. Kirim screenshot-nya dan tanya.

## Langkah 7: Cek sendiri

Buka home di laptop, lalu cek juga ukuran HP (Chrome: tekan `F12`, klik ikon HP, pilih lebar 375).

- [ ] Semua gambar muncul
- [ ] Menu dan footer sama seperti sebelumnya, di home **dan** di halaman `/programs`
- [ ] Klik kartu program: masuk ke detail program yang benar
- [ ] Harga di kartu sama dengan harga di halaman detail
- [ ] Ketik "chef" di pencarian: masuk ke halaman katalog dengan hasil yang sesuai
- [ ] Semua tombol WhatsApp di home membuka nomor yang sama
- [ ] Klik testimoni: videonya benar-benar terbuka
- [ ] Di HP, menu bisa dibuka, dan halaman tidak bisa digeser ke samping
- [ ] Tidak ada `href="#"` baru di `home.blade.php`
- [ ] Tidak ada tulisan merah di tab *Console* (`F12`) yang berasal dari kode kita

## Langkah 8: Kirim pekerjaan

```bash
git status
```

Pastikan hanya file di tabel atas yang berubah. Lalu:

```bash
git add app/Http/Controllers/PageController.php app/Helpers/helpers.php resources/views/guest/home.blade.php public/newfront/assets tests/Feature/Pages/PublicPagesTest.php
git commit -m "Pasang desain home baru dengan data dari database"
git push -u origin tampilan-home-baru
```

Buat Pull Request ke `main`, dan lampirkan:

1. Screenshot tampilan laptop
2. Screenshot tampilan HP
3. Screenshot hasil `php artisan test`

**Jangan merge sendiri.** Tunggu diperiksa.

> Tes otomatis di GitHub mungkin merah karena masalah pembayaran akun GitHub, bukan karena kode kalian. Karena itu screenshot hasil tes di laptop **wajib** dilampirkan.

---

## Yang ditunggu dari atasan

Kerjakan bagian lain dulu, jangan berhenti karena ini.

| Yang dibutuhkan | Selama belum ada |
|---|---|
| Foto pelatihan asli untuk hero | Pakai foto yang sudah ada di website |
| Angka resmi: rating, jumlah peserta, jumlah instansi | Jangan ditampilkan |
| Kebenaran kalimat instruktur dan lokasi pelatihan | Pakai kalimat umum tanpa klaim itu |
| Nomor WhatsApp yang dipakai (di desain berbeda dari website) | Tetap pakai `wa_url()` |
