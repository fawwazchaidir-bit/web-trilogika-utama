{{--
    Halaman "Perlu Rekonsiliasi" (super-admin). Variabel: $daftar (paginator PembayaranPesanan; relasi pesanan dan program
    sudah di-eager-load). Semua nilai dari database di-escape ({{ }}). Tombol hanya kenyamanan: hak akses dijaga middleware
    route dan Form Request, dan seluruh penulisan lewat PembayaranService.
--}}
@extends('layouts.admin.main')
@section('content')
    @php
        $rp = fn ($nilai) => \App\Support\Rupiah::format($nilai);
        $hariIni = now()->toDateString();
    @endphp
    <div class="row justify-content-center">
        <div class="col-md-12">
            @include('pesan_program.partials.flash-pembayaran', ['denganSukses' => true])
            @include('pesan_program.partials.error-pembayaran', ['kunci' => ['pembayaran', 'pesanan']])

            <div class="card">
                <div class="card-header">
                    <h3>Perlu Rekonsiliasi</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <p class="text-muted mb-0">
                        Pembayaran hasil backfill yang nominal atau tanggalnya tidak bisa dipastikan dari data lama
                        (misalnya pesanan yang dulu DP lalu diubah menjadi Full: tanggal pelunasan hanya diperkirakan dari
                        tanggal pesanan terakhir diubah). Periksa tiap baris: pilih <strong>Konfirmasi</strong> bila tanggal
                        dan nominalnya sudah benar, atau <strong>Ubah tanggal/nominal</strong> beserta alasannya. Mengubah
                        tanggal memindahkan omzet ke bulan yang benar. Pada baris pelunasan, bila pesanan itu sebenarnya sudah
                        lunas sejak awal dan yang berubah hanya harga program (naik), pilih
                        <strong>Bukan pelunasan (harga program naik)</strong>. Semua tindakan tercatat di Log Aktivitas.
                    </p>
                </div>
                <div class="card-body">
                    @if ($daftar->total() === 0)
                        <div class="alert alert-success mb-0" role="status" data-rekonsiliasi-kosong>
                            <i class="bi bi-check-circle me-1"></i>
                            Tidak ada pembayaran yang perlu direkonsiliasi. Backfill tuntas.
                        </div>
                    @else
                        <p class="mb-3">
                            Menunggu rekonsiliasi: <strong data-total-rekonsiliasi="{{ $daftar->total() }}">{{ $daftar->total() }}</strong> pembayaran.
                        </p>

                        {{-- Satu pembayaran = satu kartu dua tingkat, bukan baris tabel: enam kolom ditambah tiga tombol dan dua formulir tidak
                             muat di sel tabel pada 1366 px (tombol terpotong, kontainer bergeser saat formulir dibuka). Formulir koreksi dan
                             Bukan pelunasan terbuka selebar kartu di bawah barisnya, jadi membukanya hanya memanjang ke bawah. --}}
                        <ul class="list-unstyled mb-0" data-daftar-rekonsiliasi>
                            @foreach ($daftar as $baris)
                                @php
                                    $pesanan = $baris->pesanan;
                                    $dihapus = $pesanan?->trashed() ?? false;
                                    // order_id berupa UUID 36 karakter: yang menonjol nama peserta, jadi id hanya tampil 8 karakter pertama;
                                    // id penuh tetap ada di title dan tautan ke detail pesanan. Id pendek (bukan UUID) ditampilkan utuh.
                                    $idLengkap = (string) ($pesanan?->order_id ?? '');
                                    $idRingkas = mb_strlen($idLengkap) > 12 ? mb_substr($idLengkap, 0, 8).'…' : $idLengkap;
                                    // Baris yang barusan gagal divalidasi dibuka lagi dengan isian dan pesan kesalahannya
                                    $buka = (string) old('_baris') === (string) $baris->id;
                                    // Dua form per baris memakai nama isian "alasan" yang sama; _aksi menentukan form mana yang dibuka dan hanya
                                    // form itu yang memakai isian lama (old). Form yang lain tetap memakai nilai bawaan baris (nominal dan tanggal
                                    // asli, alasan kosong), kalau tidak, penolakan "Bukan pelunasan" membuka form Ubah dengan nominal dan tanggal
                                    // kosong dan alasan milik aksi lain.
                                    $bukanPelunasan = $baris->isPelunasanBackfill();
                                    $bukaBukan = $buka && old('_aksi') === 'bukan-pelunasan';
                                    $bukaKoreksi = $buka && ! $bukaBukan;
                                    $galat = fn (string $kolom) => $bukaKoreksi ? $errors->first($kolom) : '';
                                    $galatBukan = $bukaBukan ? $errors->first('alasan') : '';
                                    $awalan = 'koreksi-'.$baris->id;
                                    $awalanBukan = 'bukan-pelunasan-'.$baris->id;
                                @endphp
                                <li class="border rounded mb-3" data-rekonsiliasi-id="{{ $baris->id }}">
                                    <div class="p-3">
                                        {{-- Tingkat atas: identitas pesanan di kiri; jenis, nominal, dan tanggal di kanan (tidak pernah pecah baris) --}}
                                        <div class="row g-3 align-items-start">
                                            <div class="col-12 col-lg-5">
                                                <div class="fw-semibold text-break">{{ $pesanan?->nama ?? '-' }}</div>
                                                <div class="small text-muted text-break">
                                                    {{ $pesanan?->program?->title ?? '-' }}
                                                    @if ($dihapus)
                                                        <span class="badge bg-secondary">pesanan dihapus</span>
                                                    @endif
                                                </div>
                                                <div class="small mt-1">
                                                    <span class="text-muted">Pesanan</span>
                                                    @if ($pesanan && ! $dihapus)
                                                        <a href="{{ route('admin.pesan-program.show', $pesanan) }}" class="font-monospace" title="{{ $idLengkap }}">{{ $idRingkas }}</a>
                                                    @else
                                                        <span class="font-monospace" title="{{ $idLengkap }}">{{ $idRingkas !== '' ? $idRingkas : '-' }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                            <div class="col-12 col-lg-7">
                                                <dl class="row g-2 mb-0">
                                                    <div class="col-6 col-sm-4">
                                                        <dt class="small text-muted fw-normal">Jenis</dt>
                                                        <dd class="mb-0">{{ $baris->labelJenis() }}</dd>
                                                    </div>
                                                    <div class="col-6 col-sm-4">
                                                        <dt class="small text-muted fw-normal">Nominal</dt>
                                                        <dd class="mb-0 fw-semibold text-nowrap {{ $baris->isRefund() ? 'text-danger' : '' }}">
                                                            {{ $baris->isRefund() ? '- ' : '' }}{{ $rp($baris->nominal) }}
                                                        </dd>
                                                    </div>
                                                    <div class="col-6 col-sm-4">
                                                        <dt class="small text-muted fw-normal">Tanggal bayar</dt>
                                                        <dd class="mb-0 text-nowrap">{{ $baris->dibayar_at?->translatedFormat('d M Y') }}</dd>
                                                    </div>
                                                </dl>
                                            </div>
                                        </div>

                                        {{-- Tengah: catatan backfill dan bahan menilai, selebar kartu supaya terbaca utuh --}}
                                        <div class="small mt-3 pt-3 border-top">
                                            <span class="text-muted">Catatan:</span> <span class="text-break">{{ $baris->catatan ?: '-' }}</span>
                                        </div>
                                        @if ($bukanPelunasan && $pesanan)
                                            {{-- Bahan menilai: bila harga program kini lebih tinggi dari harga pesanan ini, selisihnya bisa
                                                 jadi kenaikan harga, bukan pelunasan yang pernah ada. --}}
                                            <div class="small mt-2" data-bahan-harga="{{ $baris->id }}">
                                                Harga pesanan <strong>{{ $rp($pesanan->harga) }}</strong>
                                                &middot; harga program sekarang <strong>{{ $pesanan->program ? $rp($pesanan->program->harga) : '-' }}</strong>
                                                @if ((float) $pesanan->discount_amount > 0)
                                                    &middot; diskon {{ $rp($pesanan->discount_amount) }}
                                                @endif
                                            </div>
                                        @endif

                                        {{-- Bawah: tombol aksi dalam satu baris yang membungkus bila sempit --}}
                                        <div class="d-flex flex-wrap gap-2 mt-3">
                                            <form method="POST" class="d-inline"
                                                action="{{ route('admin.pembayaran.rekonsiliasi.konfirmasi', $baris) }}">
                                                @csrf
                                                <button type="submit" class="btn btn-success btn-sm">Konfirmasi</button>
                                            </form>
                                            <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="collapse"
                                                data-bs-target="#{{ $awalan }}" aria-expanded="{{ $bukaKoreksi ? 'true' : 'false' }}"
                                                aria-controls="{{ $awalan }}">
                                                Ubah tanggal/nominal
                                            </button>
                                            @if ($bukanPelunasan)
                                                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="collapse"
                                                    data-aksi-bukan-pelunasan="{{ $baris->id }}"
                                                    data-bs-target="#{{ $awalanBukan }}" aria-expanded="{{ $bukaBukan ? 'true' : 'false' }}"
                                                    aria-controls="{{ $awalanBukan }}">
                                                    Bukan pelunasan (harga program naik)
                                                </button>
                                            @endif
                                        </div>
                                    </div>

                                    {{-- Formulir selebar kartu, di bawah baris yang sama --}}
                                    <div class="px-3">
                                        <div class="collapse {{ $bukaKoreksi ? 'show' : '' }}" id="{{ $awalan }}">
                                            <form method="POST" class="bg-light-subtle border rounded p-3 mb-3" data-form-koreksi="{{ $baris->id }}"
                                                action="{{ route('admin.pembayaran.rekonsiliasi.koreksi', $baris) }}">
                                                @csrf
                                                <input type="hidden" name="_baris" value="{{ $baris->id }}">
                                                <div class="row g-3">
                                                    <div class="col-12 col-md-4">
                                                        <label for="{{ $awalan }}-nominal" class="form-label">Nominal (Rp) <span class="text-danger">*</span></label>
                                                        <input type="text" inputmode="numeric" autocomplete="off" name="nominal" id="{{ $awalan }}-nominal"
                                                            class="form-control @if ($galat('nominal')) is-invalid @endif"
                                                            value="{{ $bukaKoreksi ? old('nominal') : $baris->nominal }}">
                                                        @if ($galat('nominal'))<div class="invalid-feedback">{{ $galat('nominal') }}</div>@endif
                                                    </div>
                                                    <div class="col-12 col-md-4">
                                                        <label for="{{ $awalan }}-dibayar-at" class="form-label">Tanggal bayar <span class="text-danger">*</span></label>
                                                        <input type="date" name="dibayar_at" id="{{ $awalan }}-dibayar-at" max="{{ $hariIni }}"
                                                            class="form-control @if ($galat('dibayar_at')) is-invalid @endif"
                                                            value="{{ $bukaKoreksi ? old('dibayar_at') : $baris->dibayar_at?->format('Y-m-d') }}">
                                                        @if ($galat('dibayar_at'))<div class="invalid-feedback">{{ $galat('dibayar_at') }}</div>@endif
                                                    </div>
                                                    <div class="col-12 col-md-4">
                                                        <label for="{{ $awalan }}-alasan" class="form-label">Alasan <span class="text-danger">*</span></label>
                                                        <textarea name="alasan" id="{{ $awalan }}-alasan" rows="2" maxlength="500" required
                                                            class="form-control @if ($galat('alasan')) is-invalid @endif"
                                                            placeholder="mis. sesuai kwitansi atau rekening koran">{{ $bukaKoreksi ? old('alasan') : '' }}</textarea>
                                                        @if ($galat('alasan'))<div class="invalid-feedback">{{ $galat('alasan') }}</div>@endif
                                                    </div>
                                                </div>
                                                <div class="mt-3 text-end">
                                                    <button type="submit" class="btn btn-primary btn-sm">Simpan koreksi</button>
                                                </div>
                                            </form>
                                        </div>
                                        @if ($bukanPelunasan)
                                            <div class="collapse {{ $bukaBukan ? 'show' : '' }}" id="{{ $awalanBukan }}">
                                                <form method="POST" class="bg-light-subtle border border-danger-subtle rounded p-3 mb-3" data-form-bukan-pelunasan="{{ $baris->id }}"
                                                    action="{{ route('admin.pembayaran.rekonsiliasi.bukan-pelunasan', $baris) }}">
                                                    @csrf
                                                    <input type="hidden" name="_baris" value="{{ $baris->id }}">
                                                    <input type="hidden" name="_aksi" value="bukan-pelunasan">
                                                    <p class="small mb-2">
                                                        Pakai ini bila pesanan tersebut sebenarnya <strong>sudah lunas sejak awal</strong> dan yang berubah
                                                        hanyalah harga program yang naik sesudah pesanan dibuat, bukan DP yang kemudian dilunasi.
                                                        Pelunasan {{ $rp($baris->nominal) }} ini akan dibatalkan (void), tagihan pesanan turun menjadi uang yang
                                                        benar-benar diterima, <strong>tanpa menambah potongan harga</strong> dan tanpa mengubah status maupun
                                                        tanggal bayar. Omzet kembali ke angka sebelum backfill.
                                                    </p>
                                                    <label for="{{ $awalanBukan }}-alasan" class="form-label">Alasan <span class="text-danger">*</span></label>
                                                    <textarea name="alasan" id="{{ $awalanBukan }}-alasan" rows="2" maxlength="500" required
                                                        class="form-control @if ($galatBukan) is-invalid @endif"
                                                        placeholder="mis. harga program naik pada Februari 2026 (bukti: riwayat harga), pesanan lunas sebelumnya">{{ $bukaBukan ? old('alasan') : '' }}</textarea>
                                                    @if ($galatBukan)<div class="invalid-feedback">{{ $galatBukan }}</div>@endif
                                                    <div class="mt-3 text-end">
                                                        <button type="submit" class="btn btn-danger btn-sm">Buang pelunasan ini</button>
                                                    </div>
                                                </form>
                                            </div>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                        <div class="mt-3">
                            {{ $daftar->links() }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
