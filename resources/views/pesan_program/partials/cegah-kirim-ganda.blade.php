{{--
    Pencegah kirim ganda untuk formulir yang menulis uang (form[data-cegah-ganda]): sesudah dikirim, tombol kirimnya dimatikan
    dan kiriman kedua diabaikan. Ini kenyamanan di sisi peramban; penjaga yang sebenarnya ada di server
    (PembayaranService::tolakBilaKembar), karena klik ganda yang cepat tetap bisa lolos dari skrip ini.
    Dipasang SETELAH skrip halaman yang punya konfirmasi sendiri (mis. pembatalan pesanan), supaya konfirmasi yang dibatalkan
    admin (preventDefault) tidak mematikan tombol.
--}}
<script>
    (function () {
        var selektorTombol = 'button[type="submit"], button:not([type])';

        function pulihkan(form) {
            delete form.dataset.terkirim;
            form.querySelectorAll(selektorTombol).forEach(function (tombol) { tombol.disabled = false; });
        }

        document.querySelectorAll('form[data-cegah-ganda]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (event.defaultPrevented) { return; }

                if (form.dataset.terkirim === '1') {
                    event.preventDefault();
                    return;
                }

                form.dataset.terkirim = '1';
                // Dimatikan sesudah peramban selesai mengambil isian formulir (tombol yang sudah mati tidak ikut terkirim)
                setTimeout(function () {
                    form.querySelectorAll(selektorTombol).forEach(function (tombol) { tombol.disabled = true; });
                }, 0);
            });
        });

        // Kembali lewat tombol "back" bisa memulihkan halaman dari cache dengan tombol masih mati
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                document.querySelectorAll('form[data-cegah-ganda]').forEach(pulihkan);
            }
        });
    })();
</script>
