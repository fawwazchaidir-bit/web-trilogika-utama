/*
 * Uji di Chromium sungguhan: layar admin tidak menampilkan password sebagai teks.
 * Dipanggil oleh tests/Feature/Security/LayarPasswordBrowserTest.php: node layar-password-check.cjs <mode> <berkas.html> <rahasia>
 *   mode "lms"   : halaman enrollment nyata (alert "Kredensial User Baru"); password harus tersamar dan bisa dilihat/disembunyikan
 *   mode "modal" : modal hasil promosi alumni; hanya email + link atur password, tanpa isian password
 * Permintaan jaringan ke luar file:// diblokir (halaman nyata memuat aset dari server yang tidak jalan di sini).
 * Keluar dengan kode 0 bila lulus; selain itu cetak daftar kegagalan dan keluar dengan kode 1.
 */
const { chromium } = require('playwright');

const [mode, berkas, rahasia] = process.argv.slice(2);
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
        const baca = () => page.evaluate((rahasia) => {
            const i = document.getElementById('cred-password');
            return {
                type: i.type, readOnly: i.readOnly, value: i.value,
                teksTampak: document.body.innerText,
                inputBocor: [...document.querySelectorAll('input')]
                    .filter((x) => x.type !== 'password' && x.value.includes(rahasia)).map((x) => x.id || x.name),
                jumlahDiHtml: document.documentElement.outerHTML.split(rahasia).length - 1,
            };
        }, rahasia);

        let s = await baca();
        cek(s.type === 'password', 'awalnya input kredensial harus type=password, bukan ' + s.type);
        cek(s.readOnly, 'input kredensial harus read-only');
        cek(s.value === rahasia, 'nilai input harus tetap utuh agar Copy berfungsi');
        cek(!s.teksTampak.includes(rahasia), 'teks yang terlihat di halaman tidak boleh memuat password');
        cek(!/Password\s*:/i.test(s.teksTampak), 'tidak boleh ada teks polos "Password: ..." di halaman');
        cek(s.inputBocor.length === 0, 'tidak boleh ada input non-password berisi password: ' + s.inputBocor.join(','));
        cek(s.jumlahDiHtml === 1, 'password hanya boleh muncul sekali di HTML (value input tersamar), ditemukan ' + s.jumlahDiHtml);

        const tombol = page.locator('#cred-password').locator('xpath=..').locator('[data-password-toggle]');
        await tombol.click();
        s = await baca();
        cek(s.type === 'text', 'klik mata harus menampilkan password');
        await tombol.click();
        s = await baca();
        cek(s.type === 'password', 'klik mata lagi harus menyamarkan password kembali');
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
