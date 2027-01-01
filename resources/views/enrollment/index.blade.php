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

        @if ($lmsLoginUrl)
            {{-- Alamat login LMS untuk peserta. Password tidak pernah ditampilkan di sini: LMS mengirim sendiri email "Atur password". --}}
            <div class="alert alert-light-info d-flex flex-wrap align-items-center justify-content-between gap-2" role="note">
                <div>
                    <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>
                    Alamat login LMS untuk peserta: <code>{{ $lmsLoginUrl }}</code>
                </div>
                {{-- aria-label memuat teks yang tampak ("Copy") dan menyebut apa yang disalin; hasilnya diumumkan lewat #salin-status. --}}
                <button type="button" class="btn btn-sm btn-outline-primary" data-salin="{{ $lmsLoginUrl }}" aria-label="Copy alamat login LMS">
                    <i class="bi bi-clipboard" aria-hidden="true"></i> <span data-salin-label>Copy</span>
                </button>
            </div>
        @endif

        {{-- Pembaca layar: hasil salin ("Tersalin!" atau "Gagal menyalin") diumumkan di sini; label tombol saja tidak diumumkan. --}}
        <div id="salin-status" class="visually-hidden" role="status" aria-live="polite"></div>

        {{-- Tempat teks tampil bila peramban menolak menyalin otomatis (mis. halaman bukan HTTPS): pilih lalu salin manual. --}}
        <div id="salin-manual" class="mb-3" hidden>
            <label for="salin-manual-teks" class="form-label small text-muted">Peramban tidak mengizinkan salin otomatis. Teks sudah terpilih, tekan Ctrl+C untuk menyalin.</label>
            <textarea id="salin-manual-teks" class="form-control" rows="5" readonly></textarea>
        </div>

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
                                <div class="d-flex flex-wrap gap-1">
                                    @if (!$payment->lms_enrolled_at)
                                        <form action="{{ route('admin.enrollment.store') }}" method="POST" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="payment_id" value="{{ $payment->id }}">
                                            <button type="submit" class="btn btn-sm btn-primary" onclick="return confirm(@js('Enroll '.$payment->nama.' ke LMS?'))">
                                                <i class="bi bi-person-plus-fill me-1"></i> Enroll
                                            </button>
                                        </form>
                                    @else
                                        <form action="{{ route('admin.enrollment.reset-password') }}" method="POST" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="email" value="{{ $payment->email }}">
                                            <button type="submit" class="btn btn-sm btn-warning" onclick="return confirm(@js('Reset password untuk '.$payment->email.'?'))">
                                                <i class="bi bi-key-fill me-1"></i> Reset Password
                                            </button>
                                        </form>
                                        {{-- Pesan siap kirim ke peserta, TANPA password; dibangun di server, nilainya di-escape sebagai atribut data. --}}
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-salin="{{ \App\Services\LmsService::pesanUntukPeserta((string) $payment->nama, (string) $payment->email, $lmsLoginUrl) }}">
                                            <i class="bi bi-clipboard" aria-hidden="true"></i> <span data-salin-label>Copy Pesan untuk Peserta</span>
                                        </button>
                                    @endif
                                </div>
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

@section('script')
    {{-- Satu penangan klik untuk semua tombol [data-salin]. Teks yang disalin dibaca dari atribut data yang sudah di-escape Blade, tidak pernah disisipkan ke string JS. --}}
    <script>
        (function () {
            var kotakManual = document.getElementById('salin-manual');
            var teksManual = document.getElementById('salin-manual-teks');
            var statusSalin = document.getElementById('salin-status');

            // Cadangan untuk peramban/konteks tanpa navigator.clipboard (mis. halaman bukan HTTPS): textarea sementara + execCommand.
            function salinLewatTextarea(teks) {
                var t = document.createElement('textarea');
                t.value = teks;
                t.setAttribute('readonly', '');
                t.style.position = 'fixed';
                t.style.top = '0';
                t.style.left = '0';
                t.style.opacity = '0';
                document.body.appendChild(t);
                t.select();
                t.setSelectionRange(0, teks.length);
                var ok = false;
                try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
                document.body.removeChild(t);
                return ok;
            }

            function salin(teks) {
                if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
                    return navigator.clipboard.writeText(teks).then(function () { return true; }, function () { return salinLewatTextarea(teks); });
                }
                return Promise.resolve(salinLewatTextarea(teks));
            }

            function umpanBalik(tombol, ok) {
                var label = tombol.querySelector('[data-salin-label]');
                if (!label) { return; }
                if (tombol.dataset.labelAwal === undefined) { tombol.dataset.labelAwal = label.textContent; }
                label.textContent = ok ? 'Tersalin!' : 'Gagal menyalin';
                if (statusSalin) { statusSalin.textContent = label.textContent; }
                tombol.classList.toggle('btn-success', ok);
                tombol.classList.toggle('btn-danger', !ok);
                setTimeout(function () {
                    label.textContent = tombol.dataset.labelAwal;
                    // Dikosongkan supaya hasil salin berikutnya dengan teks sama tetap diumumkan.
                    if (statusSalin) { statusSalin.textContent = ''; }
                    tombol.classList.remove('btn-success', 'btn-danger');
                }, 2000);
            }

            document.addEventListener('click', function (e) {
                var tombol = e.target.closest('[data-salin]');
                if (!tombol) { return; }
                e.preventDefault();
                var teks = tombol.getAttribute('data-salin');
                salin(teks).then(function (ok) {
                    umpanBalik(tombol, ok);
                    if (!ok && kotakManual && teksManual) {
                        teksManual.value = teks;
                        kotakManual.hidden = false;
                        teksManual.focus();
                        teksManual.select();
                    } else if (ok && kotakManual) {
                        kotakManual.hidden = true;
                    }
                });
            });
        })();
    </script>
@endsection
