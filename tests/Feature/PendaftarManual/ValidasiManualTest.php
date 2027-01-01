<?php

use App\Http\Requests\StoreRegistrationRequest;
use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Tests\Support\ManualFixtures as M;
use Tests\Support\PembayaranFixtures as F;

/**
 * Aturan isian form pendaftar manual (bagian 3.2) dan hal-hal yang sering terlewat: email rfc tanpa dns, tanggal bayar jam
 * 12:00 WIB, biaya admin selalu Rp0, kolom sensitif bukan mass-assignable dan tidak bisa diselundupkan lewat request.
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-14 10:00:00', config('app.timezone')));
    Cache::flush();

    $this->admin = F::admin();
    $this->superAdmin = F::superAdmin();
    $this->program = M::program();
    $this->jadwal = M::jadwal($this->program);
});

function kirimValidasi($uji, array $o = [], ?array $hapus = null)
{
    $data = M::data($uji->program, $uji->jadwal, $o);

    foreach ($hapus ?? [] as $kunci) {
        unset($data[$kunci]);
    }

    return $uji->actingAs($uji->admin)->post(route('admin.pesan-program.store'), $data);
}

it('email memakai email:rfc TANPA dns: domain yang tidak ada diterima, format salah ditolak', function () {
    kirimValidasi($this, ['email' => 'offline@domain-yang-pasti-tidak-ada-123.invalid'])->assertSessionHasNoErrors();
    expect(PesanProgram::query()->count())->toBe(1);

    foreach (['tanpa-at', 'dua@@domain.test', 'spasi di@domain.test', ''] as $salah) {
        kirimValidasi($this, ['email' => $salah])->assertSessionHasErrors('email');
    }

    // Pembeda dengan form publik: aturan publik memakai dns, manual tidak
    $aturanPublik = (new StoreRegistrationRequest)->rules()['email'];
    expect($aturanPublik)->toContain('dns')
        ->and(Validator::make(['email' => 'offline@domain-yang-pasti-tidak-ada-123.invalid'], ['email' => $aturanPublik])->fails())->toBeTrue();
});

it('field identitas wajib dengan pesan Bahasa Indonesia yang sama dengan form publik', function () {
    $respons = kirimValidasi($this, [], ['nama', 'tempat_lahir', 'alamat_ktp', 'no_hp']);

    $respons->assertSessionHasErrors(['nama', 'tempat_lahir', 'alamat_ktp', 'no_hp']);

    $galat = session('errors')->getBag('default');
    expect($galat->first('nama'))->toContain('Nama Lengkap')
        ->and($galat->first('tempat_lahir'))->toContain('Tempat Lahir')
        ->and($galat->first('alamat_ktp'))->toContain('Alamat KTP');

    kirimValidasi($this, ['tgl_lahir' => '20255-01-01'])->assertSessionHasErrors(['tgl_lahir' => 'Tanggal Lahir tidak valid. Pilih tanggal dari kalender atau tulis dengan format tahun-bulan-tanggal (contoh: 1995-01-31).']);
    kirimValidasi($this, ['nama' => str_repeat('a', 256)])->assertSessionHasErrors(['nama' => 'Nama Lengkap maksimal 255 karakter.']);

    expect(PesanProgram::query()->count())->toBe(0);
});

it('jenis kelamin dan pendidikan dibatasi ke pilihan yang sama dengan form publik', function () {
    kirimValidasi($this, ['jenis_kelamin' => 'Laki-laki'])->assertSessionHasErrors('jenis_kelamin');
    kirimValidasi($this, ['pendidikan' => 'Profesor'])->assertSessionHasErrors('pendidikan');

    foreach (['L', 'P'] as $jk) {
        kirimValidasi($this, ['jenis_kelamin' => $jk, 'pendidikan' => 'SMA/Sederajat', 'email' => $jk.'@domain-tidak-ada-xyz.test'])->assertSessionHasNoErrors();
    }

    expect(PesanProgram::query()->count())->toBe(2);
});

it('tanggal bayar wajib bila sudah bayar, berformat Y-m-d, tidak di masa depan, dan tidak lebih dari 1 tahun lalu', function () {
    kirimValidasi($this, [], ['tanggal_bayar'])->assertSessionHasErrors(['tanggal_bayar' => 'Tanggal bayar wajib diisi untuk pendaftar yang sudah bayar.']);
    kirimValidasi($this, ['tanggal_bayar' => '14/12/2026'])->assertSessionHasErrors('tanggal_bayar');
    kirimValidasi($this, ['tanggal_bayar' => '2026-12-15'])->assertSessionHasErrors(['tanggal_bayar' => 'Tanggal bayar tidak boleh di masa depan.']);
    kirimValidasi($this, ['tanggal_bayar' => '2025-12-13'])->assertSessionHasErrors(['tanggal_bayar' => 'Tanggal bayar tidak boleh lebih dari 1 tahun yang lalu.']);
    kirimValidasi($this, ['tanggal_bayar' => '2025-12-15'])->assertSessionHasNoErrors();

    expect(PesanProgram::query()->count())->toBe(1);
});

it('tanggal bayar ditetapkan jam 12:00 WIB, dan hari ini sebelum jam 12:00 dibatasi sampai sekarang', function () {
    kirimValidasi($this, ['tanggal_bayar' => '2026-12-01', 'email' => 'a@domain-tidak-ada-xyz.test'])->assertSessionHasNoErrors();
    // Sekarang 10:00 WIB: jam 12:00 hari ini belum tiba, jadi tidak boleh di masa depan
    kirimValidasi($this, ['tanggal_bayar' => '2026-12-14', 'email' => 'b@domain-tidak-ada-xyz.test'])->assertSessionHasNoErrors();

    $lalu = PesanProgram::query()->where('email', 'a@domain-tidak-ada-xyz.test')->sole();
    $hariIni = PesanProgram::query()->where('email', 'b@domain-tidak-ada-xyz.test')->sole();

    expect(PembayaranPesanan::query()->where('pesan_program_id', $lalu->id)->sole()->dibayar_at->format('Y-m-d H:i:s'))->toBe('2026-12-01 12:00:00')
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $hariIni->id)->sole()->dibayar_at->format('Y-m-d H:i:s'))->toBe('2026-12-14 10:00:00');
});

it('metode bayar wajib dan harus dari daftar hanya bila sudah bayar; isian bayar diabaikan bila belum bayar', function () {
    kirimValidasi($this, ['metode_bayar_manual' => null])->assertSessionHasErrors(['metode_bayar_manual' => 'Metode pembayaran wajib dipilih untuk pendaftar yang sudah bayar.']);
    kirimValidasi($this, ['metode_bayar_manual' => 'cicilan'])->assertSessionHasErrors('metode_bayar_manual');

    foreach (['tunai', 'transfer_langsung', 'edc', 'lainnya'] as $metode) {
        kirimValidasi($this, ['metode_bayar_manual' => $metode, 'email' => $metode.'@domain-tidak-ada-xyz.test'])->assertSessionHasNoErrors();
    }

    // Belum bayar: tidak ada pembayaran yang dicatat, jadi metode, tanggal, dan kwitansi tidak dipakai
    kirimValidasi($this, ['status_bayar' => 'belum', 'metode_bayar_manual' => 'tunai', 'tanggal_bayar' => '2026-12-10', 'no_kwitansi' => 'KW-X', 'email' => 'belum@domain-tidak-ada-xyz.test'])->assertSessionHasNoErrors();

    $belum = PesanProgram::query()->where('email', 'belum@domain-tidak-ada-xyz.test')->sole();
    expect(PembayaranPesanan::query()->where('pesan_program_id', $belum->id)->count())->toBe(0)
        ->and($belum->paid_at)->toBeNull()
        ->and(PesanProgram::query()->count())->toBe(5);
});

it('jenis bayar, status bayar, program, dan jadwal wajib dan valid', function () {
    kirimValidasi($this, ['jenis_bayar' => 'CICIL'])->assertSessionHasErrors('jenis_bayar');
    kirimValidasi($this, ['status_bayar' => 'setengah'])->assertSessionHasErrors('status_bayar');
    kirimValidasi($this, [], ['jenis_bayar', 'status_bayar'])->assertSessionHasErrors(['jenis_bayar', 'status_bayar']);
    kirimValidasi($this, ['id_program' => 99999])->assertSessionHasErrors('id_program');
    kirimValidasi($this, ['program_schedule_id' => 99999])->assertSessionHasErrors('program_schedule_id');
    kirimValidasi($this, ['no_kwitansi' => str_repeat('k', 101)])->assertSessionHasErrors(['no_kwitansi' => 'Nomor kwitansi maksimal 100 karakter.']);
    kirimValidasi($this, ['catatan_admin' => str_repeat('c', 2001)])->assertSessionHasErrors('catatan_admin');

    expect(PesanProgram::query()->count())->toBe(0);
});

it('galat validasi lewat JSON mengembalikan 422', function () {
    $this->actingAs($this->admin)->postJson(route('admin.pesan-program.store'), [])->assertStatus(422)->assertJsonValidationErrors(['nama', 'email', 'id_program', 'jenis_bayar', 'status_bayar']);
});

it('biaya admin selalu Rp0 dan metode bayar Midtrans dari request diabaikan', function () {
    kirimValidasi($this, ['payment_method' => 'qris', 'harga' => 'DP', 'admin_fee' => 4440])->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect((float) $pesanan->admin_fee)->toBe(0.0)
        ->and($pesanan->payment_method)->toBeNull()
        // field "harga" milik form publik tidak dipakai: jenis ditentukan jenis_bayar (FULL)
        ->and((float) $pesanan->harga)->toBe(1500000.0)
        ->and($pesanan->status)->toBe('paid_full');
});

it('kolom sensitif tidak bisa diselundupkan lewat request dan tidak mass-assignable', function () {
    $penyusup = F::admin();

    kirimValidasi($this, [
        'status_bayar' => 'belum', 'metode_bayar_manual' => null, 'tanggal_bayar' => null,
        'status' => 'paid_full', 'payment_type' => 'qris', 'dibuat_oleh' => $penyusup->id, 'total_dibayar' => 999,
        'total_tagihan' => 1, 'paid_at' => '2020-01-01 00:00:00', 'alasan_harga_khusus' => 'Penyusup', 'snap_token' => 'x',
    ])->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect($pesanan->status)->toBe('process_full')
        ->and($pesanan->payment_type)->toBe('manual')
        ->and($pesanan->dibuat_oleh)->toBe($this->admin->id)
        ->and($pesanan->total_dibayar)->toBe(0)
        ->and($pesanan->total_tagihan)->toBe(1500000)
        ->and($pesanan->paid_at)->toBeNull()
        ->and($pesanan->alasan_harga_khusus)->toBeNull()
        ->and($pesanan->snap_token)->toBeNull();

    // Mass assignment ditolak keras di tes (TestCase::GUARDED_MODELS), bukan sekadar dibuang diam-diam
    expect(fn () => new PesanProgram(['nama' => 'X', 'catatan_admin' => 'x', 'dibuat_oleh' => 1, 'alasan_harga_khusus' => 'x']))
        ->toThrow(Illuminate\Database\Eloquent\MassAssignmentException::class)
        ->and((new PesanProgram)->getFillable())->not->toContain('catatan_admin', 'dibuat_oleh', 'alasan_harga_khusus');
});

it('program tanpa opsi DP menolak pembayaran DP, dan program tanpa harga menolak pendaftar manual', function () {
    $tanpaDp = M::program(['harga_dp' => 0]);
    $jadwalTanpaDp = M::jadwal($tanpaDp);
    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($tanpaDp, $jadwalTanpaDp, ['jenis_bayar' => 'DP']))
        ->assertSessionHasErrors(['jenis_bayar' => 'Program ini tidak menyediakan pembayaran DP.']);

    $tanpaHarga = M::program(['harga' => null]);
    $jadwalTanpaHarga = M::jadwal($tanpaHarga);
    $this->actingAs($this->superAdmin)->post(route('admin.pesan-program.store'), M::data($tanpaHarga, $jadwalTanpaHarga))
        ->assertSessionHasErrors(['harga' => 'Harga program ini belum ditetapkan. Silakan hubungi admin.']);

    expect(PesanProgram::query()->count())->toBe(0);
});

it('program gratis (harga 0) didaftarkan manual sebagai gratis tanpa baris pembayaran', function () {
    $gratis = M::program(['harga' => 0, 'harga_dp' => 0]);
    $jadwal = M::jadwal($gratis);

    $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($gratis, $jadwal))->assertSessionHasNoErrors();

    $pesanan = PesanProgram::query()->sole();
    expect($pesanan->payment_type)->toBe('free')->and($pesanan->total_tagihan)->toBe(0)->and(PembayaranPesanan::query()->count())->toBe(0);
});

it('pembuatan dibatalkan seluruhnya bila pencatatan pembayaran ditolak (pesanan tidak tersisa)', function () {
    // Melewati Form Request: tanggal bayar di masa depan hanya ditolak PembayaranService
    $data = M::data($this->program, $this->jadwal, ['tanggal_bayar' => '2026-12-20']);

    expect(fn () => app(App\Actions\Checkout\CreateManualRegistration::class)->handle($data, null, $this->admin))
        ->toThrow(App\Exceptions\PembayaranDitolak::class, 'Tanggal bayar tidak boleh di masa depan.');

    expect(PesanProgram::query()->count())->toBe(0);
    expect(Spatie\Activitylog\Models\Activity::query()->where('event', 'pendaftar_manual_dibuat')->count())->toBe(0);
});

it('penolakan service lewat HTTP kembali ke form dengan pesan di field tanggal dan isian lama', function () {
    // Penolakan bisnis service yang lolos dari aturan form (mis. berubah di antara validasi dan pencatatan) harus dipetakan
    // controller ke field form, bukan menjadi halaman error.
    $this->partialMock(App\Actions\Checkout\CreateManualRegistration::class, function ($mock) {
        $mock->shouldReceive('handle')->once()->andThrow(App\Exceptions\PembayaranDitolak::tanggalMasaDepan());
    });

    $this->actingAs($this->admin)->from(route('admin.pesan-program.create'))
        ->post(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, ['nama' => 'Isian Lama Tetap']))
        ->assertRedirect(route('admin.pesan-program.create'))
        ->assertSessionHasErrors(['tanggal_bayar' => 'Tanggal bayar tidak boleh di masa depan.'])
        ->assertSessionHasInput('nama', 'Isian Lama Tetap');
});

it('isian bertipe array pada program, jadwal, atau kode ditolak sebagai galat validasi, bukan 500', function (string $kolom, mixed $nilai, array $tambahan) {
    $promo = M::promo(['value' => 10]);

    $kirim = fn (array $o) => $this->actingAs($this->admin)->post(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, $o));

    // promo_code_id yang SAH bersama promo_code[] / id program nyata dalam array: dulu 500 (Array to string conversion)
    $tambahanNyata = $tambahan === ['promo' => true] ? ['promo_code_id' => $promo->id] : [];
    $kirim([$kolom => $nilai === 'ID_PROGRAM' ? [$this->program->id] : ($nilai === 'ID_JADWAL' ? [$this->jadwal->id] : $nilai)] + $tambahanNyata)
        ->assertStatus(302)
        ->assertSessionHasErrors($kolom);

    expect(PesanProgram::query()->count())->toBe(0);
})->with([
    'promo_code[] dengan promo_code_id sah' => ['promo_code', ['x'], ['promo' => true]],
    'id_program[] berisi id nyata' => ['id_program', 'ID_PROGRAM', []],
    'program_schedule_id[] berisi id nyata' => ['program_schedule_id', 'ID_JADWAL', []],
    'promo_code_id[]' => ['promo_code_id', ['1'], []],
    'referral_code_id[]' => ['referral_code_id', ['1'], []],
]);

it('isian array lewat JSON mengembalikan 422', function () {
    $this->actingAs($this->admin)
        ->postJson(route('admin.pesan-program.store'), M::data($this->program, $this->jadwal, ['id_program' => [$this->program->id]]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('id_program');
});
