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

function jalankanPemeriksaanLayar(string $mode, string $html, string $rahasia = '', array $ekstra = []): Process
{
    $berkas = tempnam(sys_get_temp_dir(), 'layarpw').'.html';
    file_put_contents($berkas, $html);

    $proses = new Process(['node', base_path('tests/js/layar-password-check.cjs'), $mode, $berkas, $rahasia, json_encode($ekstra)]);
    $proses->setTimeout(90);
    $proses->run();
    @unlink($berkas);

    return $proses;
}

test('halaman enrollment nyata: kredensial dari LMS tidak pernah tampil di peramban, tombol Copy dan confirm aman', function () {
    if (! layarPlaywrightTersedia()) {
        $this->markTestSkipped('Node + Playwright tidak tersedia.');
    }

    foreach (['super-admin', 'alumni'] as $role) {
        Role::findOrCreate($role);
    }
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    config(['services.lms.url' => 'https://lms.example.test/api', 'services.lms.api_key' => 'kunci-uji', 'services.lms.login_url' => null]);
    // LMS lama yang masih mengirim password awal dalam teks polos
    Http::fake(['lms.example.test/*' => Http::response([
        'credentials' => ['email' => 'peserta@example.test', 'password' => 'RahasiaLms-7788'],
        'data' => ['is_new_user' => true, 'credentials' => ['password' => 'RahasiaLms-7788']],
    ])]);

    $program = Program::create(['title' => 'Kelas LMS', 'harga' => 1000000, 'content' => 'x', 'status' => 'active', 'lms_course_id' => 77]);
    $buat = function (array $isi) use ($program) {
        $pesanan = PesanProgram::unguarded(fn () => PesanProgram::create(array_merge([
            'id_program' => $program->id, 'no_hp' => '081234567890',
            'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
            'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1', 'nama_sekolah' => 'Univ Uji',
        ], $isi)));
        $pesanan->forceFill(['status' => 'paid_full', 'harga' => 1000000])->save();

        return $pesanan;
    };

    $namaXss = "x');alert(1);//";
    $emailXss = "o');alert(2);//@example.test";
    $namaKutip = 'Dua "Kutip" <b>tebal</b>';

    $diEnroll = $buat(['nama' => 'Peserta Lms', 'email' => 'peserta@example.test']);
    $buat(['nama' => $namaXss, 'email' => 'xss@example.test']);
    $buat(['nama' => $namaKutip, 'email' => $emailXss])->forceFill(['lms_enrolled_at' => now()])->save();

    // Enroll lewat controller: respons LMS berisi kredensial, lalu halaman hasil redirect-nya diperiksa di Chromium
    $html = $this->actingAs($admin)->from(route('admin.enrollment.index'))->followingRedirects()
        ->post(route('admin.enrollment.store'), ['payment_id' => $diEnroll->id])->assertOk()->getContent();

    $proses = jalankanPemeriksaanLayar('lms', $html, 'RahasiaLms-7788', [
        'url' => 'https://lms.example.test/login',
        'jumlahEnrolled' => 2,
        'namaXss' => $namaXss,
        'namaKutip' => $namaKutip,
        'emailEnrolled' => ['peserta@example.test', $emailXss],
    ]);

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
