<?php

use Illuminate\Support\Facades\Blade;
use Symfony\Component\Process\Process;

/**
 * Perilaku JS tombol tampilkan/sembunyikan password diuji di Chromium sungguhan (Playwright),
 * bukan sekadar mencocokkan string HTML. Dilewati otomatis bila Node/Playwright tidak terpasang.
 */
function playwrightTersedia(): bool
{
    $probe = new Process(['node', '-e', "require('playwright')"]);
    try {
        $probe->run();
    } catch (Throwable) {
        return false;
    }

    return $probe->isSuccessful();
}

test('perilaku tombol di peramban: ikon, aria, keyboard, kursor, hover, submit, bfcache, modal', function () {
    if (! playwrightTersedia()) {
        $this->markTestSkipped('Node + Playwright tidak tersedia.');
    }

    $komponen = Blade::render(<<<'BLADE'
        <form id="f" action="#" method="post">
            <x-password-input id="a" name="a" class="block w-full" wrapper-class="mt-1" />
            <x-password-input id="b" name="b" class="block w-full" wrapper-class="mt-1" />
        </form>
        <div id="modal"><x-password-input id="c" name="c" class="block w-full" /></div>
    BLADE);

    $berkas = tempnam(sys_get_temp_dir(), 'pwtoggle').'.html';
    file_put_contents($berkas, '<!doctype html><html><head><meta charset="utf-8"><title>uji</title></head><body style="margin:24px;width:420px">'.$komponen.'</body></html>');

    $proses = new Process(['node', base_path('tests/js/password-toggle-check.cjs'), $berkas]);
    $proses->setTimeout(90);
    $proses->run();
    @unlink($berkas);

    expect($proses->isSuccessful())->toBeTrue($proses->getErrorOutput().$proses->getOutput());
});
