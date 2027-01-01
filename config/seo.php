<?php

/*
|--------------------------------------------------------------------------
| SEO
|--------------------------------------------------------------------------
| Satu tempat untuk nilai bawaan meta, Open Graph, dan data lembaga (JSON-LD).
| Meta per halaman dirakit oleh App\Support\Seo\SeoManager (helper seo()).
| Judul/deskripsi per halaman statis ada di 'pages' (kunci = nama route).
*/

return [

    // Nama situs di akhir <title> dan og:site_name.
    'site_name' => env('SEO_SITE_NAME', 'Trilogika Edutama'),

    // Domain kanonik tanpa garis miring akhir, mis. https://trilogikaedutama.id.
    // Kosong -> pakai APP_URL; bila APP_URL masih bawaan lokal, pakai host request.
    'base_url' => env('SEO_BASE_URL'),

    // false = situs diminta TIDAK diindeks (staging): robots.txt "Disallow: /" dan
    // meta robots noindex di semua halaman. Produksi biarkan true.
    'allow_indexing' => (bool) env('SEO_ALLOW_INDEXING', true),

    'title_separator' => ' | ',

    // Panjang maksimal <title> yang masih diberi akhiran nama situs; lebih panjang -> tanpa akhiran.
    'title_max_with_suffix' => 70,

    'description_max' => 160,

    'default_title' => 'Pelatihan & Sertifikasi Kompetensi BNSP',

    'default_description' => 'Trilogika Edutama: lembaga pelatihan dan sertifikasi kompetensi berstandar BNSP di Yogyakarta. '
        .'Program Training of Trainers, pemasaran, pelayanan prima, tata boga, dan in-house training untuk perusahaan.',

    // Relatif terhadap public/. Dipakai bila halaman tidak punya gambar sendiri.
    'default_image' => 'image/og-default.jpg',
    'default_image_width' => 1200,
    'default_image_height' => 630,

    // Handle X/Twitter lembaga tanpa @ (opsional).
    'twitter_site' => env('SEO_TWITTER_SITE'),

    // Data lembaga untuk JSON-LD Organization. Samakan dengan footer & halaman kontak (alamat resmi, keputusan CEO 1 Jan 2027:
    // "Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291").
    'organization' => [
        'name' => 'Trilogika Edutama',
        'logo' => 'newfront/assets/img/logo.png',
        'email' => 'info@trilogikaedutama.id',
        'address' => [
            'street' => 'Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping',
            'locality' => 'Sleman',
            'region' => 'Daerah Istimewa Yogyakarta',
            'postal_code' => '55291',
            'country' => 'ID',
        ],
        // Profil resmi lembaga di media sosial (sameAs).
        'same_as' => [
            'https://www.facebook.com/trilogikaedutama',
            'https://www.instagram.com/trilogikaedutama',
            'https://www.tiktok.com/@trilogikaedutama',
        ],
    ],

    // Judul & deskripsi halaman statis, kunci = nama route. Judul ditulis TANPA nama situs
    // (akhiran ditambah otomatis). Halaman yang tidak terdaftar memakai nilai bawaan di atas.
    'pages' => [
        'page.home' => [
            // Beranda: nama lembaga di depan, tanpa akhiran otomatis.
            'title' => 'Trilogika Edutama | Pelatihan & Sertifikasi Kompetensi BNSP',
            'suffix' => false,
            'description' => 'Trilogika Edutama menyelenggarakan pelatihan dan sertifikasi kompetensi berstandar BNSP: '
                .'Training of Trainers, pemasaran, pelayanan prima, tata boga, serta in-house training untuk perusahaan dan lembaga.',
        ],
        'page.programs' => [
            'title' => 'Katalog Program Pelatihan dan Sertifikasi',
            'description' => 'Daftar program pelatihan dan sertifikasi kompetensi Trilogika Edutama, lengkap dengan harga dan jadwal. '
                .'Pilih program, daftar online, dan bayar langsung lewat sistem kami.',
        ],
        'page.articles' => [
            'title' => 'Artikel Pengembangan SDM dan Kompetensi Kerja',
            'description' => 'Artikel Trilogika Edutama seputar pengembangan sumber daya manusia, kepemimpinan, kompetensi kerja, '
                .'dan kegiatan pelatihan.',
        ],
        'page.gallery' => [
            'title' => 'Galeri Portofolio Kegiatan Pelatihan',
            'description' => 'Dokumentasi kegiatan pelatihan, sertifikasi, dan kerja sama yang telah diselenggarakan Trilogika Edutama.',
        ],
        'page.list.portofolio' => [
            'title' => 'Portofolio Trilogika Edutama',
            'description' => 'Portofolio kegiatan pelatihan dan pendampingan yang telah dijalankan Trilogika Edutama bersama mitra.',
        ],
        'page.kelas-alumni' => [
            'title' => 'Kelas Alumni dan Testimoni Peserta',
            'description' => 'Kelas alumni Trilogika Edutama dan testimoni peserta yang telah mengikuti pelatihan dan sertifikasi kompetensi.',
        ],
        'page.kerja-sama' => [
            'title' => 'Kerja Sama dan In-House Training',
            'description' => 'Kerja sama pelatihan, sertifikasi kompetensi, dan in-house training bersama Trilogika Edutama '
                .'untuk perusahaan, institusi pendidikan, dan lembaga.',
        ],
        'page.profil-lembaga' => [
            'title' => 'Profil Lembaga',
            'description' => 'Profil Trilogika Edutama: lembaga pengembangan sumber daya manusia di Yogyakarta yang menyelenggarakan '
                .'pelatihan dan sertifikasi kompetensi.',
        ],
        'page.history' => [
            'title' => 'Sejarah Trilogika Edutama',
            'description' => 'Sejarah berdirinya Trilogika Edutama dan perjalanannya dalam pelatihan dan sertifikasi kompetensi.',
        ],
        'page.profil-pimpinan' => [
            'title' => 'Pimpinan Trilogika Edutama',
            'description' => 'Profil pimpinan Trilogika Edutama yang mengarahkan pengembangan program pelatihan dan sertifikasi kompetensi.',
        ],
        'page.visi-misi' => [
            'title' => 'Visi dan Misi',
            'description' => 'Visi dan misi Trilogika Edutama dalam membangun sumber daya manusia yang kompeten, adaptif, dan produktif.',
        ],
        'page.contact' => [
            'title' => 'Kontak dan Alamat',
            'description' => 'Hubungi Trilogika Edutama lewat WhatsApp, telepon, atau email. Kantor di Gamping, Sleman, Yogyakarta.',
        ],
        'page.how.to.register' => [
            'title' => 'Cara Daftar Program',
            'description' => 'Panduan mendaftar program pelatihan dan sertifikasi di Trilogika Edutama, dari memilih program sampai konfirmasi admin.',
        ],
        'page.how.to.pay' => [
            'title' => 'Cara Pembayaran',
            'description' => 'Panduan pembayaran program Trilogika Edutama: metode yang tersedia dan langkah menyelesaikan pembayaran.',
        ],
        'page.privacy_policy' => [
            'title' => 'Kebijakan Privasi',
            'description' => 'Kebijakan privasi Trilogika Edutama: data pribadi apa yang kami kumpulkan, cara penggunaannya, dan hak Anda.',
        ],
    ],

    // Peta redirect 301 manual untuk URL lama yang sudah tidak ada dan bukan slug yang bisa
    // dilacak otomatis. Format: '/path-lama' => '/path-baru' (atau URL penuh). Diisi dari data
    // Google Search Console (Pages -> "Not found (404)").
    'redirects' => [
        // Slug kategori yang dulu dipakai tautan menu/beranda/cara-daftar tetapi tidak pernah ada
        // (kategori sebenarnya: pelatihan-berbasis-kompetensi dan webinar; lihat migrasi add_webinar_category).
        // Hanya berlaku bila slug itu memang 404, jadi aman bila kelak kategori ber-slug sama dibuat.
        '/category-program/berbasis-kompetensi' => '/category-program/pelatihan-berbasis-kompetensi',
        '/category-program/seminar' => '/category-program/webinar',
        // '/contoh-lama' => '/programs',
    ],

];
