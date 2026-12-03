<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Alumni Dashboard') - Trilogika Edutama</title>

    <link rel="stylesheet" href="{{asset('mazer')}}/assets/css/main/app.css">
    <link rel="stylesheet" href="{{asset('mazer')}}/assets/css/main/app-dark.css">
    <link rel="shortcut icon" href="{{asset('mazer')}}/assets/images/logo/favicon.png" type="image/png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="{{asset('mazer')}}/assets/css/shared/iconly.css">
    
    <style>
        .alumni-sidebar {
            background: linear-gradient(180deg, #435ebe 0%, #3548a8 100%);
            min-height: 100vh;
            padding: 1rem;
        }
        .alumni-sidebar .brand {
            color: white;
            font-size: 1.5rem;
            font-weight: bold;
            margin-bottom: 2rem;
            display: block;
            text-decoration: none;
        }
        .alumni-sidebar .nav-link {
            color: rgba(255,255,255,0.8);
            padding: 0.75rem 1rem;
            border-radius: 8px;
            margin-bottom: 0.25rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            text-decoration: none;
        }
        .alumni-sidebar .nav-link:hover,
        .alumni-sidebar .nav-link.active {
            background: rgba(255,255,255,0.15);
            color: white;
        }
        .alumni-sidebar .nav-link i {
            width: 20px;
            text-align: center;
        }
        .stat-card {
            border-radius: 12px;
            padding: 1.5rem;
            color: white;
        }
        .stat-card.bg-gradient-primary {
            background: linear-gradient(135deg, #435ebe 0%, #3548a8 100%);
        }
        .stat-card.bg-gradient-success {
            background: linear-gradient(135deg, #198754 0%, #157347 100%);
        }
        .referral-code-display {
            background: #f8f9fa;
            border: 2px dashed #435ebe;
            border-radius: 12px;
            padding: 1.5rem;
            text-align: center;
        }
        .referral-code-display .code {
            font-size: 2rem;
            font-weight: bold;
            color: #435ebe;
            letter-spacing: 2px;
        }
    </style>
    @yield('style')
</head>

<body>
    <div id="app">
        <div class="row g-0">
            {{-- Sidebar --}}
            <div class="col-md-3 col-lg-2">
                <div class="alumni-sidebar">
                    <a href="{{ route('alumni.dashboard') }}" class="brand">
                        <i class="fas fa-graduation-cap"></i> Alumni
                    </a>
                    
                    <nav>
                        <a href="{{ route('alumni.dashboard') }}" class="nav-link {{ request()->routeIs('alumni.dashboard') ? 'active' : '' }}">
                            <i class="fas fa-home"></i> Dashboard
                        </a>
                        <a href="{{ route('alumni.settings') }}" class="nav-link {{ request()->routeIs('alumni.settings') ? 'active' : '' }}">
                            <i class="fas fa-cog"></i> Pengaturan
                        </a>
                        <hr style="border-color: rgba(255,255,255,0.2);">
                        <form action="{{ route('logout') }}" method="POST" class="d-inline">
                            @csrf
                            <button type="submit" class="nav-link w-100 border-0 bg-transparent text-start">
                                <i class="fas fa-sign-out-alt"></i> Keluar
                            </button>
                        </form>
                    </nav>
                </div>
            </div>
            
            {{-- Main Content --}}
            <div class="col-md-9 col-lg-10">
                <div class="p-4">
                    {{-- Flash Messages --}}
                    @if(session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    @endif
                    
                    @if($errors->any())
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <ul class="mb-0">
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    @endif
                    
                    @include('partials.flash-akun-google')
                    @yield('content')
                </div>
            </div>
        </div>
    </div>

    <script src="{{asset('mazer')}}/assets/js/bootstrap.js"></script>
    <script src="{{asset('mazer')}}/assets/js/app.js"></script>
    @yield('script')
</body>
</html>
