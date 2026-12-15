@extends('layouts.admin.main')
@section('title', 'Modul & Fitur')

@section('style')
    <style>
        /* Tahan gagal: tanpa skrip (atau skrip bermasalah) form biasa di dalam kartu tetap bisa dipakai. Skrip yang sukses
           memasang kelas .modul-js: form biasa disembunyikan, saklar menggantikannya dan membuka dialog konfirmasi. */
        [data-sakelar-baris] { display: none; }
        .modul-js [data-sakelar-baris] { display: block; }
        .modul-js [data-fallback] { display: none; }

        .modul-kartu .form-switch .form-check-input,
        .modul-kartu .form-switch .form-check-label { cursor: pointer; }
        /* Kontras: abu-abu bawaan tema (text-muted) hanya 3,3:1 di atas putih; di halaman ini dipakai untuk deskripsi,
           petunjuk dan penghitung, jadi (hanya pada tema terang) diganti abu-abu yang lebih gelap (5,6:1). */
        body:not(.theme-dark) [data-halaman-modul] .text-muted { color: #5b6785 !important; }
        body:not(.theme-dark) [data-halaman-modul] .alert-light-success { color: #14532d; }
        .modul-dialog .modal-body ul li + li { margin-top: .25rem; }
    </style>
@endsection

@section('content')
    {{--
        Satu kartu per modul (FiturModul::DAFTAR). Mematikan: saklar membuka dialog konfirmasi (modal Bootstrap 5) berisi
        dampak dalam bahasa awam, jumlah draft surat belum terbit (dihitung di server), dan alasan wajib maks. $alasanMaks
        karakter. Menyalakan: dialog singkat, alasan opsional. Penulisan tetap lewat POST admin.modul.update yang divalidasi
        server (FiturModul::atur). Semua nilai lewat {{ }} (di-escape); tidak ada HTML mentah dari masukan pengguna.
        Variabel: $modul (kunci, label, deskripsi, aktif, diubah_at_teks, diubah_oleh, dampak[jumlah_draft]), $alasanMaks.
    --}}
    <div class="page-heading" data-halaman-modul>
        <section class="section">
            <div class="card">
                <div class="card-header">
                    <h3>Modul &amp; Fitur</h3>
                    <hr style="border: 2px solid #94bde9;">
                    <p class="text-muted mb-0">Nyalakan atau matikan fitur. Mematikan fitur tidak menghapus data dan bisa dibatalkan kapan saja.</p>
                </div>
                <div class="card-body">
                    @if (session('success'))
                        <div class="alert alert-light-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
                        </div>
                    @endif

                    <div class="row">
                        @foreach ($modul as $m)
                            {{-- Kiriman yang gagal validasi kembali dengan old('_form') = modul asalnya: hanya kartu itu yang menampilkan galat dan isian lama. --}}
                            @php($dariKiriman = old('_form') === 'modul-'.$m['kunci'])
                            @php($galatAlasan = $dariKiriman ? (string) $errors->first('alasan') : '')
                            @php($alasanLama = $dariKiriman ? (string) old('alasan') : '')
                            <div class="col-md-6 mb-3">
                                <div class="card border h-100 modul-kartu" data-modul="{{ $m['kunci'] }}" data-aktif="{{ $m['aktif'] ? '1' : '0' }}">
                                    <div class="card-body">
                                        <h5 class="card-title d-flex align-items-center justify-content-between">
                                            <span>{{ $m['label'] }}</span>
                                            @if ($m['aktif'])
                                                <span class="badge bg-success" data-status-badge>Aktif</span>
                                            @else
                                                <span class="badge bg-secondary" data-status-badge>Nonaktif</span>
                                            @endif
                                        </h5>
                                        <p class="text-muted">{{ $m['deskripsi'] }}</p>

                                        <p class="mb-3" id="status-{{ $m['kunci'] }}" data-status-teks>
                                            @if ($m['aktif'])
                                                Aktif
                                            @elseif ($m['diubah_at_teks'])
                                                Nonaktif sejak {{ $m['diubah_at_teks'] }} oleh {{ $m['diubah_oleh'] }}
                                            @else
                                                Nonaktif
                                            @endif
                                        </p>

                                        {{-- Saklar (hanya tampil bila skrip siap): menunjukkan keadaan sekarang, tidak pernah berubah sendiri.
                                             Mengkliknya membuka dialog konfirmasi; keadaan baru berlaku setelah server menyimpannya. --}}
                                        <div class="form-check form-switch mb-0" data-sakelar-baris>
                                            <input class="form-check-input" type="checkbox" role="switch" id="sakelar-{{ $m['kunci'] }}"
                                                data-sakelar-modul="{{ $m['kunci'] }}" aria-describedby="status-{{ $m['kunci'] }}"
                                                @checked($m['aktif'])>
                                            <label class="form-check-label" for="sakelar-{{ $m['kunci'] }}">Fitur {{ $m['label'] }}</label>
                                        </div>

                                        {{-- Form biasa: dipakai saat skrip tidak jalan. Validasi sebenarnya tetap di server. --}}
                                        <form method="POST" action="{{ route('admin.modul.update', $m['kunci']) }}" id="form-{{ $m['kunci'] }}"
                                            data-form-modul="{{ $m['kunci'] }}" data-fallback>
                                            @csrf
                                            <input type="hidden" name="_form" value="modul-{{ $m['kunci'] }}">
                                            <input type="hidden" name="aktif" value="{{ $m['aktif'] ? '0' : '1' }}">

                                            @if ($m['aktif'])
                                                <details class="mb-3">
                                                    <summary>Apa dampaknya bila dimatikan?</summary>
                                                    <div class="mt-2">
                                                        @includeFirst(['admin.modul.dampak.'.$m['kunci'].'-mati', 'admin.modul.dampak.umum-mati'], ['dampak' => $m['dampak'], 'label' => $m['label']])
                                                    </div>
                                                </details>
                                                <label class="form-label" for="alasan-{{ $m['kunci'] }}">Alasan mematikan (wajib, maks. {{ $alasanMaks }} karakter)</label>
                                            @else
                                                <label class="form-label" for="alasan-{{ $m['kunci'] }}">Alasan menyalakan (opsional, maks. {{ $alasanMaks }} karakter)</label>
                                            @endif
                                            <textarea id="alasan-{{ $m['kunci'] }}" name="alasan" rows="2"
                                                class="form-control mb-1 @if ($galatAlasan !== '') is-invalid @endif"
                                                @if ($m['aktif']) required @endif>{{ $alasanLama }}</textarea>
                                            @if ($galatAlasan !== '')
                                                <div class="invalid-feedback d-block mb-2">{{ $galatAlasan }}</div>
                                            @endif
                                            <div class="mt-2">
                                                @if ($m['aktif'])
                                                    <button type="submit" class="btn btn-danger">Matikan {{ $m['label'] }}</button>
                                                @else
                                                    <button type="submit" class="btn btn-success">Nyalakan {{ $m['label'] }}</button>
                                                @endif
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        {{-- Dialog konfirmasi: satu per modul, isinya mengikuti keadaan sekarang (aktif = dialog mematikan, nonaktif = dialog menyalakan). --}}
        @foreach ($modul as $m)
            @php($k = $m['kunci'])
            @php($dariKiriman = old('_form') === 'modul-'.$k)
            @php($galatAlasan = $dariKiriman ? (string) $errors->first('alasan') : '')
            @php($alasanLama = $dariKiriman ? (string) old('alasan') : '')
            <div class="modal fade modul-dialog" id="dialog-{{ $k }}" tabindex="-1" role="dialog" aria-modal="true"
                aria-labelledby="judul-dialog-{{ $k }}" aria-describedby="isi-dialog-{{ $k }}" aria-hidden="true"
                data-dialog-modul="{{ $k }}" data-buka-otomatis="{{ $galatAlasan !== '' ? '1' : '0' }}">
                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                    <form class="modal-content" method="POST" action="{{ route('admin.modul.update', $k) }}" novalidate
                        data-alasan-wajib="{{ $m['aktif'] ? '1' : '0' }}">
                        @csrf
                        <input type="hidden" name="_form" value="modul-{{ $k }}">
                        <input type="hidden" name="aktif" value="{{ $m['aktif'] ? '0' : '1' }}">
                        <div class="modal-header">
                            <h5 class="modal-title" id="judul-dialog-{{ $k }}">
                                @if ($m['aktif'])
                                    Matikan fitur {{ $m['label'] }}?
                                @else
                                    Nyalakan kembali fitur {{ $m['label'] }}?
                                @endif
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <div id="isi-dialog-{{ $k }}">
                                @if ($m['aktif'])
                                    @includeFirst(['admin.modul.dampak.'.$k.'-mati', 'admin.modul.dampak.umum-mati'], ['dampak' => $m['dampak'], 'label' => $m['label']])
                                @else
                                    @includeFirst(['admin.modul.dampak.'.$k.'-nyala', 'admin.modul.dampak.umum-nyala'], ['dampak' => $m['dampak'], 'label' => $m['label']])
                                @endif
                            </div>

                            <label class="form-label" for="alasan-dialog-{{ $k }}">
                                @if ($m['aktif'])
                                    Alasan mematikan <span class="text-danger">(wajib)</span>
                                @else
                                    Alasan menyalakan <span class="text-muted">(opsional)</span>
                                @endif
                            </label>
                            {{-- Tanpa atribut maxlength: peramban menghitung dalam satuan UTF-16 (emoji = 2), server per karakter.
                                 Skrip menghitung per karakter (baris baru = 2, seperti kiriman form) dan server tetap memvalidasi. --}}
                            <textarea id="alasan-dialog-{{ $k }}" name="alasan" rows="3" data-maks="{{ $alasanMaks }}"
                                class="form-control @if ($galatAlasan !== '') is-invalid @endif"
                                aria-describedby="bantu-dialog-{{ $k }} galat-dialog-{{ $k }}"
                                @if ($m['aktif']) aria-required="true" @endif
                                @if ($galatAlasan !== '') aria-invalid="true" @endif>{{ $alasanLama }}</textarea>
                            <div class="d-flex justify-content-between align-items-start gap-2 mt-1">
                                <div id="galat-dialog-{{ $k }}" class="text-danger small" aria-live="polite" data-galat-alasan>{{ $galatAlasan }}</div>
                                <small id="bantu-dialog-{{ $k }}" class="text-muted text-nowrap" data-hitung-alasan>0 / {{ $alasanMaks }}</small>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                            @if ($m['aktif'])
                                <button type="submit" class="btn btn-danger" data-kirim-dialog>Matikan {{ $m['label'] }}</button>
                            @else
                                <button type="submit" class="btn btn-success" data-kirim-dialog>Nyalakan {{ $m['label'] }}</button>
                            @endif
                        </div>
                    </form>
                </div>
            </div>
        @endforeach
    </div>
@endsection

@section('script')
    <script>
        (function () {
            'use strict';

            var akar = document.querySelector('[data-halaman-modul]');

            // Bootstrap (bundel Mazer) belum siap: biarkan form biasa tetap tampil dan bisa dipakai.
            if (!akar || !window.bootstrap || !window.bootstrap.Modal) { return; }

            // Panjang alasan per karakter (code point), sama dengan mb_strlen di server. Baris baru dihitung 2 karena
            // peramban mengirim textarea dengan CRLF, sedangkan server menghitung apa yang diterimanya.
            function panjang(teks) {
                return Array.from(String(teks).replace(/\r\n|\r|\n/g, '\r\n')).length;
            }

            try {
                akar.querySelectorAll('[data-dialog-modul]').forEach(function (dialog) {
                    var kunci = dialog.getAttribute('data-dialog-modul');
                    var form = dialog.querySelector('form');
                    var isian = form.querySelector('[name="alasan"]');
                    var galat = dialog.querySelector('[data-galat-alasan]');
                    var hitung = dialog.querySelector('[data-hitung-alasan]');
                    var maks = parseInt(isian.getAttribute('data-maks'), 10) || 200;
                    var wajib = form.getAttribute('data-alasan-wajib') === '1';
                    var tombolKirim = form.querySelector('[data-kirim-dialog]');
                    var sakelar = akar.querySelector('[data-sakelar-modul="' + kunci + '"]');
                    var keadaanAwal = sakelar ? sakelar.checked : null;
                    var modal = window.bootstrap.Modal.getOrCreateInstance(dialog);

                    function periksa() {
                        var teks = isian.value;
                        if (wajib && teks.trim() === '') { return 'Alasan wajib diisi saat mematikan fitur.'; }
                        if (panjang(teks) > maks) { return 'Alasan maksimal ' + maks + ' karakter.'; }
                        return '';
                    }

                    function tampilkanGalat(pesan) {
                        galat.textContent = pesan;
                        isian.classList.toggle('is-invalid', pesan !== '');
                        if (pesan !== '') { isian.setAttribute('aria-invalid', 'true'); } else { isian.removeAttribute('aria-invalid'); }
                    }

                    function perbaruiHitungan() {
                        var n = panjang(isian.value);
                        hitung.textContent = n + ' / ' + maks;
                        hitung.classList.toggle('text-danger', n > maks);
                        hitung.classList.toggle('text-muted', n <= maks);
                    }

                    isian.addEventListener('input', function () {
                        perbaruiHitungan();
                        // Galat yang sudah tampil diperbarui langsung supaya tidak menempel setelah diperbaiki.
                        if (galat.textContent !== '') { tampilkanGalat(periksa()); }
                    });

                    form.addEventListener('submit', function (event) {
                        var pesan = periksa();
                        if (pesan !== '') {
                            event.preventDefault();
                            tampilkanGalat(pesan);
                            isian.focus();
                            return;
                        }
                        if (form.dataset.terkirim === '1') { event.preventDefault(); return; }
                        form.dataset.terkirim = '1';
                        // Kiriman kedua ditolak oleh penjaga di atas; tombol tidak dimatikan supaya tetap bisa difokus.
                        tombolKirim.setAttribute('aria-disabled', 'true');
                    });

                    // Kembali lewat tombol "back" bisa memulihkan halaman dari cache dengan penjaga kirim masih terpasang.
                    window.addEventListener('pageshow', function (event) {
                        if (event.persisted) { delete form.dataset.terkirim; tombolKirim.removeAttribute('aria-disabled'); }
                    });

                    dialog.addEventListener('shown.bs.modal', function () { isian.focus(); });
                    dialog.addEventListener('hidden.bs.modal', function () {
                        tampilkanGalat('');
                        if (sakelar) { sakelar.focus(); }
                    });

                    if (sakelar) {
                        // Saklar hanya membuka dialog; keadaannya baru berubah setelah server menyimpan dan halaman dimuat ulang.
                        sakelar.addEventListener('click', function (event) {
                            event.preventDefault();
                            setTimeout(function () { sakelar.checked = keadaanAwal; }, 0);
                            modal.show();
                        });
                    }

                    perbaruiHitungan();

                    // Kiriman yang ditolak server (mis. alasan kosong): buka lagi dialognya supaya galatnya terbaca di sana.
                    if (dialog.getAttribute('data-buka-otomatis') === '1') { modal.show(); }
                });

                akar.classList.add('modul-js');
            } catch (kesalahan) {
                // Skrip gagal di tengah jalan: form biasa tetap tampil dan bisa dipakai.
                akar.classList.remove('modul-js');
                if (window.console) { window.console.error(kesalahan); }
            }
        })();
    </script>
@endsection
