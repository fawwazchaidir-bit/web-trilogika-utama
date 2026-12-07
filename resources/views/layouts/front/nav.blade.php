<header id="header" class="header d-flex align-items-center sticky-top">
    <div class="container-fluid container-xl position-relative d-flex align-items-center">

        <a href="{{ route('page.home') }}" class="logo d-flex align-items-center me-auto">
            <img src="{{ asset('newfront') }}/assets/img/logo.webp" alt="Logo Trilogika Edutama" width="50" height="50" decoding="async">
            {{-- Bukan <h1>: judul utama (h1) milik isi halaman, satu per halaman --}}
            <span class="sitename">Trilogika Edutama</span>
        </a>

        <nav id="navmenu" class="navmenu">
            <ul>
                <li><a href="{{ route('page.home') }}" class="">Beranda</a></li>
                <li class="dropdown"><a href="#features"><span>Profil</span>
                        <i class="bi bi-chevron-down toggle-dropdown"> </i></a>
                    <ul>
                        <li><a href="{{ route('page.profil-lembaga') }}">Profil Lembaga</a></li>
                        <li><a href="{{ route('page.history') }}">Sejarah Perusahaan</a></li>
                        <li><a href="{{ route('page.profil-pimpinan') }}">Pimpinan Perusahaan</a></li>
                        {{-- <li><a href="{{ route('page.visi-misi') }}">Visi dan Misi</a></li> --}}
                        
                    </ul>
                </li>
                <li class="dropdown"><a href="#features"><span>Program</span>
                        <i class="bi bi-chevron-down toggle-dropdown"> </i></a>
                    <ul>
                        <li><a href="{{ route('page.category.program', 'pelatihan-berbasis-kompetensi') }}">Pelatihan
                                Berbasis Kompetensi</a></li>
                        <li><a href="{{ route('page.category.program', 'webinar') }}">Seminar</a></li>
                        <li><a href="{{ route('page.kelas-alumni') }}">Alumni</a>
                        </li>
                        <li><a href="{{ route('page.kerja-sama') }}">Kerja Sama</a></li>
                    </ul>
                </li>
                <li><a href="{{ route('page.gallery') }}">Portofolio</a></li>
                <li><a href="{{ route('page.articles') }}">Artikel</a></li>
                <li><a href="{{ route('page.contact') }}">Kontak</a></li>

                <li class="dropdown"><a href="#features"><span>Bantuan</span> <i
                            class="bi bi-chevron-down toggle-dropdown"></i></a>
                    <ul>
                        <li><a href="{{ route('page.privacy_policy') }}">Kebijakan Privasi</a></li>
                        <li><a href="{{ route('page.how.to.register') }}">Cara Daftar</a></li>
                        <li><a href="{{ route('page.how.to.pay') }}">Cara Bayar</a></li>
                        
                    </ul>
                </li>
            </ul>
            <i class="mobile-nav-toggle d-xl-none bi bi-list"></i>
        </nav>

        @auth
            @if(auth()->user()->hasRole('alumni'))
                <a class="btn-getstarted" href="{{ route('alumni.dashboard') }}">Dashboard</a>
            @else
                <a class="btn-getstarted" href="{{ route('dashboard') }}">Dashboard</a>
            @endif
        @else
            <a class="btn-getstarted" href="{{ route('login') }}">Login</a>
        @endauth

    </div>
</header>
