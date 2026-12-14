<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Models\Setting;
use App\Support\AuditLog;
use App\Support\FiturModul;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ModulFixtures as F;

/**
 * Halaman Setting > Modul & Fitur (admin.modul.*): butir 6 (akses, alasan wajib, modul tak dikenal 404), butir 7 (jejak
 * audit fitur_modul_diubah yang terbaca di Log Aktivitas, K1), butir 9 (jumlah draft dihitung di server, K9), dan
 * validasi alasan (maks 200 karakter multibyte).
 */
beforeEach(function () {
    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();
});

function fmMatikan(?string $alasan = 'Surat dipindah ke Portal', array $lain = []): Illuminate\Testing\TestResponse
{
    return test()->actingAs(test()->superAdmin)->post(route('admin.modul.update', 'surat'), array_filter(
        ['aktif' => '0', 'alasan' => $alasan] + $lain,
        fn ($nilai) => $nilai !== null
    ));
}

/** Permintaan DataTables ke halaman Log Aktivitas. */
function fmLogTabel(array $filter = [])
{
    $param = $filter + [
        'draw' => 1, 'start' => 0, 'length' => 100,
        'search' => ['value' => '', 'regex' => 'false'],
        'order' => [['column' => 0, 'dir' => 'desc']],
        'columns' => [
            ['data' => 'created_at', 'name' => 'created_at', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'pelaku', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'jenis', 'name' => 'log_name', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'event', 'name' => 'event', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'objek', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'ip_address', 'name' => 'ip_address', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'detail', 'searchable' => 'false', 'orderable' => 'false'],
        ],
    ];

    $respons = test()->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.activity-log.index').'?'.http_build_query($param));
    test()->flushHeaders(); // permintaan halaman berikutnya bukan AJAX

    return $respons;
}

// ---- Butir 6: akses dan alur ----

test('butir 6: admin biasa 403 pada halaman dan aksi Modul & Fitur, dan tidak ada yang berubah', function () {
    $this->actingAs($this->admin)->get(route('admin.modul.index'))->assertForbidden();
    $this->actingAs($this->admin)->post(route('admin.modul.update', 'surat'), ['aktif' => '0', 'alasan' => 'Coba-coba'])->assertForbidden();
    $this->actingAs(F::alumni())->get(route('admin.modul.index'))->assertForbidden();

    expect(FiturModul::aktif('surat'))->toBeTrue()->and(Setting::count())->toBe(0);
});

test('butir 6: tamu diarahkan ke login', function () {
    $this->get(route('admin.modul.index'))->assertRedirect('/login');
    $this->post(route('admin.modul.update', 'surat'), ['aktif' => '0', 'alasan' => 'x'])->assertRedirect('/login');
});

test('butir 6: super-admin membuka halaman: satu kartu per modul dengan status, deskripsi, dan form', function () {
    $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))
        ->assertOk()
        ->assertSee('Modul &amp; Fitur', false)
        ->assertSee('Surat Digital')
        ->assertSee('Pembuatan, penerbitan, dan arsip surat. Verifikasi QR publik tetap aktif.')
        ->assertSee('data-modul="surat"', false)
        ->assertSee(route('admin.modul.update', 'surat'), false)
        ->assertViewHas('modul', fn (array $modul) => count($modul) === count(FiturModul::DAFTAR) && $modul[0]['kunci'] === 'surat' && $modul[0]['aktif'] === true);
});

test('butir 6: super-admin mematikan dengan alasan lalu menyalakan; halaman memuat "Nonaktif sejak {tanggal} oleh {nama}" ter-escape', function () {
    Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::parse('2026-12-14 09:30:00', 'Asia/Jakarta'));

    fmMatikan()->assertRedirect(route('admin.modul.index'))->assertSessionHas('success');
    expect(FiturModul::aktif('surat'))->toBeFalse();

    $halaman = $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk();
    $halaman->assertSee('Nonaktif sejak 14 Desember 2026 oleh Super O&#039;Brien &amp; Rekan', false)
        ->assertDontSee("Super O'Brien & Rekan", false);

    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', 'surat'), ['aktif' => '1'])
        ->assertRedirect(route('admin.modul.index'))->assertSessionHas('success');
    expect(FiturModul::aktif('surat'))->toBeTrue();

    Illuminate\Support\Carbon::setTestNow();
});

test('butir 6: mematikan tanpa alasan, alasan kosong, atau alasan spasi saja ditolak (wajib), fitur tetap aktif', function (?string $alasan) {
    fmMatikan($alasan)->assertSessionHasErrors('alasan');

    expect(FiturModul::aktif('surat'))->toBeTrue()->and(Setting::count())->toBe(0);
})->with([null, '', '   ']);

test('butir 6: alasan wajib juga untuk aktif=false (JSON) dan aktif=0 di semua bentuknya', function (mixed $aktif) {
    $this->actingAs($this->superAdmin)->postJson(route('admin.modul.update', 'surat'), ['aktif' => $aktif])
        ->assertUnprocessable()->assertJsonValidationErrors('alasan');

    expect(FiturModul::aktif('surat'))->toBeTrue();
})->with([false, 0, '0', 'false']);

test('butir 6: menyalakan tidak butuh alasan; alasan opsional boleh diisi', function () {
    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');

    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', 'surat'), ['aktif' => '1'])->assertSessionHasNoErrors();
    expect(FiturModul::aktif('surat'))->toBeTrue();

    FiturModul::atur('surat', false, $this->superAdmin, 'Uji');
    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', 'surat'), ['aktif' => '1', 'alasan' => 'Portal bermasalah'])->assertSessionHasNoErrors();
    expect(Activity::where('event', 'fitur_modul_diubah')->latest('id')->first()->properties['alasan'])->toBe('Portal bermasalah');
});

test('butir 6: aktif wajib dan harus boolean', function (mixed $aktif) {
    $this->actingAs($this->superAdmin)->postJson(route('admin.modul.update', 'surat'), ['aktif' => $aktif, 'alasan' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('aktif');

    expect(FiturModul::aktif('surat'))->toBeTrue();
})->with([null, 'mungkin', 'tidak', [[1]], 2]);

test('butir 6: modul tak dikenal 404 (juga untuk masukan yang tidak valid), tanpa cache atau data tertulis', function (string $modul) {
    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', $modul), ['aktif' => '0', 'alasan' => 'x'])->assertNotFound();
    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', $modul), [])->assertNotFound();

    expect(Cache::has("fitur_modul:{$modul}"))->toBeFalse()
        ->and(Setting::count())->toBe(0)
        ->and(Activity::where('event', 'fitur_modul_diubah')->count())->toBe(0);
})->with(['tidak-ada', 'SURAT', 'surat%20', '..%2F..%2Fx', '1']);

test('butir 6: menekan tombol yang keadaannya sudah sama tidak mengubah apa pun dan memberi peringatan', function () {
    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', 'surat'), ['aktif' => '1'])
        ->assertRedirect(route('admin.modul.index'))
        ->assertSessionHas('warning', 'Fitur Surat Digital sudah aktif. Tidak ada yang diubah.');

    fmMatikan();
    fmMatikan('Kedua kali')->assertSessionHas('warning', 'Fitur Surat Digital sudah nonaktif. Tidak ada yang diubah.');

    expect(Activity::where('event', 'fitur_modul_diubah')->count())->toBe(1);
});

// ---- Alasan: maksimal 200 karakter, dihitung per karakter ----

test('K9: alasan maksimal 200 karakter dihitung per karakter (multibyte), di server', function (string $karakter) {
    fmMatikan(str_repeat($karakter, 201))->assertSessionHasErrors(['alasan' => 'Alasan maksimal 200 karakter.']);
    expect(FiturModul::aktif('surat'))->toBeTrue();

    fmMatikan(str_repeat($karakter, 200))->assertSessionHasNoErrors();
    expect(FiturModul::aktif('surat'))->toBeFalse()
        ->and(mb_strlen(Activity::where('event', 'fitur_modul_diubah')->latest('id')->first()->properties['alasan']))->toBe(200);
})->with([
    'ASCII' => ['a'],
    'huruf beraksen (2 byte)' => ['é'],
    'aksara Jepang (3 byte)' => ['あ'],
    'emoji (4 byte)' => ['😀'],
]);

// ---- Butir 7: jejak audit (K1) ----

test('butir 7: mematikan mencatat fitur_modul_diubah di activity_log (modul, aktif, alasan, pelaku), menyalakan juga', function () {
    fmMatikan('Surat dipindah ke Portal per 14 Des 2026');
    $this->actingAs($this->superAdmin)->post(route('admin.modul.update', 'surat'), ['aktif' => '1']);

    $baris = Activity::where('event', 'fitur_modul_diubah')->orderBy('id')->get();
    expect($baris)->toHaveCount(2);

    [$mati, $nyala] = [$baris[0], $baris[1]];
    expect($mati->log_name)->toBe('admin')
        ->and($mati->causer_id)->toBe($this->superAdmin->id)
        ->and($mati->causer_type)->toBe(App\Models\User::class)
        ->and($mati->properties->toArray())->toBe(['modul' => 'surat', 'aktif' => false, 'alasan' => 'Surat dipindah ke Portal per 14 Des 2026'])
        ->and($mati->ip_address)->not->toBeNull()
        ->and($nyala->properties->toArray())->toBe(['modul' => 'surat', 'aktif' => true, 'alasan' => null]);
});

test('butir 7: baris itu terbaca di halaman Log Aktivitas (tabel, filter event, dan label di dropdown)', function () {
    fmMatikan('Surat dipindah ke Portal');

    expect(ActivityLogController::EVENTS)->toContain('fitur_modul_diubah')
        ->and(ActivityLogController::EVENT_LABEL)->toHaveKey('fitur_modul_diubah');

    $tabel = fmLogTabel(['event' => 'fitur_modul_diubah'])->assertOk();
    $baris = collect($tabel->json('data'))->where('event', 'fitur_modul_diubah');
    expect($baris)->toHaveCount(1);

    $detail = json_decode($baris->first()['detail'], true);
    expect($detail['properties'])->toBe(['modul' => 'surat', 'aktif' => false, 'alasan' => 'Surat dipindah ke Portal'])
        ->and($baris->first()['pelaku'])->toContain(e(F::NAMA_SUPER_ADMIN));

    $this->get(route('admin.activity-log.index'))->assertOk()->assertSee('Fitur modul dinyalakan atau dimatikan');
});

test('butir 7 (K1): nilai fitur_surat_aktif terbaca di log data (daftar putih), kunci pendamping disembunyikan', function () {
    expect(AuditLog::LOGGABLE_SETTING_KEYS)->toContain('fitur_surat_aktif');

    fmMatikan('Uji');

    $nilai = Activity::where('subject_type', Setting::class)->get()
        ->mapWithKeys(fn ($a) => [$a->properties['attributes']['key'] => $a->properties['attributes']['value']]);

    expect($nilai['fitur_surat_aktif'])->toBe('0')
        ->and($nilai['fitur_surat_diubah_oleh'])->toBe(AuditLog::HIDDEN)
        ->and($nilai['fitur_surat_diubah_at'])->toBe(AuditLog::HIDDEN);
});

// ---- Butir 9: jumlah draft dihitung di server ----

test('butir 9: jumlah draft belum terbit dihitung di server dan masuk ke teks dialog (hanya draft, bukan surat terbit)', function () {
    foreach (range(1, 3) as $_) {
        F::surat('draft');
    }
    foreach (range(1, 2) as $i) {
        F::surat('published', ['nomor_surat' => "00{$i}/TE-EKS/XII/2026"]);
    }

    $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))
        ->assertOk()
        ->assertViewHas('modul', fn (array $modul) => $modul[0]['dampak'] === ['jumlah_draft' => 3])
        ->assertSee('Ada 3 draft surat belum terbit; draft tetap tersimpan', false)
        ->assertSee('data-dampak-draft="3"', false);
});

test('butir 9: tanpa draft tidak ada kalimat jumlah draft', function () {
    F::surat('published', ['nomor_surat' => '001/TE-EKS/XII/2026']);

    $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))
        ->assertOk()
        ->assertViewHas('modul', fn (array $modul) => $modul[0]['dampak'] === ['jumlah_draft' => 0])
        ->assertDontSee('draft surat belum terbit');
});

test('butir 9: surat tanpa kolom soft delete: model Surat tidak memakai SoftDeletes (hitungan cukup dari kolom status)', function () {
    expect(class_uses_recursive(App\Models\Surat::class))->not->toContain(Illuminate\Database\Eloquent\SoftDeletes::class)
        ->and(Illuminate\Support\Facades\Schema::hasColumn('surats', 'deleted_at'))->toBeFalse();
});

test('masukan alasan tidak pernah dirender sebagai HTML mentah di halaman Modul', function () {
    $this->actingAs($this->superAdmin)->from(route('admin.modul.index'))
        ->post(route('admin.modul.update', 'surat'), ['aktif' => '0', 'alasan' => str_repeat('<b>x</b>', 20)]);
    expect(FiturModul::aktif('surat'))->toBeFalse();

    fmMatikan('<script>alert(1)</script>')->assertSessionHas('warning'); // sudah nonaktif: tidak diubah

    $this->actingAs($this->superAdmin)->get(route('admin.modul.index'))->assertOk()->assertDontSee('<script>alert(1)</script>', false);
});
