{{--
    Tombol aksi satu baris sinkron FMS, dipakai panel FMS di detail pesanan dan halaman daftar "Sinkron FMS".
    Variabel:
      $id                     id baris outbox (FmsOutbox)
      $boleh                  tombol yang boleh tampil (FmsPanel::boleh): kirim_ulang, bangun_ulang, email_ulang, tandai_selesai, perbaiki_email
      $disarankanBangunUlang  true bila alasan berhenti paling tertolong oleh "Bangun ulang & kirim"
      $adaPayload             data pengiriman sudah terbentuk (bila belum, hanya "Bangun ulang & kirim" yang berarti)
      $emailSudahTerkirim     email sudah pernah terkirim (kirim ulang email meminta konfirmasi)
      $kembali                'detail' atau 'daftar': ke mana admin dikembalikan sesudah aksi
    Tombol hanya kenyamanan: wewenang dijaga route, Form Request, dan FmsPenanganan. Semua nilai di-escape.
--}}
@php
    $bukaForm = (string) old('_baris') === (string) $id;
    $awalan = 'fms-'.$id;
    $galat = fn (string $kolom) => $bukaForm ? $errors->first($kolom) : '';
@endphp
<div class="d-flex flex-wrap gap-2" data-fms-aksi="{{ $id }}">
    @if ($boleh['kirim_ulang'])
        <form method="POST" class="d-inline" data-cegah-ganda action="{{ route('admin.fms.kirim-ulang', $id) }}">
            @csrf
            <input type="hidden" name="_baris" value="{{ $id }}">
            <input type="hidden" name="kembali" value="{{ $kembali }}">
            <button type="submit" class="btn btn-primary btn-sm" data-aksi-fms="kirim-ulang"
                title="Kirim ulang ke FMS dengan kunci baru memakai data yang sama persis.">Kirim ulang</button>
        </form>
    @endif
    @if ($boleh['bangun_ulang'])
        <form method="POST" class="d-inline" data-cegah-ganda action="{{ route('admin.fms.bangun-ulang', $id) }}">
            @csrf
            <input type="hidden" name="_baris" value="{{ $id }}">
            <input type="hidden" name="kembali" value="{{ $kembali }}">
            <button type="submit" class="btn {{ $disarankanBangunUlang || ! $adaPayload ? 'btn-primary' : 'btn-outline-primary' }} btn-sm" data-aksi-fms="bangun-ulang"
                title="Bangun ulang data pengiriman dari data pesanan terkini (setelah email, jadwal, atau harga diperbaiki), lalu kirim dengan kunci baru.">Bangun ulang &amp; kirim</button>
        </form>
    @endif
    @if ($boleh['email_ulang'])
        <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="collapse" data-aksi-fms="email-ulang"
            data-bs-target="#{{ $awalan }}-email-ulang" aria-expanded="{{ $bukaForm && $errors->has('konfirmasi') ? 'true' : 'false' }}" aria-controls="{{ $awalan }}-email-ulang">
            Kirim ulang email
        </button>
    @endif
    @if ($boleh['perbaiki_email'])
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-aksi-fms="perbaiki-email"
            data-bs-target="#{{ $awalan }}-perbaiki-email" aria-expanded="{{ $bukaForm && $errors->has('email') ? 'true' : 'false' }}" aria-controls="{{ $awalan }}-perbaiki-email">
            Perbaiki email peserta
        </button>
    @endif
    @if ($boleh['tandai_selesai'])
        <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="collapse" data-aksi-fms="tandai-selesai"
            data-bs-target="#{{ $awalan }}-selesai" aria-expanded="{{ $bukaForm && $errors->has('alasan') ? 'true' : 'false' }}" aria-controls="{{ $awalan }}-selesai">
            Tandai ditangani manual
        </button>
    @endif
</div>

{{-- Formulir selebar kartu di bawah baris tombol; dibuka ulang bila kiriman terakhir ditolak. --}}
@if ($boleh['email_ulang'])
    <div class="collapse mt-3 {{ $bukaForm && $errors->has('konfirmasi') ? 'show' : '' }}" id="{{ $awalan }}-email-ulang">
        <form method="POST" class="bg-light-subtle border rounded p-3" data-cegah-ganda data-form-fms="email-ulang" action="{{ route('admin.fms.email-ulang', $id) }}">
            @csrf
            <input type="hidden" name="_baris" value="{{ $id }}">
            <input type="hidden" name="kembali" value="{{ $kembali }}">
            <p class="small mb-2">Email invoice atau kwitansi (PDF terbaru dari FMS) akan dikirim ke email peserta yang tersimpan di pesanan ini pada putaran berikutnya (maksimal satu menit).</p>
            @if ($emailSudahTerkirim)
                <div class="form-check mb-2">
                    <input class="form-check-input @if ($galat('konfirmasi')) is-invalid @endif" type="checkbox" name="konfirmasi" value="1" id="{{ $awalan }}-konfirmasi" required>
                    <label class="form-check-label" for="{{ $awalan }}-konfirmasi">
                        Email ini sudah pernah terkirim ke peserta. Saya yakin ingin mengirimnya sekali lagi.
                    </label>
                    @if ($galat('konfirmasi'))<div class="invalid-feedback d-block">{{ $galat('konfirmasi') }}</div>@endif
                </div>
            @endif
            <button type="submit" class="btn btn-primary btn-sm">Kirim ulang email</button>
        </form>
    </div>
@endif
@if ($boleh['perbaiki_email'])
    <div class="collapse mt-3 {{ $bukaForm && $errors->has('email') ? 'show' : '' }}" id="{{ $awalan }}-perbaiki-email">
        <form method="POST" class="bg-light-subtle border rounded p-3" data-cegah-ganda data-form-fms="perbaiki-email" action="{{ route('admin.fms.perbaiki-email', $id) }}">
            @csrf
            <input type="hidden" name="_baris" value="{{ $id }}">
            <input type="hidden" name="kembali" value="{{ $kembali }}">
            <p class="small mb-2">Mengubah email pada pesanan ini saja (akun alumni atau LMS yang sudah dibuat tidak ikut berubah). Tercatat di Log Aktivitas. Sesudahnya pilih
                <strong>Bangun ulang &amp; kirim</strong> (bila pengiriman ke FMS macet karena email) atau <strong>Kirim ulang email</strong> (bila email ke peserta yang macet).</p>
            <label for="{{ $awalan }}-email" class="form-label">Email peserta yang benar <span class="text-danger">*</span></label>
            <input type="email" name="email" id="{{ $awalan }}-email" maxlength="200" required autocomplete="off"
                class="form-control @if ($galat('email')) is-invalid @endif" value="{{ $bukaForm ? old('email') : '' }}">
            @if ($galat('email'))<div class="invalid-feedback">{{ $galat('email') }}</div>@endif
            <div class="mt-3 text-end">
                <button type="submit" class="btn btn-primary btn-sm">Simpan email</button>
            </div>
        </form>
    </div>
@endif
@if ($boleh['tandai_selesai'])
    <div class="collapse mt-3 {{ $bukaForm && $errors->has('alasan') ? 'show' : '' }}" id="{{ $awalan }}-selesai">
        <form method="POST" class="bg-light-subtle border border-danger-subtle rounded p-3" data-cegah-ganda data-form-fms="tandai-selesai" action="{{ route('admin.fms.selesai', $id) }}">
            @csrf
            <input type="hidden" name="_baris" value="{{ $id }}">
            <input type="hidden" name="kembali" value="{{ $kembali }}">
            <p class="small mb-2">Pakai ini bila masalahnya sudah Anda selesaikan di luar jalur otomatis (mis. Finance mencatatnya manual di FMS).
                Baris keluar dari daftar kerja. Tidak ada uang atau invoice yang berubah.</p>
            {{-- K-W4: satu kalimat, sengaja tanpa tombol "Buka kembali" (keputusan pemilik). Isinya hanya yang benar di kedua tahap
                 (sinkron menjadi DISMISSED, email menjadi DILEWATI): penandaan tidak bisa dicabut dan pengiriman otomatis berhenti. --}}
            <p class="small fw-semibold text-danger mb-2" role="note" data-fms-selesai-peringatan>
                <i class="bi bi-exclamation-triangle me-1"></i>Tindakan ini tidak bisa dibatalkan: pengiriman otomatis untuk baris ini dihentikan dan penandaan ini tidak bisa dicabut.</p>
            <label for="{{ $awalan }}-alasan" class="form-label">Alasan <span class="text-danger">*</span></label>
            <textarea name="alasan" id="{{ $awalan }}-alasan" rows="2" minlength="5" maxlength="500" required
                class="form-control @if ($galat('alasan')) is-invalid @endif"
                placeholder="mis. Finance sudah mencatat pembayaran ini manual di FMS">{{ $bukaForm ? old('alasan') : '' }}</textarea>
            @if ($galat('alasan'))<div class="invalid-feedback">{{ $galat('alasan') }}</div>@endif
            <div class="mt-3 text-end">
                <button type="submit" class="btn btn-danger btn-sm">Tandai ditangani manual</button>
            </div>
        </form>
    </div>
@endif
@if ($bukaForm && $errors->has('fms'))
    <div class="alert alert-danger mt-3 mb-0" role="alert" data-error-fms>
        <i class="bi bi-x-circle me-1"></i> {{ $errors->first('fms') }}
    </div>
@endif
