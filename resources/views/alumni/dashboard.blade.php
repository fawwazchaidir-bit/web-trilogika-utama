@extends('alumni.layout')

@section('title', 'Dashboard')

@section('style')
    <style>
        .referral-box {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-radius: 16px;
            padding: 2rem;
            color: white;
            text-align: center;
        }

        .referral-box .code {
            font-size: 2.5rem;
            font-weight: bold;
            letter-spacing: 4px;
            background: rgba(255, 255, 255, 0.2);
            padding: 1rem 2rem;
            border-radius: 12px;
            margin: 1rem 0;
            display: inline-block;
        }

        .share-buttons {
            display: flex;
            gap: 0.5rem;
            justify-content: center;
            flex-wrap: wrap;
            margin-top: 1rem;
        }

        .share-buttons .btn {
            border-radius: 50px;
            padding: 0.5rem 1.5rem;
        }

        .stat-card {
            border-radius: 12px;
            padding: 1.5rem;
            color: white;
            height: 100%;
        }

        .stat-card.bg-gradient-primary {
            background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
        }

        .stat-card.bg-gradient-success {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        }

        .stat-card.bg-gradient-info {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        }

        .no-referral-box {
            background: #f8f9fa;
            border-radius: 12px;
            padding: 2rem;
            text-align: center;
        }
    </style>
@endsection

@section('content')
    <h4 class="mb-4">Selamat Datang, {{ $user->name }}!</h4>

    {{-- Flash Messages --}}
    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle me-2"></i>{{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-x-circle me-2"></i>{{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    {{-- Referral Code Section --}}
    <div class="card mb-4">
        <div class="card-body p-0">
            @if($referralCode)
                {{-- Has referral code - READ ONLY --}}
                <div class="referral-box">
                    <h5 class="mb-1 opacity-75">Kode Referral Anda</h5>
                    <div class="code" id="referralCode">{{ $referralCode->code }}</div>
                    <p class="mb-2">
                        <span class="badge bg-warning text-black">
                            {{ $referralCode->is_percentage ? $referralCode->value . '% Cashback' : 'Rp ' . number_format($referralCode->value, 0, ',', '.') . ' Cashback' }}
                        </span>
                        @if($referralCode->is_active)
                            <span class="badge bg-success ms-1">Aktif</span>
                        @else
                            <span class="badge bg-secondary ms-1">Nonaktif</span>
                        @endif
                    </p>

                    <div class="share-buttons">
                        <button class="btn btn-light" onclick="copyCode()">
                            <i class="bi bi-clipboard"></i> Salin
                        </button>
                        <a href="https://wa.me/?text={{ urlencode('Daftar program di Trilogika Edutama dengan kode referral saya: ' . $referralCode->code . ' dan dapatkan cashback! ' . url('/')) }}"
                            target="_blank" class="btn btn-success">
                            <i class="bi bi-whatsapp"></i> WhatsApp
                        </a>
                        <a href="https://t.me/share/url?url={{ urlencode(url('/')) }}&text={{ urlencode('Daftar program di Trilogika Edutama dengan kode referral saya: ' . $referralCode->code . ' dan dapatkan cashback!') }}"
                            target="_blank" class="btn btn-info">
                            <i class="bi bi-telegram"></i> Telegram
                        </a>
                    </div>

                    <div class="mt-3">
                        <small class="opacity-75"><i class="bi bi-info-circle me-1"></i>Kode ini dikelola oleh Admin</small>
                    </div>
                </div>
            @else
                {{-- No referral code yet --}}
                <div class="no-referral-box">
                    <i class="bi bi-hourglass display-4 text-muted mb-3"></i>
                    <h5>Belum Ada Kode Referral</h5>
                    <p class="text-muted mb-0">Admin akan membuatkan kode referral untuk Anda. Silakan tunggu atau hubungi admin untuk informasi lebih lanjut.</p>
                </div>
            @endif
        </div>
    </div>

    {{-- Stats Cards --}}
    <div class="row mb-4">
        <div class="col-md-4 mb-3">
            <div class="stat-card bg-gradient-primary">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="mb-1 opacity-75">Total Penggunaan</h6>
                        <h2 class="mb-0">{{ $totalUsage }}</h2>
                    </div>
                    <i class="bi bi-people fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="stat-card bg-gradient-success">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="mb-1 opacity-75">Total Cashback</h6>
                        <h2 class="mb-0">Rp {{ number_format($totalCashback, 0, ',', '.') }}</h2>
                    </div>
                    <i class="bi bi-wallet2 fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="stat-card bg-gradient-info">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="mb-1 opacity-75">Transaksi Terbaru</h6>
                        <h2 class="mb-0">{{ $recentTransactions->count() }}</h2>
                    </div>
                    <i class="bi bi-receipt fs-1 opacity-50"></i>
                </div>
            </div>
        </div>
    </div>

    {{-- Recent Transactions --}}
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Riwayat Penggunaan Kode</h5>
        </div>
        <div class="card-body">
            @if($recentTransactions->count() > 0)
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th>Program</th>
                                <th>Cashback</th>
                                <th>Status Pembayaran</th>
                                <th>Status Cashback</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($recentTransactions as $tx)
                                <tr>
                                    <td>{{ $tx->created_at->format('d M Y') }}</td>
                                    <td>{{ $tx->program->title ?? '-' }}</td>
                                    <td><span class="text-success fw-bold">Rp
                                            {{ number_format($tx->cashback_amount, 0, ',', '.') }}</span></td>
                                    <td>
                                        @if(in_array($tx->status, ['paid_full', 'full'], true))
                                            <span class="badge bg-success">Lunas</span>
                                        @else
                                            <span class="badge bg-info">DP</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($tx->cashback_transferred)
                                            <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Sudah Cair</span>
                                        @else
                                            <span class="badge bg-secondary"><i class="bi bi-clock-history me-1"></i>Menunggu Cair</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="text-center py-5">
                    <i class="bi bi-inbox display-4 text-muted"></i>
                    <p class="text-muted mt-3">Belum ada yang menggunakan kode referral Anda.</p>
                    @if($referralCode)
                        <p class="text-muted small">Bagikan kode Anda ke teman-teman untuk mulai mendapatkan cashback!</p>
                    @endif
                </div>
            @endif
        </div>
    </div>
@endsection

@section('script')
    <script>
        function copyCode() {
            const code = document.getElementById('referralCode').innerText;
            navigator.clipboard.writeText(code).then(() => {
                // Change button text temporarily
                const btn = event.target.closest('button');
                const originalHTML = btn.innerHTML;
                btn.innerHTML = '<i class="bi bi-check"></i> Tersalin!';
                btn.classList.remove('btn-light');
                btn.classList.add('btn-success');
                setTimeout(() => {
                    btn.innerHTML = originalHTML;
                    btn.classList.remove('btn-success');
                    btn.classList.add('btn-light');
                }, 2000);
            });
        }
    </script>
@endsection