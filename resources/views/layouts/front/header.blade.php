<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta content="width=device-width, initial-scale=1.0" name="viewport">
    {{-- Meta SEO per program, hanya bila $program memang sebuah Program (bukan variabel loop yang bocor); tanpa isian memakai nilai bawaan situs --}}
    @php($seoProgram = ($program ?? null) instanceof \App\Models\Program ? $program : null)
    <title>{{ !empty($seoProgram?->meta_title) ? $seoProgram->meta_title : config('app.name') }}</title>
    <meta name="description" content="{{ $seoProgram?->meta_description ?? '' }}">
    <meta name="keywords" content="{{ $seoProgram?->meta_keywords ?? '' }}">
    @yield('meta')

    <!-- Favicons -->
    <link href="{{ asset('') }}image/favicon.png" rel="icon">
    <link href="{{ asset('') }}image/favicon.png" rel="apple-touch-icon">

    <!-- Fonts -->
    {{-- <link href="https://fonts.googleapis.com" rel="preconnect">
    <link href="https://fonts.gstatic.com" rel="preconnect" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=Roboto:ital,wght@0,100;0,300;0,400;0,500;0,700;0,900;1,100;1,300;1,400;1,500;1,700;1,900&family=Inter:wght@100;200;300;400;500;600;700;800;900&family=Nunito:ital,wght@0,200;0,300;0,400;0,500;0,600;0,700;0,800;0,900;1,200;1,300;1,400;1,500;1,600;1,700;1,800;1,900&display=swap"
        rel="stylesheet"> --}}
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?
        family=Montserrat:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;0,900;
        1,300;1,400;1,500;1,600;1,700;1,800;1,900
        &family=Inter:wght@100;200;300;400;500;600;700;800;900
        &family=Roboto:ital,wght@0,300;0,400;0,500;0,700;0,900;1,300;1,400;1,500;1,700;1,900
        &display=swap"
        rel="stylesheet">

    <!-- Vendor CSS Files -->
    <link href="{{ asset('newfront') }}/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="{{ asset('newfront') }}/assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('newfront') }}/assets/vendor/aos/aos.css" rel="stylesheet">
    <link href="{{ asset('newfront') }}/assets/vendor/glightbox/css/glightbox.min.css" rel="stylesheet">
    <link href="{{ asset('newfront') }}/assets/vendor/swiper/swiper-bundle.min.css" rel="stylesheet">

    <!-- Main CSS File -->
    <link href="{{ asset('newfront') }}/assets/css/main.css" rel="stylesheet">
    @yield('style')

    <!-- Google tag (gtag.js) -->
    @if(config('services.google.ads_id'))
        <script async src="https://www.googletagmanager.com/gtag/js?id={{ config('services.google.ads_id') }}"></script>
        <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());

        gtag('config', '{{ config('services.google.ads_id') }}');
        </script>
    @endif

    <!-- Meta Pixel Tracking -->
    @include('components.tracking.meta-pixel', [
        'program' => $program ?? null,
        'metaPixelEvent' => $metaPixelEvent ?? null,
        'metaPixelData' => $metaPixelData ?? [],
    ])

    <!-- =======================================================
  * Template Name: QuickStart
  * Template URL: https://bootstrapmade.com/quickstart-bootstrap-startup-website-template/
  * Updated: Aug 07 2024 with Bootstrap v5.3.3
  * Author: BootstrapMade.com
  * License: https://bootstrapmade.com/license/
  ======================================================== -->

</head>

<body class="index-page">
