<?php

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

/**
 * Layar admin yang berurusan dengan password diuji di Chromium sungguhan (Playwright), bukan sekadar
 * mencocokkan string HTML. Dilewati otomatis bila Node/Playwright tidak terpasang.
 */
function layarPlaywrightTersedia(): bool
{
    $probe = new Process(['node', '-e', "require('playwright')"]);
    try {
        $probe->run();
    } catch (Throwable) {
        return false;
    }

    return $probe->isSuccessful();
}

function jalankanPemeriksaanLayar(string $mode, string $html, string $rahasia = ''): Process
{
    $berkas = tempnam(sys_get_temp_dir(), 'layarpw').'.html';
    file_put_contents($berkas, $html);

    $proses = new Process(['node', base_path('tests/js/layar-password-check.cjs'), $mode, $berkas, $rahasia]);
    $proses->setTimeout(90);
    $proses->run();
    @unlink($berkas);

    return $proses;
}

test('halaman enrollment nyata: kredensial LMS tersamar di peramban, bisa dilihat lalu disamarkan lagi', function () {
    if (! layarPlaywrightTersedia()) {
        $this->markTestSkipped('Node + Playwright tidak tersedia.');
    }

    foreach (['super-admin', 'alumni'] as $role) {
        Role::findOrCreate($role);
    }
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    config(['services.lms.url' => 'https://lms.example.test/api', 'services.lms.api_key' => 'kunci-uji']);
    Http::fake(['lms.example.test/*' => Http::response(['credentials' => ['email' => 'peserta@example.test', 'password' => 'RahasiaLms-7788']])]);

    $program = Program::create(['title' => 'Kelas LMS', 'harga' => 1000000, 'content' => 'x', 'status' => 'active', 'lms_course_id' => 77]);
    $pesanan = PesanProgram::unguarded(fn () => PesanProgram::create([
        'id_program' => $program->id, 'nama' => 'Peserta Lms', 'email' => 'peserta@example.test', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1', 'nama_sekolah' => 'Univ Uji',
    ]));
    $pesanan->forceFill(['status' => 'paid_full', 'harga' => 1000000])->save();

    $html = $this->actingAs($admin)->from(route('admin.enrollment.index'))->followingRedirects()
        ->post(route('admin.enrollment.store'), ['payment_id' => $pesanan->id])->assertOk()->getContent();

    $proses = jalankanPemeriksaanLayar('lms', $html, 'RahasiaLms-7788');

    expect($proses->isSuccessful())->toBeTrue($proses->getErrorOutput().$proses->getOutput());
});

test('modal hasil promosi alumni di peramban: tanpa isian password, link hanya saat email gagal dan hilang saat ditutup', function () {
    if (! layarPlaywrightTersedia()) {
        $this->markTestSkipped('Node + Playwright tidak tersedia.');
    }

    $mazer = public_path('mazer/assets');
    $halaman = '<!doctype html><html><head><meta charset="utf-8"><title>uji</title>'
        .'<link rel="stylesheet" href="file://'.$mazer.'/css/main/app.css"></head><body>'
        .Blade::render("@include('pesan_program.partials.alumni-undangan-modal')")
        // urutan sama dengan layout admin: bootstrap dulu, jQuery sesudahnya
        .'<script src="file://'.$mazer.'/js/bootstrap.js"></script>'
        .'<script src="file://'.$mazer.'/extensions/jquery/jquery.min.js"></script>'
        .'</body></html>';

    $proses = jalankanPemeriksaanLayar('modal', $halaman);

    expect($proses->isSuccessful())->toBeTrue($proses->getErrorOutput().$proses->getOutput());
});
