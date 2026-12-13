<?php

use App\Models\PesanProgram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Butir 8 (jadwal tertutup: admin ditolak, super-admin diterima) dan butir 9 (duplikat email di jadwal yang sama:
 * kembali ke form dengan peringatan dan isian tetap; dengan konfirmasi tersimpan).
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();
    Activity::query()->delete();

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
});

it('butir 8: admin ditolak untuk jadwal yang ditutup atau sudah lewat dengan pesan super-admin', function (string $keadaan) {
    $jadwal = M::jadwal($this->program, $keadaan);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $jadwal))
        ->assertSessionHasErrors(['program_schedule_id' => 'Jadwal ini sudah ditutup. Hubungi super-admin untuk input susulan.']);

    expect(PesanProgram::query()->count())->toBe(0);
})->with(['status closed' => ['tutup'], 'end_time sudah lewat' => ['lewat']]);

it('butir 8: super-admin diterima untuk jadwal yang ditutup atau sudah lewat (input susulan) dan tercatat di log', function (string $keadaan) {
    $jadwal = M::jadwal($this->program, $keadaan);

    $this->actingAs($this->superAdmin)->post(route('admin.pesan-program.store'), M::data($this->program, $jadwal))
        ->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect($pesanan->program_schedule_id)->toBe($jadwal->id)
        ->and($pesanan->status)->toBe('paid_full')
        ->and(Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole()->properties['jadwal_tertutup'])->toBeTrue();
})->with(['status closed' => ['tutup'], 'end_time sudah lewat' => ['lewat']]);

it('admin diterima untuk jadwal terbuka dan log menandainya tidak tertutup', function () {
    $jadwal = M::jadwal($this->program);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $jadwal))->assertSessionHasNoErrors();

    expect(Activity::query()->where('event', 'pendaftar_manual_dibuat')->sole()->properties['jadwal_tertutup'])->toBeFalse();
});

it('admin ditolak untuk program nonaktif; super-admin diterima', function () {
    $mati = M::program(['status' => 'inactive']);
    $jadwal = M::jadwal($mati);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($mati, $jadwal))
        ->assertSessionHasErrors(['id_program' => 'Program ini sedang tidak aktif. Hubungi super-admin untuk input susulan.']);
    expect(PesanProgram::query()->count())->toBe(0);

    $this->actingAs($this->superAdmin)->post(route('admin.pesan-program.store'), M::data($mati, $jadwal))->assertSessionHasNoErrors();
    expect(PesanProgram::query()->count())->toBe(1);
});

it('jadwal milik program lain ditolak untuk semua peran', function () {
    $lain = M::jadwal(M::program());

    foreach ([$this->admin, $this->superAdmin] as $pengguna) {
        $this->actingAs($pengguna)->post(route('admin.pesan-program.store'), M::data($this->program, $lain))
            ->assertSessionHasErrors(['program_schedule_id' => 'Jadwal tidak sesuai dengan program yang dipilih.']);
    }

    expect(PesanProgram::query()->count())->toBe(0);
});

it('butir 9: email yang sama di jadwal yang sama kembali ke form dengan peringatan, status, tanggal, dan isian tetap', function () {
    $jadwal = M::jadwal($this->program);
    $lama = M::pesananManual($this->admin, ['email' => 'Ani.Peserta@Domain-Tidak-Ada-Xyz.test', 'jenis_bayar' => 'DP'], $this->program, $jadwal);

    $respons = $this->actingAs($this->admin)->from(route('admin.pesan-program.create'))
        ->post(route('admin.pesan-program.store'), M::data($this->program, $jadwal, ['email' => 'ani.peserta@domain-tidak-ada-xyz.test', 'nama' => 'Ani Kedua']));

    $respons->assertRedirect(route('admin.pesan-program.create'))
        ->assertSessionHasErrors(['konfirmasi_duplikat' => 'Peserta dengan email ini sudah terdaftar di jadwal yang sama (status: Lunas DP, tanggal: 14-12-2026). Centang konfirmasi bila memang ingin menambah pendaftaran baru.'])
        ->assertSessionHasInput('nama', 'Ani Kedua')
        ->assertSessionHasInput('email', 'ani.peserta@domain-tidak-ada-xyz.test');

    expect(PesanProgram::query()->count())->toBe(1);

    // Formulir yang dibuka lagi menampilkan peringatan, kotak konfirmasi, dan isian yang tadi diketik
    $this->actingAs($this->admin)->get(route('admin.pesan-program.create'))
        ->assertSee('data-peringatan-duplikat', false)
        ->assertSee('name="konfirmasi_duplikat"', false)
        ->assertSee('Ani Kedua');
});

it('butir 9: dengan konfirmasi pendaftaran ganda tersimpan', function () {
    $jadwal = M::jadwal($this->program);
    M::pesananManual($this->admin, ['email' => 'ani@domain-tidak-ada-xyz.test'], $this->program, $jadwal);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $jadwal, [
        'email' => 'ani@domain-tidak-ada-xyz.test', 'konfirmasi_duplikat' => '1',
    ]))->assertSessionHasNoErrors();

    expect(PesanProgram::query()->where('email', 'ani@domain-tidak-ada-xyz.test')->count())->toBe(2);
});

it('butir 9: email sama di jadwal lain, atau pesanan lama yang dibatalkan atau dihapus, bukan duplikat', function () {
    $jadwal = M::jadwal($this->program);
    $jadwalLain = M::jadwal($this->program);

    $dibatalkan = M::pesananManual($this->admin, ['email' => 'dup@domain-tidak-ada-xyz.test'], $this->program, $jadwal);
    $dibatalkan->forceFill(['status' => 'canceled'])->save();
    $dihapus = M::pesananManual($this->admin, ['email' => 'dup2@domain-tidak-ada-xyz.test'], $this->program, $jadwal);
    $dihapus->delete();
    M::pesananManual($this->admin, ['email' => 'dup3@domain-tidak-ada-xyz.test'], $this->program, $jadwalLain);

    foreach (['dup', 'dup2', 'dup3'] as $nama) {
        $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $jadwal, ['email' => $nama.'@domain-tidak-ada-xyz.test']))
            ->assertSessionHasNoErrors();
    }

    // 3 pesanan lama (satu sudah dihapus) + 3 pesanan baru
    expect(PesanProgram::withTrashed()->count())->toBe(6);
});

it('duplikat juga terdeteksi terhadap pesanan online yang belum dibayar', function () {
    $jadwal = M::jadwal($this->program);
    F::pesanan('FULL', ['email' => 'online@domain-tidak-ada-xyz.test', 'program_schedule_id' => $jadwal->id, 'id_program' => $this->program->id]);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $jadwal, ['email' => 'ONLINE@domain-tidak-ada-xyz.test']))
        ->assertSessionHasErrors('konfirmasi_duplikat');
});
