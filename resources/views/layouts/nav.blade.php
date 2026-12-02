<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Trilogika Edutama</title>
    <style>
        /* Default text color (white) */
        .logo-text {
            color: white;
            transition: color 0.3s ease;
            z-index: 10;
            /* Memastikan teks di atas elemen lain */
            position: relative;
            /* Diperlukan untuk z-index */
        }

        /* Text color on scroll (black) */
        .scrolled .logo-text {
            color: black;
        }

        .scroll-to-section {
            text-align: center;
            /* atau atur sesuai tata letak menu */
            display: inline-block;
        }

        /* For screens up to 600px wide */
        @media only screen and (max-width: 600px) {
            .logo-text {
                color: black;
                /* Black text for mobile */
                z-index: 10;
                /* Ensure it stays above other elements */
            }
        }

        /* For screens up to 400px wide */
        @media only screen and (max-width: 400px) {
            .logo-text {
                font-size: 11px;
                color: white;
                /* Tetap terlihat di layar kecil */
                z-index: 10;
                /* Ensure it stays above other elements */
            }
        }
    </style>
</head>

<body>
    <nav class="main-nav">
        <!-- ***** Logo Start ***** -->
        <a href="{{ route('page.home') }}" class="logo" style="font-size: 16px;">
            <img src="{{ asset('front/assets/images/lpk.svg') }}" alt="" style="width: 60px;">
            <span class="logo-text">Trilogika Edutama</span>
        </a>
        <!-- ***** Logo End ***** -->
        <!-- ***** Menu Start ***** -->
        <ul class="nav">
            <li class="scroll-to-section"><a href="/">Home</a></li>

            <li class="{{ request()->segment(1) ? '' : 'scroll-to-section' }}"><a
                    href="{{ route('page.programs') }}">Program</a></li>
            <li class="{{ request()->segment(1) == 'articles' ? '' : 'scroll-to-section' }}">
                <a href="/articles">Artikel</a>
            </li>
            <li class="{{ request()->segment(1) ? '' : '' }}"><a href="{{ route('page.contact') }}">Kontak</a></li>
            {{-- <li class="has-sub">
                <a href="javascript:void(0)">Privacy Policy</a>
                <ul class="sub-menu" style="list-style: none; width:300px;">

                    <li class="{{request()->segment(1) ? '': ''}}"><a href="{{ route("page.privacy_policy") }}">Privacy Policy</a></li>
                    <li class="{{request()->segment(1) ? '': ''}}"><a href="{{ route("page.delivery_policy") }}">Delivery Policy</a></li>
                    <li class="{{request()->segment(1) ? '': ''}}"><a href="{{ route("page.refund_policy")}}">Refund Policy</a></li>

                </ul>
            </li> --}}
        </ul>
        <a class="menu-trigger">
            <span>Menu</span>
        </a>
        <!-- ***** Menu End ***** -->
    </nav>

    <script>
        // Add scroll event listener
        window.addEventListener('scroll', function() {
            // Get the navigation bar
            var nav = document.querySelector('.main-nav');
            // Toggle the 'scrolled' class based on the scroll position
            if (window.scrollY > 0) {
                nav.classList.add('scrolled');
            } else {
                nav.classList.remove('scrolled');
            }
        });
    </script>
</body>

</html>
