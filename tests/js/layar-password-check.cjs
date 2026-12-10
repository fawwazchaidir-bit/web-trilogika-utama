/*
 * Uji di Chromium sungguhan: layar admin tidak menampilkan password sebagai teks.
 * Dipanggil oleh tests/Feature/Security/LayarPasswordBrowserTest.php: node layar-password-check.cjs <mode> <berkas.html> <rahasia> [json-ekstra]
 *   mode "lms"   : halaman enrollment nyata setelah enroll dengan respons LMS yang berisi kredensial: password dari LMS
 *                  tidak boleh tampil di mana pun; tombol Copy (API clipboard, cadangan execCommand, cadangan manual)
 *                  hanya menyalin teks tanpa password; tombol konfirmasi Enroll/Reset tidak bisa disusupi nama/email
 *   mode "modal" : modal hasil promosi alumni; hanya email + link atur password, tanpa isian password
 * Permintaan jaringan ke luar file:// diblokir (halaman nyata memuat aset dari server yang tidak jalan di sini).
 * Keluar dengan kode 0 bila lulus; selain itu cetak daftar kegagalan dan keluar dengan kode 1.
 */
const { chromium } = require('playwright');

const [mode, berkas, rahasia, ekstra] = process.argv.slice(2);
const gagal = [];
const cek = (kondisi, pesan) => { if (!kondisi) gagal.push(pesan); };

(async () => {
    const browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1100, height: 800 } });
    const galat = [];
    page.on('pageerror', (e) => galat.push(String(e)));
    await page.route(/^https?:/, (r) => r.abort());
    await page.goto('file://' + berkas);

    if (mode === 'lms') {
        const harapan = JSON.parse(ekstra || '{}');
        cek(rahasia !== '', 'argumen rahasia wajib diisi');

        // 1. Password dari LMS tidak ada di mana pun di halaman
        const s = await page.evaluate((rahasia) => ({
            teksTampak: document.body.innerText,
            jumlahDiHtml: document.documentElement.outerHTML.split(rahasia).length - 1,
            inputPassword: document.querySelectorAll('input[type=password]').length,
            kolomBocor: [...document.querySelectorAll('input, textarea')].filter((x) => x.value.includes(rahasia)).map((x) => x.id || x.name),
            atributBocor: [...document.querySelectorAll('*')].filter((e) => [...e.attributes].some((a) => a.value.includes(rahasia))).length,
            adaBlokKredensial: !!document.getElementById('cred-password') || !!document.getElementById('cred-email'),
        }), rahasia);
        cek(s.jumlahDiHtml === 0, 'password dari LMS tidak boleh ada di HTML, ditemukan ' + s.jumlahDiHtml);
        cek(!s.teksTampak.includes(rahasia), 'teks yang terlihat tidak boleh memuat password');
        cek(!/Password\s*:/i.test(s.teksTampak), 'tidak boleh ada teks polos "Password: ..." di halaman');
        cek(!/Kredensial User Baru|Copy Semua/.test(s.teksTampak), 'blok kredensial dan tombol Copy Semua sudah tidak ada');
        cek(s.inputPassword === 0, 'tidak boleh ada input password di halaman');
        cek(s.kolomBocor.length === 0, 'tidak boleh ada kolom berisi password: ' + s.kolomBocor.join(','));
        cek(s.atributBocor === 0, 'tidak boleh ada atribut berisi password');
        cek(!s.adaBlokKredensial, 'elemen cred-password / cred-email tidak boleh ada');

        // 2. Kartu info alamat login dan tombol Copy Pesan per peserta yang sudah enrolled
        cek(s.teksTampak.includes('Alamat login LMS untuk peserta') && s.teksTampak.includes(harapan.url), 'kartu alamat login LMS harus tampil dengan ' + harapan.url);
        // Dipilih lewat isi pesannya (bukan teks tombol), karena label tombol berubah sesaat menjadi "Tersalin!" setelah diklik
        const tombolPesan = page.locator('button[data-salin^="Halo "]');
        cek((await tombolPesan.count()) === harapan.jumlahEnrolled, 'tombol Copy Pesan harus ada di setiap baris enrolled (' + harapan.jumlahEnrolled + ')');
        const pesanBaris = await tombolPesan.evaluateAll((els) => els.map((e) => e.dataset.salin));
        for (const pesan of pesanBaris) {
            cek(/^Halo .+, akun LMS Trilogika Edutama Anda sudah aktif\.\nLogin di: /.test(pesan), 'format pesan peserta salah: ' + pesan);
            cek(pesan.includes('\nLogin di: ' + harapan.url + '\nEmail: '), 'pesan harus memuat alamat login LMS');
            cek(!pesan.includes(rahasia) && !/Password\s*:/i.test(pesan), 'pesan peserta tidak boleh memuat password');
        }
        cek(pesanBaris.some((p) => p.includes(harapan.namaKutip)), 'nama ber-tanda kutip dan HTML harus sampai utuh ke pesan: ' + harapan.namaKutip);

        // 3. Salin lewat API clipboard (disamarkan, merekam teks)
        const kartuTombol = page.locator('button[data-salin="' + harapan.url + '"]');
        await page.evaluate(() => {
            window.__disalin = [];
            window.__execHasil = true;
            Object.defineProperty(navigator, 'clipboard', {
                configurable: true,
                value: { writeText: (t) => { window.__disalin.push(['api', t]); return Promise.resolve(); } },
            });
            document.execCommand = (perintah) => {
                const t = document.querySelector('body > textarea');
                window.__disalin.push(['exec:' + perintah, t ? t.value : null]);
                return window.__execHasil;
            };
        });
        cek(await page.evaluate(() => window.isSecureContext), 'konteks uji harus aman agar jalur API clipboard terpakai');
        const tunggu = (fn, arg) => page.waitForFunction(fn, arg, { timeout: 5000 });
        await kartuTombol.click();
        await tunggu(() => window.__disalin.length === 1);
        let rekam = await page.evaluate(() => window.__disalin);
        cek(rekam[0][0] === 'api' && rekam[0][1] === harapan.url, 'tombol Copy kartu harus menyalin alamat login lewat API clipboard: ' + JSON.stringify(rekam));
        await tunggu(() => document.querySelector('button[data-salin] [data-salin-label]').textContent === 'Tersalin!');
        // Aksesibilitas: hasil salin diumumkan lewat live region, dan nama aksesibel tombol kartu jelas (memuat teks tampak "Copy")
        cek((await page.evaluate(() => document.getElementById('salin-status').textContent)) === 'Tersalin!', 'live region #salin-status harus memuat "Tersalin!" setelah salin berhasil');
        cek(await page.evaluate(() => { const r = document.getElementById('salin-status'); return r.getAttribute('role') === 'status' && r.getAttribute('aria-live') === 'polite'; }), '#salin-status harus role=status aria-live=polite');
        cek((await kartuTombol.getAttribute('aria-label')) === 'Copy alamat login LMS', 'tombol kartu harus punya aria-label "Copy alamat login LMS"');
        cek((await page.locator('button[data-salin] i.bi-clipboard:not([aria-hidden="true"])').count()) === 0, 'ikon tombol salin harus aria-hidden');
        // Label dan status kembali kosong setelah umpan balik (supaya hasil berikutnya dengan teks sama tetap diumumkan)
        await tunggu(() => document.getElementById('salin-status').textContent === '');

        await tombolPesan.first().click();
        await tunggu(() => window.__disalin.length === 2);
        rekam = await page.evaluate(() => window.__disalin);
        cek(rekam[1][0] === 'api' && rekam[1][1] === pesanBaris[0], 'tombol Copy Pesan harus menyalin pesan baris itu lewat API clipboard');

        // 4. Tanpa navigator.clipboard (mis. halaman bukan HTTPS): textarea sementara + execCommand
        await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined }));
        await tombolPesan.first().click();
        await tunggu(() => window.__disalin.length === 3);
        rekam = await page.evaluate(() => window.__disalin);
        cek(rekam[2][0] === 'exec:copy' && rekam[2][1] === pesanBaris[0], 'cadangan execCommand harus menyalin pesan yang sama: ' + JSON.stringify(rekam[2]));
        cek((await page.evaluate(() => document.querySelectorAll('body > textarea').length)) === 0, 'textarea sementara harus dibersihkan');
        cek(await page.evaluate(() => document.getElementById('salin-manual').hidden), 'kotak salin manual tetap tersembunyi bila salin berhasil');

        // 5. execCommand pun gagal: pesan jelas + teks terpilih di kotak salin manual
        await page.evaluate(() => { window.__execHasil = false; });
        await tombolPesan.first().click();
        await tunggu(() => !document.getElementById('salin-manual').hidden);
        const manual = await page.evaluate(() => ({
            nilai: document.getElementById('salin-manual-teks').value,
            label: document.querySelector('button[data-salin] [data-salin-label]') && [...document.querySelectorAll('[data-salin-label]')].map((e) => e.textContent),
        }));
        cek(manual.nilai === pesanBaris[0], 'kotak salin manual harus berisi pesan peserta');
        cek(manual.label.includes('Gagal menyalin'), 'tombol harus memberi tahu bahwa salin gagal');
        cek((await page.evaluate(() => document.getElementById('salin-status').textContent)) === 'Gagal menyalin', 'live region #salin-status harus mengumumkan "Gagal menyalin"');

        // 6. Tombol konfirmasi tidak bisa disusupi nama/email berisi kutip dan kode JS (T-5)
        const dialog = [];
        page.on('dialog', async (d) => { dialog.push({ jenis: d.type(), pesan: d.message() }); await d.dismiss(); });
        await page.locator('form button.btn-primary', { hasText: 'Enroll' }).first().click();
        for (const tombol of await page.locator('button.btn-warning', { hasText: 'Reset Password' }).all()) {
            await tombol.click();
        }
        await page.waitForTimeout(300);
        cek(dialog.every((d) => d.jenis === 'confirm'), 'hanya dialog confirm yang boleh muncul, ditemukan: ' + JSON.stringify(dialog));
        const pesanDialog = dialog.map((d) => d.pesan);
        cek(pesanDialog.includes('Enroll ' + harapan.namaXss + ' ke LMS?'), 'teks confirm Enroll harus memuat nama apa adanya: ' + JSON.stringify(pesanDialog));
        for (const email of harapan.emailEnrolled) {
            cek(pesanDialog.includes('Reset password untuk ' + email + '?'), 'teks confirm Reset harus memuat email apa adanya: ' + email);
        }
        cek(dialog.length === 1 + harapan.emailEnrolled.length, 'jumlah dialog harus sesuai jumlah tombol yang diklik: ' + JSON.stringify(dialog));
    } else if (mode === 'modal') {
        const modal = () => page.evaluate(() => {
            const m = document.getElementById('alumniCredentialModal');
            const tampak = (id) => { const e = document.getElementById(id); return !!e && !e.classList.contains('d-none'); };
            return {
                tampil: m.classList.contains('show'),
                inputPassword: m.querySelectorAll('input[type=password], #alumni-cred-password').length,
                teks: m.innerText,
                email: document.getElementById('alumni-cred-email').value,
                link: document.getElementById('alumni-cred-link').value,
                ok: tampak('alumni-undangan-ok'), gagal: tampak('alumni-undangan-gagal'),
                gagalTanpaLink: tampak('alumni-undangan-gagal-tanpa-link'), linkWrap: tampak('alumni-link-wrap'),
            };
        });
        const tunggu = (fn) => page.waitForFunction(fn, null, { timeout: 5000 });
        const tutup = async () => {
            await page.evaluate(() => bootstrap.Modal.getInstance(document.getElementById('alumniCredentialModal')).hide());
            await tunggu(() => getComputedStyle(document.getElementById('alumniCredentialModal')).display === 'none');
        };
        const buka = async (respons) => {
            await page.evaluate((r) => window.tampilkanUndanganAlumni(r), respons);
            await tunggu(() => document.getElementById('alumniCredentialModal').classList.contains('show'));
            await page.waitForTimeout(400); // selesai transisi fade
        };
        const link = 'http://127.0.0.1/reset-password/TOKENUJI123?email=dewi%40example.test&invite=1';

        // Email gagal, link tersedia: link tampil sebagai fallback (bukan password)
        await buka({ email: 'dewi@example.test', undangan_terkirim: false, link_undangan: link, link_berlaku_menit: 1440 });
        let m = await modal();
        cek(m.tampil, 'modal harus tampil');
        cek(m.inputPassword === 0, 'modal tidak boleh punya isian password');
        cek(!/Password\s*:/i.test(m.teks), 'modal tidak boleh berisi teks "Password: ..."');
        cek(m.email === 'dewi@example.test', 'email harus terisi');
        cek(m.link === link && m.linkWrap, 'link atur password harus tampil saat email gagal');
        cek(m.gagal && !m.ok && !m.gagalTanpaLink, 'hanya peringatan "gagal terkirim" yang tampil');
        cek(/24 jam/.test(m.teks), 'masa berlaku link 24 jam harus tertulis');
        await tutup();
        await tunggu(() => document.getElementById('alumni-cred-link').value === '');

        // Email terkirim: tidak ada link sama sekali
        await buka({ email: 'dewi@example.test', undangan_terkirim: true, link_undangan: null, link_berlaku_menit: null });
        m = await modal();
        cek(m.ok && !m.gagal && !m.linkWrap && m.link === '', 'saat email terkirim hanya pesan sukses tampil, tanpa link');
        cek(m.inputPassword === 0, 'tetap tanpa isian password saat email terkirim');
        await tutup();

        // Email gagal dan link tidak bisa dibuat: arahkan ke Daftar User
        await buka({ email: 'dewi@example.test', undangan_terkirim: false, link_undangan: null, link_berlaku_menit: null });
        m = await modal();
        cek(m.gagalTanpaLink && !m.linkWrap && !m.ok && !m.gagal, 'tanpa link: tampil petunjuk Daftar User');
        await tutup();
    } else {
        gagal.push('mode tidak dikenal: ' + mode);
    }

    cek(galat.length === 0, 'galat JS di halaman: ' + galat.join(' | '));
    await browser.close();

    if (gagal.filter(Boolean).length) {
        console.error(gagal.filter(Boolean).map((g) => 'GAGAL: ' + g).join('\n'));
        process.exit(1);
    }
})().catch((e) => { console.error(e); process.exit(2); });
