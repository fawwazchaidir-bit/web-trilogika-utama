{{--
    Isian password dengan tombol "tampilkan/sembunyikan".

    Pakai ini untuk SEMUA input password (test tata-letak melarang <input type="password"> mentah di view lain).

    Props:
      variant      'tailwind' (bawaan, halaman Breeze) | 'bootstrap' (halaman alumni/admin berbasis Bootstrap)
      wrapperClass kelas untuk pembungkus (taruh margin/lebar di sini, mis. "mt-1 w-3/4"), bukan di input,
                   supaya tombol mata tetap sejajar dengan kotak input.

    Atribut lain (id, name, class, autocomplete, required, ...) diteruskan ke <input>.
    Nilai password TIDAK PERNAH dirender balik ke HTML (tanpa atribut value).

    Gaya memakai inline style agar tidak bergantung pada build Tailwind. Skrip dimuat sekali per halaman
    (@once) dan memakai event delegation, jadi aman untuk banyak field dan untuk modal Alpine.
--}}
@props(['variant' => 'tailwind', 'wrapperClass' => ''])

@php
    $isBootstrap = $variant === 'bootstrap';
    $inputId = $attributes->get('id');
    $defaultClass = $isBootstrap
        ? 'form-control'
        : 'border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
    // Ruang untuk tombol di kanan. background-image dimatikan agar ikon "is-invalid" Bootstrap tidak menimpa tombol.
    $inputStyle = 'padding-right:2.75rem;'.($isBootstrap ? 'background-image:none;' : '');
@endphp

<div data-password-field class="{{ $wrapperClass }}" style="position:relative;">
    <input type="password" {!! $attributes->except(['type', 'value'])->merge(['class' => $defaultClass, 'style' => $inputStyle]) !!}>
    <button type="button" data-password-toggle
        @if ($inputId) aria-controls="{{ $inputId }}" @endif
        aria-pressed="false"
        data-label-show="Tampilkan password" data-label-hide="Sembunyikan password"
        aria-label="Tampilkan password" title="Tampilkan password"
        style="position:absolute;top:0;bottom:0;right:0;width:2.75rem;display:flex;align-items:center;justify-content:center;padding:0;margin:0;background:transparent;border:0;border-radius:0 .375rem .375rem 0;color:#6b7280;cursor:pointer;">
        {{-- Mata terbuka: password tersembunyi, klik untuk menampilkan --}}
        <svg data-icon="show" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="M2.04 12.32a1 1 0 0 1 0-.64C3.42 7.51 7.36 4.5 12 4.5c4.64 0 8.57 3.01 9.96 7.18.07.21.07.43 0 .64C20.58 16.49 16.64 19.5 12 19.5c-4.64 0-8.57-3.01-9.96-7.18Z"/>
            <circle cx="12" cy="12" r="3"/>
        </svg>
        {{-- Mata dicoret: password terlihat, klik untuk menyembunyikan --}}
        <svg data-icon="hide" hidden xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="M3.98 8.22A10.48 10.48 0 0 0 2.04 12c1.39 4.18 5.32 7.19 9.96 7.19 1.99 0 3.84-.55 5.42-1.51M6.23 6.23A10.45 10.45 0 0 1 12 4.5c4.64 0 8.57 3.01 9.96 7.19a10.52 10.52 0 0 1-4.29 5.35M6.23 6.23 3 3m3.23 3.23 3.65 3.65m7.79 7.79L21 21m-3.33-3.33-3.65-3.65m0 0a3 3 0 1 0-4.24-4.24m4.24 4.24L9.88 9.88"/>
        </svg>
    </button>
</div>

@once
    <style>
        /* Edge/IE menampilkan ikon mata bawaan sendiri; sembunyikan agar tidak dobel dengan tombol di atas. */
        input[type="password"]::-ms-reveal, input[type="password"]::-ms-clear { display: none; }
        [data-password-toggle]:focus-visible { outline: 2px solid #6366f1; outline-offset: -2px; }
        [data-password-toggle]:hover { color: #374151; }
    </style>
    <script>
        (function () {
            if (window.__passwordToggleReady) { return; }
            window.__passwordToggleReady = true;

            function tampil(btn, input, show) {
                // Pertahankan posisi kursor: sebagian peramban mereset seleksi saat tipe input berganti.
                var start = input.selectionStart, end = input.selectionEnd;
                input.type = show ? 'text' : 'password';
                if (start !== null && end !== null) { try { input.setSelectionRange(start, end); } catch (e) {} }

                var label = show ? btn.getAttribute('data-label-hide') : btn.getAttribute('data-label-show');
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                btn.setAttribute('aria-label', label);
                btn.setAttribute('title', label);
                btn.querySelector('[data-icon="show"]').hidden = show;
                btn.querySelector('[data-icon="hide"]').hidden = !show;
            }

            function field(btn) {
                var box = btn.closest('[data-password-field]');
                return box ? box.querySelector('input') : null;
            }

            document.addEventListener('click', function (e) {
                var btn = e.target.closest ? e.target.closest('[data-password-toggle]') : null;
                if (!btn) { return; }
                var input = field(btn);
                if (!input) { return; }
                tampil(btn, input, input.type === 'password');
                input.focus({ preventScroll: true });
            });

            function sembunyikanSemua() {
                document.querySelectorAll('[data-password-toggle]').forEach(function (btn) {
                    var input = field(btn);
                    if (input && input.type !== 'password') { tampil(btn, input, false); }
                });
            }

            // Sebelum form dikirim: kembalikan ke type=password (pengelola password peramban mengenali field-nya)
            // dan agar password tidak tampil di layar saat halaman berikutnya memuat.
            document.addEventListener('submit', sembunyikanSemua, true);
            // Tombol "kembali" (bfcache) tidak boleh memulihkan halaman dengan password yang masih terlihat.
            window.addEventListener('pageshow', function (e) { if (e.persisted) { sembunyikanSemua(); } });
        })();
    </script>
@endonce
