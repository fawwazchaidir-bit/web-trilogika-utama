{{--
    Isian password dengan tombol "tampilkan/sembunyikan".

    Pakai ini untuk SEMUA input password (test tata-letak melarang <input type="password"> mentah di view lain).

    Props:
      variant      'tailwind' (bawaan, halaman Breeze) | 'bootstrap' (halaman alumni/admin berbasis Bootstrap)
      wrapperClass kelas untuk pembungkus (taruh margin/lebar di sini, mis. "mt-1 w-3/4"), bukan di input,
                   supaya tombol mata tetap sejajar dengan kotak input.

      secret       HANYA untuk layar kredensial sekali-tampil yang password-nya dibuat sistem lain (kredensial LMS):
                   nilai dirender sebagai value input TERSAMAR yang read-only, tidak pernah sebagai teks polos.
                   Dipakai terbatas: tes arsitektur (LayarPasswordTeksTest) hanya mengizinkan view yang di-whitelist.

    Atribut lain (id, name, class, autocomplete, required, ...) diteruskan ke <input>.
    Tanpa `secret`, nilai password TIDAK PERNAH dirender balik ke HTML (atribut value dibuang, walau dikirim pemanggil).

    Tata letak memakai inline style agar tidak bergantung pada build Tailwind (warna tombol ada di <style>,
    supaya :hover dan mode gelap bisa bekerja). Skrip dimuat sekali per halaman (blok once di bawah) dan memakai
    event delegation, jadi aman untuk banyak field dan untuk modal Alpine.

    Aksesibilitas: label tombol TETAP ("Tampilkan password"); status dibawa oleh aria-pressed. Fokus tidak
    dipindah saat tombol ditekan lewat keyboard.
--}}
@props(['variant' => 'tailwind', 'wrapperClass' => '', 'secret' => null])

@php
    $isBootstrap = $variant === 'bootstrap';
    // id sudah ter-escape saat masuk ke attribute bag; decode dulu agar {{ }} tidak meng-escape dua kali.
    $inputId = html_entity_decode((string) $attributes->get('id'), ENT_QUOTES);
    $defaultClass = $isBootstrap
        ? 'form-control'
        : 'block w-full border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-indigo-500 dark:focus:border-indigo-600 focus:ring-indigo-500 dark:focus:ring-indigo-600 rounded-md shadow-sm';
    // Ruang untuk tombol di kanan. background-image dimatikan agar ikon "is-invalid" Bootstrap tidak menimpa tombol.
    $inputStyle = 'padding-right:2.75rem;'.($isBootstrap ? 'background-image:none;' : '');
@endphp

<div data-password-field data-variant="{{ $isBootstrap ? 'bootstrap' : 'tailwind' }}" class="{{ $wrapperClass }}" style="position:relative;">
    <input type="password" {!! $attributes->except(['type', 'value'])->merge(['class' => $defaultClass, 'style' => $inputStyle]) !!}
        @if ($secret !== null) value="{{ $secret }}" readonly @endif>
    <button type="button" data-password-toggle
        @if ($inputId !== '') aria-controls="{{ $inputId }}" @endif
        aria-pressed="false"
        aria-label="Tampilkan password" title="Tampilkan password"
        style="position:absolute;top:0;bottom:0;right:0;width:2.75rem;display:flex;align-items:center;justify-content:center;padding:0;margin:0;background:transparent;border:0;border-radius:0 .375rem .375rem 0;cursor:pointer;">
        {{-- Mata terbuka: password tersembunyi, klik untuk menampilkan --}}
        <svg data-icon="show" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="M2.04 12.32a1 1 0 0 1 0-.64C3.42 7.51 7.36 4.5 12 4.5c4.64 0 8.57 3.01 9.96 7.18.07.21.07.43 0 .64C20.58 16.49 16.64 19.5 12 19.5c-4.64 0-8.57-3.01-9.96-7.18Z"/>
            <circle cx="12" cy="12" r="3"/>
        </svg>
        {{-- Mata dicoret: password terlihat, klik untuk menyembunyikan --}}
        <svg data-icon="hide" style="display:none" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="M3.98 8.22A10.48 10.48 0 0 0 2.04 12c1.39 4.18 5.32 7.19 9.96 7.19 1.99 0 3.84-.55 5.42-1.51M6.23 6.23A10.45 10.45 0 0 1 12 4.5c4.64 0 8.57 3.01 9.96 7.19a10.52 10.52 0 0 1-4.29 5.35M6.23 6.23 3 3m3.23 3.23 3.65 3.65m7.79 7.79L21 21m-3.33-3.33-3.65-3.65m0 0a3 3 0 1 0-4.24-4.24m4.24 4.24L9.88 9.88"/>
        </svg>
    </button>
</div>

@once
    <style>
        /* Edge/IE menampilkan ikon mata bawaan sendiri; sembunyikan agar tidak dobel dengan tombol di atas. */
        input[type="password"]::-ms-reveal, input[type="password"]::-ms-clear { display: none; }
        [data-password-toggle] { color: #6b7280; }
        [data-password-toggle]:hover { color: #374151; }
        [data-password-toggle]:focus-visible { outline: 2px solid #6366f1; outline-offset: -2px; }
        /* Mode gelap hanya untuk varian Tailwind (halaman Bootstrap/alumni selalu terang). */
        @media (prefers-color-scheme: dark) {
            [data-password-field][data-variant="tailwind"] [data-password-toggle] { color: #9ca3af; }
            [data-password-field][data-variant="tailwind"] [data-password-toggle]:hover { color: #e5e7eb; }
        }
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

                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                // <svg> tidak punya properti .hidden (itu milik HTMLElement), jadi pakai style.display.
                btn.querySelector('[data-icon="show"]').style.display = show ? 'none' : '';
                btn.querySelector('[data-icon="hide"]').style.display = show ? '' : 'none';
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
                // Klik pointer/sentuh: kembalikan fokus ke input agar pengguna bisa lanjut mengetik.
                // Aktivasi keyboard (detail === 0): biarkan fokus di tombol supaya bisa ditekan lagi.
                if (e.detail !== 0) { input.focus({ preventScroll: true }); }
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

            // Field yang ikut tersembunyi (mis. modal Alpine ditutup) tidak boleh tetap "terbuka" saat dibuka lagi.
            var menunggu = false;
            function sembunyikanYangTakTampak() {
                menunggu = false;
                document.querySelectorAll('[data-password-toggle]').forEach(function (btn) {
                    var input = field(btn);
                    if (input && input.type !== 'password' && input.getClientRects().length === 0) { tampil(btn, input, false); }
                });
            }
            if (window.MutationObserver) {
                new MutationObserver(function () {
                    if (menunggu) { return; }
                    menunggu = true;
                    (window.requestAnimationFrame || window.setTimeout)(sembunyikanYangTakTampak);
                }).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['style', 'class', 'hidden'] });
            }
        })();
    </script>
@endonce
