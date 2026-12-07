/*
 * Uji perilaku tombol tampilkan/sembunyikan password di peramban sungguhan (Playwright + Chromium).
 * Dipanggil oleh tests/Feature/Auth/PasswordToggleBrowserTest.php dengan satu argumen: path file HTML.
 * Keluar dengan kode 0 bila semua pemeriksaan lulus; selain itu cetak daftar kegagalan dan keluar dengan kode 1.
 */
const { chromium } = require('playwright');

const gagal = [];
const cek = (kondisi, pesan) => { if (!kondisi) gagal.push(pesan); };

(async () => {
    const browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1000, height: 700 } });
    const galatKonsol = [];
    page.on('pageerror', (e) => galatKonsol.push(String(e)));
    page.on('console', (m) => { if (m.type() === 'error') galatKonsol.push(m.text()); });
    await page.goto('file://' + process.argv[2]);

    const keadaan = (id) => page.evaluate((id) => {
        const input = document.getElementById(id);
        const btn = input.closest('[data-password-field]').querySelector('[data-password-toggle]');
        const tampak = (sel) => getComputedStyle(btn.querySelector(sel)).display !== 'none';
        return {
            type: input.type, value: input.value,
            pressed: btn.getAttribute('aria-pressed'), label: btn.getAttribute('aria-label'),
            ikonMata: tampak('[data-icon="show"]'), ikonCoret: tampak('[data-icon="hide"]'),
            fokusDiInput: document.activeElement === input, fokusDiTombol: document.activeElement === btn,
            warna: getComputedStyle(btn).color,
        };
    }, id);
    const tombol = (id) => page.locator(`#${id}`).locator('xpath=..').locator('[data-password-toggle]');

    // 1. Keadaan awal
    for (const id of ['a', 'b', 'c']) {
        const s = await keadaan(id);
        cek(s.type === 'password', `${id}: awalnya harus type=password`);
        cek(s.ikonMata && !s.ikonCoret, `${id}: awalnya hanya ikon mata yang tampak`);
        cek(s.pressed === 'false', `${id}: aria-pressed awal harus false`);
    }

    // 2. Klik mouse: tipe, ikon, aria, fokus, field lain tidak ikut
    await page.fill('#a', 'rahasia123');
    await tombol('a').click();
    let a = await keadaan('a'), b = await keadaan('b');
    cek(a.type === 'text' && a.value === 'rahasia123', `a: setelah klik harus type=text & nilai utuh (${a.type}/${a.value})`);
    cek(a.pressed === 'true', 'a: aria-pressed harus true setelah klik');
    cek(a.label === 'Tampilkan password', `a: label tombol harus tetap (${a.label})`);
    cek(!a.ikonMata && a.ikonCoret, `a: ikon HARUS berganti ke mata dicoret (mata=${a.ikonMata}, coret=${a.ikonCoret})`);
    cek(a.fokusDiInput, 'a: klik mouse mengembalikan fokus ke input');
    cek(b.type === 'password' && b.ikonMata && !b.ikonCoret, 'b: tidak boleh ikut berubah');

    // 3. Klik lagi: kembali tersembunyi
    await tombol('a').click();
    a = await keadaan('a');
    cek(a.type === 'password' && a.pressed === 'false' && a.ikonMata && !a.ikonCoret, 'a: klik kedua harus mengembalikan ke tersembunyi + ikon mata');

    // 4. Keyboard: Enter & Space menoggle, fokus tetap di tombol agar bisa ditekan lagi
    await tombol('b').focus();
    await page.keyboard.press('Enter');
    b = await keadaan('b');
    cek(b.type === 'text' && b.fokusDiTombol, `b: Enter harus menampilkan dan fokus tetap di tombol (type=${b.type}, fokusTombol=${b.fokusDiTombol})`);
    await page.keyboard.press('Space');
    b = await keadaan('b');
    cek(b.type === 'password' && b.fokusDiTombol, 'b: Space harus menyembunyikan lagi dan fokus tetap di tombol');

    // 5. Posisi kursor dipertahankan
    await page.fill('#a', '');
    await page.click('#a');
    await page.keyboard.type('abcdef');
    await page.evaluate(() => document.getElementById('a').setSelectionRange(3, 3));
    await tombol('a').click();
    await page.keyboard.type('X');
    a = await keadaan('a');
    cek(a.value === 'abcXdef', `a: kursor harus tetap di tengah setelah toggle (nilai=${a.value})`);
    await tombol('a').click();

    // 6. Hover mengubah warna (aturan :hover tidak boleh dikalahkan inline style)
    await tombol('b').hover();
    const hover = await keadaan('b');
    cek(hover.warna === 'rgb(55, 65, 81)', `b: warna saat hover harus #374151 (dapat ${hover.warna})`);
    await page.mouse.move(0, 0);
    const diam = await keadaan('b');
    cek(diam.warna === 'rgb(107, 114, 128)', `b: warna normal harus #6b7280 (dapat ${diam.warna})`);

    // 7. Submit: semua field kembali type=password SEBELUM form terkirim
    await tombol('a').click();
    await tombol('b').click();
    const saatSubmit = await page.evaluate(() => new Promise((resolve) => {
        const f = document.getElementById('f');
        f.addEventListener('submit', (e) => { e.preventDefault(); resolve([...f.querySelectorAll('input')].map((i) => i.type)); });
        f.requestSubmit();
    }));
    cek(saatSubmit.every((t) => t === 'password'), `submit: semua field harus password saat terkirim (${saatSubmit})`);
    a = await keadaan('a');
    cek(a.pressed === 'false' && a.ikonMata && !a.ikonCoret, 'submit: ikon & aria-pressed ikut kembali');

    // 8. pageshow dari bfcache
    await tombol('a').click();
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
    a = await keadaan('a');
    cek(a.type === 'password', 'pageshow(persisted): field harus kembali tersembunyi');

    // 9. Field di dalam modal yang ditutup tidak boleh tetap terbuka
    await tombol('c').click();
    let c = await keadaan('c');
    cek(c.type === 'text', 'c: harus terbuka sebelum modal ditutup');
    await page.evaluate(() => { document.getElementById('modal').style.display = 'none'; });
    await page.waitForTimeout(150);
    await page.evaluate(() => { document.getElementById('modal').style.display = ''; });
    c = await keadaan('c');
    cek(c.type === 'password' && c.ikonMata && !c.ikonCoret, `c: setelah modal ditutup lalu dibuka field harus tersembunyi lagi (type=${c.type})`);

    cek(galatKonsol.length === 0, `galat JS/konsol: ${galatKonsol.join(' | ')}`);

    await browser.close();
    if (gagal.length) { console.error('GAGAL:\n- ' + gagal.join('\n- ')); process.exit(1); }
    console.log('OK');
})().catch((e) => { console.error('GAGAL (pengecualian): ' + e.stack); process.exit(1); });
