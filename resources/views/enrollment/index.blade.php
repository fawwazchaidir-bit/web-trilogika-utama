@extends('layouts.admin.main')

@section('content')
<div class="card shadow-sm">
    <div class="card-header">
        <h4 class="card-title mb-0">LMS Enrollment</h4>
        <p class="text-muted small mb-0">Daftar pembayaran sukses untuk course LMS. Klik "Enroll" untuk mendaftarkan ke LMS.</p>
    </div>
    <div class="card-body">
        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                {{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        @if (session('credentials'))
            {{--
                Kredensial LMS: password dibuat/dikelola sistem LMS dan harus sampai ke peserta, jadi tetap tampil,
                tetapi TERSAMAR secara bawaan (tombol mata untuk melihat) dan tidak pernah sebagai teks polos.
                Flash sesi: hanya hidup untuk SATU permintaan ini; muat ulang halaman = hilang.
            --}}
            <style>
                /* Isian password berada di pembungkus komponen, bukan anak langsung input-group: ratakan sudut & lebarnya */
                .cred-secret { flex: 1 1 auto; width: 1%; min-width: 0; }
                .cred-secret input { border-radius: 0; }
            </style>
            <div class="alert alert-info" role="alert">
                <h5 class="alert-heading"><i class="bi bi-key-fill me-2"></i>Kredensial User Baru</h5>
                <p class="mb-2">Silakan berikan informasi login berikut kepada user. Password tersamar; klik ikon mata untuk melihatnya, atau gunakan Copy.</p>
                <div class="row g-2">
                    <div class="col-md-6">
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                            <input type="text" class="form-control" id="cred-email" value="{{ data_get(session('credentials'), 'email') }}" readonly>
                            <button class="btn btn-outline-primary" type="button" onclick="copyToClipboard('cred-email', this)">
                                <i class="bi bi-clipboard"></i> Copy
                            </button>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-lock"></i></span>
                            <x-password-input variant="bootstrap" wrapper-class="cred-secret" id="cred-password"
                                :secret="(string) data_get(session('credentials'), 'password')" autocomplete="off" />
                            <button class="btn btn-outline-primary" type="button" onclick="copyToClipboard('cred-password', this)">
                                <i class="bi bi-clipboard"></i> Copy
                            </button>
                        </div>
                    </div>
                </div>
                <hr>
                <button class="btn btn-sm btn-primary" type="button" onclick="copyAllCredentials()">
                    <i class="bi bi-clipboard-check me-1"></i> Copy Semua
                </button>
            </div>

            <script>
                function copyToClipboard(elementId, btn) {
                    const input = document.getElementById(elementId);
                    navigator.clipboard.writeText(input.value).then(() => {
                        btn.innerHTML = '<i class="bi bi-check-lg"></i> Copied!';
                        btn.classList.remove('btn-outline-primary');
                        btn.classList.add('btn-success');
                        setTimeout(() => {
                            btn.innerHTML = '<i class="bi bi-clipboard"></i> Copy';
                            btn.classList.remove('btn-success');
                            btn.classList.add('btn-outline-primary');
                        }, 2000);
                    });
                }

                // Hanya menyalin ke clipboard atas permintaan admin; teksnya tidak pernah ditampilkan di layar.
                function copyAllCredentials() {
                    const email = document.getElementById('cred-email').value;
                    const sandi = document.getElementById('cred-password').value;
                    const loginUrl = @js($lmsLoginUrl);
                    const text = 'Email: ' + email + '\nPassword: ' + sandi + (loginUrl ? '\n\nSilakan login di: ' + loginUrl : '');
                    navigator.clipboard.writeText(text).then(() => {
                        alert('Kredensial berhasil dicopy!');
                    });
                }
            </script>
        @endif

        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                {{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        <div class="table-responsive">
            <table class="table table-hover table-striped">
                <thead class="table-light">
                    <tr>
                        <th>Tanggal</th>
                        <th>Nama</th>
                        <th>Email</th>
                        <th>Program</th>
                        <th>Jumlah</th>
                        <th>Status Enroll</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($payments as $payment)
                        <tr>
                            <td>{{ $payment->created_at->format('d M Y') }}</td>
                            <td>{{ $payment->nama }}</td>
                            <td>{{ $payment->email }}</td>
                            <td>{{ $payment->program->title ?? 'N/A' }}</td>
                            <td>Rp {{ number_format($payment->total ?? 0, 0, ',', '.') }}</td>
                            <td>
                                @if ($payment->lms_enrolled_at)
                                    <span class="badge bg-success">Enrolled</span>
                                    <small class="d-block text-muted">{{ \Carbon\Carbon::parse($payment->lms_enrolled_at)->format('d M Y H:i') }}</small>
                                @else
                                    <span class="badge bg-warning text-dark">Pending</span>
                                @endif
                            </td>
                            <td>
                                @if (!$payment->lms_enrolled_at)
                                    <form action="{{ route('admin.enrollment.store') }}" method="POST" class="d-inline">
                                        @csrf
                                        <input type="hidden" name="payment_id" value="{{ $payment->id }}">
                                        <button type="submit" class="btn btn-sm btn-primary" onclick="return confirm('Enroll {{ $payment->nama }} ke LMS?')">
                                            <i class="bi bi-person-plus-fill me-1"></i> Enroll
                                        </button>
                                    </form>
                                @else
                                    <form action="{{ route('admin.enrollment.reset-password') }}" method="POST" class="d-inline">
                                        @csrf
                                        <input type="hidden" name="email" value="{{ $payment->email }}">
                                        <button type="submit" class="btn btn-sm btn-warning" onclick="return confirm('Reset password untuk {{ $payment->email }}?')">
                                            <i class="bi bi-key-fill me-1"></i> Reset Password
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">
                                <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                                Tidak ada pembayaran sukses untuk course LMS.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="d-flex justify-content-center mt-3">
            {{ $payments->links() }}
        </div>
    </div>
</div>
@endsection
