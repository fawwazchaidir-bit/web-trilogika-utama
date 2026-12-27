@extends('layouts.front.main')
@section('content')
    <main class="main">

        <!-- Page Title -->
        <div class="page-title" data-aos="fade">
            <div class="container d-lg-flex justify-content-between align-items-center">
                {{-- <h1 class="mb-2 mb-lg-0">Starter Page</h1> --}}
                <nav class="breadcrumbs">
                    <ol>
                        <li><a href="{{ route('page.home') }}">Home</a></li>
                        <li class="current">Kebijakan Privasi</li>
                    </ol>
                </nav>
            </div>
        </div><!-- End Page Title -->

        <!-- Starter Section Section -->
        <section id="starter-section" class="starter-section section">

            <!-- Section Title -->
            <div class="container section-title" data-aos="fade-up">
                <h1>Kebijakan Privasi</h1>
                <!-- <p>Necessitatibus eius consequatur ex aliquid fuga eum quidem sint consectetur velit</p> -->
            </div><!-- End Section Title -->

            <div class="container" data-aos="fade-up">
                <div class="row">
                    <div class="col-10 mx-auto">
                        <h5 class="fw-bold">Kebijakan Privasi Trilogika Edutama</h5>
                        <p>Berlaku sejak: 1 Desember 2024 · Terakhir diperbarui: 27 Desember 2026</p>
                        <p>Selamat datang di Kebijakan Privasi kami. Kami ingin memberikan kejelasan dan keyakinan kepada Anda mengenai bagaimana Trilogika Edutama Training Institute mengumpulkan, menggunakan, dan melindungi informasi pribadi Anda. Dengan membaca Kebijakan Privasi ini, kami berharap Anda merasa nyaman dan yakin bahwa privasi Anda adalah prioritas utama bagi kami.</p>
                        <p>Dalam Kebijakan Privasi ini, Trilogika Edutama, selaku Pengendali Data Pribadi, berkomitmen untuk menjaga keamanan dan kerahasiaan data pribadi seluruh peserta, mitra, dan pengguna layanan kami, baik yang diselenggarakan secara online maupun offline, termasuk komunikasi melalui WhatsApp dan aplikasi layanan pelanggan kami, TE One.</p>
                        <h5 class="fw-bold">1. Komitmen Kami terhadap Privasi Anda</h5>
                        <p>Kami sangat mengutamakan keamanan Data Pribadi Anda. Dengan penuh tanggung jawab, Kebijakan Privasi ini secara rinci menjelaskan:</p>
                        <ul>
                        <li>Definisi dan jenis Data Pribadi yang kami kumpulkan,</li>
                        <li>Dasar hukum dan tujuan pengumpulan Data Pribadi,</li>
                        <li>Cara pengelolaan dan pengendalian Data Pribadi, termasuk pihak ketiga yang terlibat,</li>
                        <li>Jangka waktu penyimpanan,</li>
                        <li>Hak Anda dan cara meminta akses, koreksi, atau penghapusan data, serta</li>
                        <li>Prosedur pembaruan kebijakan privasi.</li>
                        </ul>
                        <p>Semua langkah tersebut kami lakukan berdasarkan ketentuan Undang-Undang Nomor 27 Tahun 2022 tentang Pelindungan Data Pribadi (UU PDP) dan peraturan perundang-undangan terkait lainnya.</p>
                        <h5 class="fw-bold">2. Jenis Data Pribadi yang Kami Kumpulkan</h5>
                        <p>Kami dapat mengumpulkan Data Pribadi berikut:</p>
                        <ul>
                        <li>Nama lengkap,</li>
                        <li>Nomor identitas (KTP, SIM, atau identitas lainnya),</li>
                        <li>Alamat email,</li>
                        <li>Nomor telepon,</li>
                        <li>Alamat tempat tinggal,</li>
                        <li>Data pendidikan dan pekerjaan,</li>
                        <li>Data terkait pelatihan dan sertifikasi yang Anda ikuti,</li>
                        <li>Data lain yang relevan untuk keperluan administrasi pelatihan dan penerbitan sertifikat.</li>
                        </ul>
                        <p>Data dari komunikasi WhatsApp — bila Anda menghubungi kami atau kami menghubungi Anda melalui WhatsApp, kami memproses:</p>
                        <ul>
                        <li>Nomor WhatsApp, nama profil WhatsApp, dan pengenal akun yang diberikan WhatsApp;</li>
                        <li>Isi pesan yang Anda kirim dan yang kami kirim kepada Anda, termasuk lampiran (foto, dokumen, audio, video);</li>
                        <li>Informasi status pesan (terkirim, diterima, dibaca) dan waktu pesan;</li>
                        <li>Riwayat percakapan dengan nomor WhatsApp resmi kami, bila riwayat tersebut kami sinkronkan dari WhatsApp Business;</li>
                        <li>Catatan internal staf kami terkait penanganan pertanyaan atau keluhan Anda.</li>
                        </ul>
                        <p>Data teknis website dan aplikasi— alamat IP, jenis perangkat/peramban, dan cookie yang diperlukan agar situs dan aplikasi staf kami berfungsi dan aman.</p>
                        <h5 class="fw-bold">3. Dasar Hukum dan Tujuan Penggunaan Data Pribadi</h5>
                        <p>Kami memproses Data Pribadi berdasarkan: (a) persetujuan Anda; (b) pelaksanaan perjanjian pendaftaran pelatihan/sertifikasi; (c) kewajiban hukum (misalnya pelaporan ke instansi berwenang); dan/atau (d) kepentingan yang sah untuk menjaga keamanan dan mutu layanan, sesuai UU PDP.</p>
                        <p>Data Pribadi yang kami kumpulkan digunakan untuk:</p>
                        <ul>
                        <li>Keperluan administrasi pendaftaran pelatihan,</li>
                        <li>Pelaksanaan pelatihan dan penerbitan sertifikat,</li>
                        <li>Pengelolaan dan pelaporan ke instansi terkait (misalnya: LSP, BNSP, Dinas Ketenagakerjaan),</li>
                        <li>Komunikasi terkait informasi pelatihan, jadwal, dan layanan kami,</li>
                        <li>Menjawab pertanyaan, menangani keluhan, dan memberikan layanan pelanggan melalui WhatsApp,</li>
                        <li>Peningkatan mutu layanan,</li>
                        <li>Keperluan evaluasi internal dan pengembangan program pelatihan, serta</li>
                        <li>Menjaga keamanan sistem, mencegah penyalahgunaan, dan memenuhi kewajiban audit.</li>
                        </ul>
                        <p>Kami tidak menjual Data Pribadi Anda dan tidak menggunakan isi percakapan WhatsApp Anda untuk iklan pihak ketiga.</p>
                        <h5 class="fw-bold">4. Pihak Ketiga yang Memproses Data</h5>
                        <p>Kami hanya membagikan Data Pribadi kepada pihak berikut, sebatas yang diperlukan:</p>
                        <ul>
                        <li>Meta Platforms (WhatsApp Business Platform) — penyedia layanan WhatsApp yang mengirim dan menerima pesan antara Anda dan kami. Pemrosesan oleh Meta tunduk pada kebijakan Meta: https://www.whatsapp.com/legal/business-policy dan https://www.facebook.com/privacy/policy</li>
                        <li>Penyedia server/hosting tempat aplikasi TE One berjalan, berdasarkan perjanjian yang mewajibkan kerahasiaan.</li>
                        <li>Penyedia penyimpanan cadangan (backup) — salinan cadangan disimpan dalam keadaan terenkripsi, sehingga penyedia tidak dapat membaca isinya.</li>
                        <li>Instansi berwenang (LSP, BNSP, Dinas Ketenagakerjaan, atau aparat penegak hukum) bila diwajibkan peraturan.</li>
                        </ul>
                        <p>Data pribadi yang Anda isi digunakan Trilogika Edutama untuk memproses pendaftaran, pelatihan, dan sertifikasi Anda. Demi keamanan lebih serta meminimalisir kebocoran, data dapat diproses dan disimpan di luar Indonesia, yaitu di server kami di Malaysia dan di layanan penyimpanan Google, dengan akses terbatas dan salinan cadangan terenkripsi.</p>
                        <h5 class="fw-bold">5. Kerahasiaan dan Keamanan Data Pribadi</h5>
                        <p>Trilogika Edutama berkomitmen untuk menjaga kerahasiaan Data Pribadi Anda. Kami tidak akan membagikan, menjual, atau menyewakan Data Pribadi Anda kepada pihak ketiga tanpa persetujuan Anda, kecuali sebagaimana dijelaskan pada bagian 4 atau jika diwajibkan oleh hukum atau peraturan yang berlaku.</p>
                        <p>Kami menerapkan langkah-langkah keamanan teknis dan administratif untuk melindungi Data Pribadi Anda dari akses, penggunaan, atau pengungkapan yang tidak sah, antara lain: koneksi terenkripsi (HTTPS), autentikasi dua faktor untuk staf berwenang, pembatasan akses per channel dan per peran, pencatatan audit atas akses data, serta cadangan data yang terenkripsi.</p>
                        <h5 class="fw-bold">6. Jangka Waktu Penyimpanan Data</h5>
                        <p>Data Pribadi Anda akan disimpan selama masih diperlukan untuk keperluan pelatihan, sertifikasi, layanan pelanggan, dan pemenuhan kewajiban hukum, dengan ketentuan:</p>
                        <ul>
                        <li>Isi percakapan WhatsApp dan lampirannya: hingga 1 (satu) tahun sejak percakapan terakhir, kecuali diperlukan lebih lama untuk kewajiban hukum atau penyelesaian sengketa;</li>
                        <li>Data teknis mentah dari layanan WhatsApp: paling lama 30 (tiga puluh) hari;</li>
                        <li>Log teknis sistem: paling lama 90 (sembilan puluh) hari, tanpa isi percakapan;</li>
                        <li>Data pendaftaran, pelatihan, dan sertifikasi: selama diwajibkan oleh ketentuan lembaga sertifikasi dan peraturan yang berlaku;</li>
                        <li>Salinan cadangan terenkripsi: dihapus bergulir sesuai jadwal pencadangan.</li>
                        </ul>
                        <p>Apabila data tidak lagi diperlukan, kami akan menghapus atau memusnahkan data Anda dengan cara yang aman.</p>
                        <h5 class="fw-bold">7. Hak Anda sebagai Subjek Data</h5>
                        <p>Sesuai UU PDP, Anda berhak untuk:</p>
                        <ul>
                        <li>Mendapatkan informasi tentang pemrosesan Data Pribadi Anda;</li>
                        <li>Mengakses dan memperoleh salinan Data Pribadi Anda;</li>
                        <li>Memperbaiki data yang tidak akurat;</li>
                        <li>Meminta penghapusan atau pemusnahan Data Pribadi Anda;</li>
                        <li>Menarik kembali persetujuan yang telah diberikan;</li>
                        <li>Mengajukan keberatan atas pemrosesan tertentu; serta</li>
                        <li>Mengajukan pengaduan kepada otoritas yang berwenang.</li>
                        </ul>
                        <h5 class="fw-bold">8. Cara Meminta Akses atau Penghapusan Data</h5>
                        <ul>
                        <li>Kirim permintaan ke info@trilogikaedutama.id dengan subjek &quot;Permintaan Data Pribadi&quot;, atau melalui WhatsApp resmi kami di {{ phone_display() }} (HOTLINE).</li>
                        <li>Sebutkan: nama, nomor WhatsApp/telepon yang digunakan, dan jenis permintaan (akses, koreksi, atau penghapusan).</li>
                        <li>Kami dapat meminta verifikasi identitas untuk memastikan permintaan berasal dari pemilik data.</li>
                        <li>Kami akan menanggapi paling lambat 14 (empat belas) hari kerja sejak permintaan terverifikasi, dan memberi tahu Anda bila ada data yang wajib kami simpan karena ketentuan hukum.</li>
                        <li>Penghapusan di sistem kami tidak menghapus pesan yang tersimpan di perangkat WhatsApp Anda sendiri.</li>
                        </ul>
                        <h5 class="fw-bold">9. Perubahan Kebijakan Privasi</h5>
                        <p>Trilogika Edutama dapat mengubah atau memperbarui Kebijakan Privasi ini dari waktu ke waktu untuk menyesuaikan dengan peraturan terbaru atau kebutuhan layanan. Perubahan akan diinformasikan melalui website resmi atau media komunikasi resmi kami, dengan mencantumkan tanggal pembaruan di bagian atas halaman ini.</p>
                        <h5 class="fw-bold">10. Persetujuan Anda</h5>
                        <p>Dengan mendaftar program pelatihan atau sertifikasi, atau dengan menghubungi kami melalui WhatsApp, Anda menyatakan telah membaca dan memahami Kebijakan Privasi ini. Untuk pemrosesan yang memerlukan persetujuan, kami akan meminta persetujuan Anda secara jelas, dan Anda dapat menariknya kembali kapan saja melalui kontak pada bagian 11.</p>
                        <h5 class="fw-bold">11. Informasi Kontak</h5>
                        <p>Jika Anda memiliki pertanyaan, permintaan, atau pengaduan terkait Data Pribadi Anda, silakan menghubungi kami melalui: Trilogika Edutama Training Institute Alamat: Grha Trilogika, Jl. Ontoseno no. 47, Jambon 01/21, Trihanggo, Gamping, Sleman, DI Yogyakarta 55291 Email: info@trilogikaedutama.id Telepon/WhatsApp: {{ phone_display() }} Website: https://trilogikaedutama.id</p>
                        <h5 class="fw-bold">Disclaimer</h5>
                        <p>Kebijakan Privasi ini disusun untuk memberikan informasi yang jelas dan mudah dipahami oleh pengguna layanan kami. Jika terdapat perbedaan tafsir atau pertanyaan, Anda dapat menghubungi kontak resmi kami untuk mendapatkan penjelasan lebih lanjut.</p>
                    </div>
                </div>
            </div>


        </section><!-- /Starter Section Section -->

    </main>
@endsection
