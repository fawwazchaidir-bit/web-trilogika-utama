{{--
    Panel "Pembayaran" di halaman detail pesanan: ringkasan, riwayat, dan aksi.
    Variabel: $pesanProgram, $panel (App\Services\Payment\PanelPembayaran).
    Semua nilai dari database di-escape ({{ }}). Void/refund/anggap lunas hanya tampil untuk super-admin; server tetap
    memeriksa sendiri (route + Form Request), jadi menyembunyikan tombol hanyalah kenyamanan, bukan pengaman.
--}}
@php
    $rp = fn ($nilai) => \App\Support\Rupiah::format($nilai);
    $superAdmin = auth()->user()?->hasRole('super-admin') ?? false;
    $labelSumber = \App\Models\PembayaranPesanan::LABEL_SUMBER;
    $labelMetode = \App\Models\PembayaranPesanan::LABEL_METODE_MANUAL;
@endphp
<div class="card mt-4" id="panel-pembayaran">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h4 class="mb-0">Pembayaran</h4>
        <div class="d-flex flex-wrap gap-2">
            @if ($panel->adaModal('catat', $superAdmin))
                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modal-pembayaran-catat">
                    <i class="bi bi-plus-circle"></i> Catat Pembayaran
                </button>
            @endif
            @if ($panel->adaModal('anggap_lunas', $superAdmin))
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#modal-pembayaran-anggap_lunas">
                    Anggap lunas
                </button>
            @endif
            @if ($panel->adaModal('refund', $superAdmin))
                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#modal-pembayaran-refund">
                    Catat Refund
                </button>
            @endif
        </div>
    </div>
    <div class="card-body">
        @include('pesan_program.partials.ringkasan-pembayaran', ['panel' => $panel])

        @if ($panel->gratis())
            <p class="text-muted mb-0">Pesanan gratis (Rp 0): tidak ada pembayaran yang dicatat.</p>
        @elseif ($panel->riwayat->isEmpty())
            <p class="text-muted mb-0" data-riwayat-kosong>Belum ada pembayaran yang tercatat.</p>
        @else
            <div class="table-responsive">
                <table class="table align-middle" data-riwayat-pembayaran>
                    <thead>
                        <tr>
                            <th class="text-nowrap">Tanggal</th>
                            <th>Jenis</th>
                            <th class="text-end text-nowrap">Nominal</th>
                            <th>Metode</th>
                            <th>Sumber</th>
                            <th>Kwitansi</th>
                            <th class="text-nowrap">Dicatat oleh</th>
                            <th>Bukti</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($panel->riwayat as $baris)
                            @php
                                $void = $baris->isVoid();
                                $coret = $void ? 'text-decoration-line-through text-muted' : '';
                                $metode = $labelMetode[$baris->metode] ?? $baris->metode;
                            @endphp
                            <tr data-pembayaran-id="{{ $baris->id }}" @if ($void) data-void="1" @endif>
                                {{-- Tanggal dan nominal tidak boleh pecah baris ("08 Okt / 2026", "Rp / 1.500.000"): kolom lain yang melipat, bukan dua kolom ini --}}
                                <td class="text-nowrap {{ $coret }}">{{ $baris->dibayar_at?->translatedFormat('d M Y') }}</td>
                                <td class="{{ $coret }}">
                                    {{ $baris->labelJenis() }}
                                    @if ($baris->perlu_rekonsiliasi && ! $void)
                                        <span class="badge bg-warning text-dark text-wrap">Perlu rekonsiliasi</span>
                                    @endif
                                </td>
                                <td class="text-end text-nowrap {{ $coret }} {{ $baris->isRefund() && ! $void ? 'text-danger' : '' }}">
                                    {{ $baris->isRefund() ? '- ' : '' }}{{ $rp($baris->nominal) }}
                                </td>
                                <td class="{{ $coret }}">{{ $metode ?: '-' }}</td>
                                <td class="{{ $coret }}">{{ $labelSumber[$baris->sumber] ?? $baris->sumber }}</td>
                                {{-- Kwitansi, nama pencatat, catatan, dan alasan batal adalah isian bebas: tanpa text-break, satu kata tanpa spasi
                                     (240 karakter) melebarkan tabel hingga tombol Batalkan terdorong keluar dari bidang gulir --}}
                                <td class="text-break {{ $coret }}">{{ $baris->no_kwitansi ?: '-' }}</td>
                                <td class="text-break {{ $coret }}">{{ $baris->pencatat?->name ?? '-' }}</td>
                                <td>
                                    @if ($baris->bukti_bayar)
                                        <a href="{{ route('admin.pesan-program.pembayaran.bukti', [$pesanProgram, $baris]) }}" target="_blank" rel="noopener">Lihat</a>
                                    @else
                                        -
                                    @endif
                                </td>
                                <td class="text-end text-nowrap">
                                    @if ($superAdmin && ! $void)
                                        <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#modal-pembayaran-batalkan"
                                            data-aksi="{{ route('admin.pesan-program.pembayaran.batalkan', [$pesanProgram, $baris]) }}"
                                            data-ringkas="{{ $baris->labelJenis() }} {{ $rp($baris->nominal) }}">
                                            Batalkan
                                        </button>
                                    @endif
                                </td>
                            </tr>
                            @if ($baris->catatan && ! $void)
                                <tr><td colspan="9" class="small text-muted text-break border-0 pt-0">Catatan: {{ $baris->catatan }}</td></tr>
                            @endif
                            @if ($void)
                                <tr data-void-info="{{ $baris->id }}">
                                    <td colspan="9" class="small text-danger text-break border-0 pt-0">
                                        Dibatalkan {{ $baris->dibatalkan_at?->translatedFormat('d M Y H:i') }}
                                        oleh {{ $baris->pembatal?->name ?? '-' }}.
                                        Alasan: {{ $baris->alasan_batal }}
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @unless ($superAdmin)
            <p class="small text-muted mb-0 mt-2">Pembatalan pembayaran, refund, dan "anggap lunas" hanya bisa dilakukan super-admin.</p>
        @endunless
    </div>
</div>

{{-- Modal: Catat Pembayaran (DP, pembayaran penuh, atau pelunasan) --}}
@if ($panel->adaModal('catat', $superAdmin))
    <div class="modal fade" id="modal-pembayaran-catat" tabindex="-1" aria-labelledby="judul-pembayaran-catat" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" method="POST" enctype="multipart/form-data" data-cegah-ganda
                action="{{ route('admin.pesan-program.pembayaran.store', $pesanProgram) }}">
                @csrf
                <input type="hidden" name="_form" value="catat">
                <div class="modal-header">
                    <h5 class="modal-title" id="judul-pembayaran-catat">Catat Pembayaran</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    {{-- Kunci tanpa isian sendiri: blok di halaman tertutup latar gelap saat modal ini dibuka ulang, jadi pesannya tampil di sini (show.blade.php tidak menampilkannya lagi di luar modal) --}}
                    @if (old('_form') === 'catat')
                        @include('pesan_program.partials.error-pembayaran', ['kunci' => ['pesanan', 'pembayaran', 'sumber'], 'dalamModal' => true])
                    @endif
                    @if ($panel->adaPembayaran)
                        <input type="hidden" name="jenis" value="pelunasan">
                        @error('jenis')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
                        <p class="mb-3">Pelunasan. Sisa tagihan saat ini <strong>{{ $rp($panel->sisa()) }}</strong>.
                            Nominal boleh lebih kecil bila peserta melunasi sebagian; status tetap <code>paid_dp</code> sampai lunas.</p>
                    @else
                        <div class="mb-3">
                            <span class="form-label d-block">Jenis pembayaran</span>
                            {{-- Bawaan menurut tipe pesanan: pesanan DP membuka dialog dengan DP + nominal DP, pesanan penuh dengan penuh.
                                 Pilihan admin sebelumnya (validasi gagal) dipertahankan. --}}
                            @php($jenisPilihan = in_array(old('jenis'), ['dp', 'penuh'], true) ? old('jenis') : $panel->jenisBawaanCatat())
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="radio" name="jenis" id="jenis-dp" value="dp"
                                    data-nominal="{{ $panel->nominalBawaanDp() }}" @checked($jenisPilihan === 'dp')>
                                <label class="form-check-label" for="jenis-dp">DP</label>
                            </div>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="radio" name="jenis" id="jenis-penuh" value="penuh"
                                    data-nominal="{{ $panel->nominalBawaanPaidFull() }}" @checked($jenisPilihan === 'penuh')>
                                <label class="form-check-label" for="jenis-penuh">Pembayaran penuh</label>
                            </div>
                            @error('jenis')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                    @endif
                    @php($nominalBawaan = $panel->nominalBawaanCatat())
                    @include('pesan_program.partials.field-pembayaran', ['idAwalan' => 'catat', 'nominalBawaan' => $nominalBawaan])
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan pembayaran</button>
                </div>
            </form>
        </div>
    </div>
@endif

{{-- Modal: Anggap lunas (super-admin): sisa tagihan dijadikan potongan --}}
@if ($panel->adaModal('anggap_lunas', $superAdmin))
    <div class="modal fade" id="modal-pembayaran-anggap_lunas" tabindex="-1" aria-labelledby="judul-pembayaran-anggap" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" method="POST" data-cegah-ganda action="{{ route('admin.pesan-program.pembayaran.anggap-lunas', $pesanProgram) }}">
                @csrf
                <input type="hidden" name="_form" value="anggap_lunas">
                <div class="modal-header">
                    <h5 class="modal-title" id="judul-pembayaran-anggap">Anggap lunas</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    {{-- Kunci tanpa isian sendiri: blok di halaman tertutup latar gelap saat modal ini dibuka ulang, jadi pesannya tampil di sini (show.blade.php tidak menampilkannya lagi di luar modal) --}}
                    @if (old('_form') === 'anggap_lunas')
                        @include('pesan_program.partials.error-pembayaran', ['kunci' => ['pesanan', 'pembayaran', 'sumber'], 'dalamModal' => true])
                    @endif
                    <p>Sisa <strong>{{ $rp($panel->sisa()) }}</strong> dijadikan potongan harga: total tagihan turun, diskon bertambah,
                        dan pesanan dinyatakan lunas. Tindakan ini dicatat di log aktivitas.</p>
                    <label for="anggap-alasan" class="form-label">Alasan <span class="text-danger">*</span></label>
                    <textarea name="alasan" id="anggap-alasan" rows="2" maxlength="500" required
                        class="form-control @error('alasan') is-invalid @enderror">{{ old('_form') === 'anggap_lunas' ? old('alasan') : '' }}</textarea>
                    @error('alasan')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Anggap lunas</button>
                </div>
            </form>
        </div>
    </div>
@endif

{{-- Modal: Catat Refund (super-admin) --}}
@if ($panel->adaModal('refund', $superAdmin))
    <div class="modal fade" id="modal-pembayaran-refund" tabindex="-1" aria-labelledby="judul-pembayaran-refund" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" method="POST" enctype="multipart/form-data" data-cegah-ganda
                action="{{ route('admin.pesan-program.pembayaran.refund', $pesanProgram) }}">
                @csrf
                <input type="hidden" name="_form" value="refund">
                <div class="modal-header">
                    <h5 class="modal-title" id="judul-pembayaran-refund">Catat Refund</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    {{-- Kunci tanpa isian sendiri: blok di halaman tertutup latar gelap saat modal ini dibuka ulang, jadi pesannya tampil di sini (show.blade.php tidak menampilkannya lagi di luar modal) --}}
                    @if (old('_form') === 'refund')
                        @include('pesan_program.partials.error-pembayaran', ['kunci' => ['pesanan', 'pembayaran', 'sumber'], 'dalamModal' => true])
                    @endif
                    <p>Uang dikembalikan ke peserta. Refund mengurangi total dibayar dan omzet pada tanggal refund.
                        Maksimal <strong>{{ $rp($panel->totalDibayar) }}</strong> (total yang sudah dibayar).</p>
                    @if ($panel->sisa() <= 0)
                        <div class="alert alert-warning py-2" data-peringatan-refund-lunas>
                            Pesanan ini sudah lunas. Refund sebagian menurunkan statusnya ke <code>paid_dp</code> dan sisanya muncul sebagai
                            <strong>Piutang DP</strong> di dashboard. Bila pengembalian ini adalah potongan harga (peserta tidak lagi berutang),
                            tutup sisa itu dengan <strong>Anggap lunas</strong> sesudah refund.
                        </div>
                    @endif
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label for="refund-nominal" class="form-label">Nominal refund (Rp) <span class="text-danger">*</span></label>
                            <input type="text" inputmode="numeric" autocomplete="off" name="nominal" id="refund-nominal"
                                class="form-control @error('nominal') is-invalid @enderror" value="{{ old('_form') === 'refund' ? old('nominal') : '' }}">
                            @error('nominal')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="refund-dibayar-at" class="form-label">Tanggal refund</label>
                            <input type="date" name="dibayar_at" id="refund-dibayar-at" max="{{ now()->toDateString() }}"
                                class="form-control @error('dibayar_at') is-invalid @enderror" value="{{ old('_form') === 'refund' ? old('dibayar_at', now()->toDateString()) : now()->toDateString() }}">
                            @error('dibayar_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="refund-metode" class="form-label">Metode pengembalian</label>
                            <select name="metode" id="refund-metode" class="form-select @error('metode') is-invalid @enderror">
                                <option value="">(tidak dicatat)</option>
                                @foreach ($labelMetode as $nilai => $label)
                                    <option value="{{ $nilai }}" @selected(old('_form') === 'refund' && old('metode') === $nilai)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('metode')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="refund-no-kwitansi" class="form-label">No. bukti/kwitansi</label>
                            <input type="text" name="no_kwitansi" id="refund-no-kwitansi" maxlength="100"
                                class="form-control" value="{{ old('_form') === 'refund' ? old('no_kwitansi') : '' }}">
                        </div>
                        <div class="col-12">
                            <label for="refund-bukti" class="form-label">Bukti pengembalian</label>
                            <input type="file" name="bukti_bayar" id="refund-bukti" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                class="form-control @error('bukti_bayar') is-invalid @enderror">
                            @error('bukti_bayar')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <label for="refund-alasan" class="form-label">Alasan refund <span class="text-danger">*</span></label>
                            <textarea name="alasan" id="refund-alasan" rows="2" maxlength="500" required
                                class="form-control @error('alasan') is-invalid @enderror">{{ old('_form') === 'refund' ? old('alasan') : '' }}</textarea>
                            @error('alasan')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-danger">Catat refund</button>
                </div>
            </form>
        </div>
    </div>
@endif

{{-- Modal bersama: Batalkan (void) satu pembayaran (super-admin). Tujuan form diisi dari tombol baris yang diklik. --}}
@if ($superAdmin && $panel->riwayat->isNotEmpty())
    <div class="modal fade" id="modal-pembayaran-batalkan" tabindex="-1" aria-labelledby="judul-pembayaran-batalkan" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" method="POST" action="" id="form-batalkan-pembayaran" data-cegah-ganda>
                @csrf
                <input type="hidden" name="_form" value="batalkan">
                <div class="modal-header">
                    <h5 class="modal-title" id="judul-pembayaran-batalkan">Batalkan pembayaran</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <p>Membatalkan <strong id="ringkas-batalkan"></strong>. Barisnya tetap tampil di riwayat (dicoret) dengan alasan
                        dan nama Anda; total dibayar dan status pesanan dihitung ulang.</p>
                    <label for="batalkan-alasan" class="form-label">Alasan pembatalan <span class="text-danger">*</span></label>
                    <textarea name="alasan" id="batalkan-alasan" rows="2" maxlength="500" required class="form-control"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Kembali</button>
                    <button type="submit" class="btn btn-danger">Batalkan pembayaran</button>
                </div>
            </form>
        </div>
    </div>
@endif
