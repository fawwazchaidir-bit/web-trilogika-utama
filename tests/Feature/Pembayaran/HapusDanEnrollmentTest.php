<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Tests\Support\PembayaranFixtures as F;

/**
 * Spesifikasi test 16 (Enrollment LMS tetap menampilkan paid_dp dan paid_full) dan test 17 (pesanan yang punya
 * pembayaran tidak bisa dihapus keras; soft delete super-admin tetap jalan).
 */
beforeEach(function () {
    F::siapkanPeran();
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', config('app.timezone')));

    $this->superAdmin = F::superAdmin();
    $this->admin = F::admin();

    $this->partialMock(MidtransPaymentService::class, fn ($mock) => $mock->shouldReceive('fetchStatus')->andReturn(null));
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 16: Enrollment LMS
// ---------------------------------------------------------------------------------------------------------------------

it('Enrollment LMS menampilkan pesanan paid_dp dan paid_full dari program ber-LMS', function () {
    $lms = Program::create(['title' => 'Program Ber LMS', 'harga' => 1500000, 'harga_dp' => 500000, 'content' => 'x', 'status' => 'active', 'lms_course_id' => '77']);
    $nonLms = F::program(1500000, 500000, 'Program Tanpa LMS');

    $dp = F::pesanan('DP', ['id_program' => $lms->id, 'nama' => 'Enrol Dp', 'email' => 'enrol-dp@example.test']);
    F::layanan()->catat($dp, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    $penuh = F::pesanan('FULL', ['id_program' => $lms->id, 'nama' => 'Enrol Penuh', 'email' => 'enrol-penuh@example.test']);
    F::layanan()->catat($penuh, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $dilunasi = F::pesanan('DP', ['id_program' => $lms->id, 'nama' => 'Enrol Dilunasi', 'email' => 'enrol-lunas@example.test']);
    F::layanan()->catat($dilunasi, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    F::layanan()->catat($dilunasi->fresh(), F::data(['jenis' => 'pelunasan', 'nominal' => 1000000, 'dibayar_at' => '2026-12-01']), $this->admin);

    $proses = F::pesanan('FULL', ['id_program' => $lms->id, 'nama' => 'Enrol Proses']);
    $batal = F::pesanan('DP', ['id_program' => $lms->id, 'nama' => 'Enrol Batal']);
    F::layanan()->catat($batal, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    F::layanan()->tandaiBatal($batal->fresh(), $this->admin);

    $tanpaLms = F::pesanan('FULL', ['id_program' => $nonLms->id, 'nama' => 'Enrol Tanpa Lms']);
    F::layanan()->catat($tanpaLms, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);

    $html = $this->actingAs($this->admin)->get(route('admin.enrollment.index'))->assertOk()->getContent();

    expect($html)->toContain('Enrol Dp')->and($html)->toContain('enrol-dp@example.test')
        ->and($html)->toContain('Enrol Penuh')
        ->and($html)->toContain('Enrol Dilunasi')
        ->and($html)->toContain('Program Ber LMS')
        ->and($html)->toContain('name="payment_id" value="'.$dp->id.'"')
        ->and($html)->not->toContain('Enrol Proses')
        ->and($html)->not->toContain('Enrol Batal')
        ->and($html)->not->toContain('Enrol Tanpa Lms');
});

it('status paid_dp tetap paid_dp setelah DP dicatat lewat service, sehingga Enrollment tidak perlu diubah', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    expect($pesanan->fresh()->status)->toBe('paid_dp')
        ->and(PesanProgram::query()->whereIn('status', ['paid_full', 'paid_dp'])->whereKey($pesanan->id)->exists())->toBeTrue();
});

// ---------------------------------------------------------------------------------------------------------------------
// Test 17: hapus keras vs soft delete
// ---------------------------------------------------------------------------------------------------------------------

it('pesanan yang punya pembayaran tidak bisa dihapus keras (FK), pembayarannya utuh', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    expect(fn () => $pesanan->fresh()->forceDelete())->toThrow(QueryException::class);

    expect(PesanProgram::withTrashed()->whereKey($pesanan->id)->exists())->toBeTrue()
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1);
});

it('pesanan yang pembayarannya semua di-void pun tetap tidak bisa dihapus keras (riwayat adalah jejak audit)', function () {
    $pesanan = F::pesanan('FULL');
    $baris = F::layanan()->catat($pesanan, F::data(['jenis' => 'penuh', 'nominal' => 1500000]), $this->admin);
    F::layanan()->batalkan($baris, 'Salah input', $this->superAdmin);

    expect(fn () => $pesanan->fresh()->forceDelete())->toThrow(QueryException::class);
});

it('super-admin soft delete lewat HTTP berhasil: pesanan hilang dari daftar, pembayaran tetap tersimpan', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    $this->actingAs($this->superAdmin)->delete(route('admin.pesan-program.destroy', $pesanan))
        ->assertRedirect(route('admin.pesan-program.index'))
        ->assertSessionHas('success', 'Program berhasil di hapus');

    $terhapus = PesanProgram::withTrashed()->findOrFail($pesanan->id);
    expect($terhapus->trashed())->toBeTrue()
        ->and(PesanProgram::query()->whereKey($pesanan->id)->exists())->toBeFalse()
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1)
        ->and($terhapus->total_dibayar)->toBe(500000);
});

it('menghapus pesanan yang sudah menerima uang memberi peringatan: uang tetap terhitung di omzet, refund dicatat sebelum dihapus', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-12-02']), $this->admin);

    $this->actingAs($this->superAdmin)->delete(route('admin.pesan-program.destroy', $pesanan))
        ->assertRedirect(route('admin.pesan-program.index'))
        ->assertSessionHas('success', 'Program berhasil di hapus')
        ->assertSessionHas('peringatan', fn ($teks) => str_contains($teks, 'Rp 500.000')
            && str_contains($teks, 'omzet')
            && str_contains($teks, 'refund'));

    // Dan benar: uang itu memang masih terhitung di omzet sesudah pesanan dihapus (peringatannya tidak mengada-ada)
    $omzet = (float) PembayaranPesanan::query()->berlaku()->selectRaw('COALESCE(SUM('.PembayaranPesanan::SQL_NILAI_BERSIH.'), 0) as o')->toBase()->value('o');
    expect($omzet)->toBe(500000.0);
});

it('menghapus pesanan tanpa uang masuk tidak memberi peringatan', function () {
    $kosong = F::pesanan('FULL');
    $dikembalikan = F::pesanan('DP');
    $baris = F::layanan()->catat($dikembalikan, F::data(['dibayar_at' => '2026-12-02']), $this->admin);
    F::layanan()->batalkan($baris, 'Salah input', $this->superAdmin);

    foreach ([$kosong, $dikembalikan] as $pesanan) {
        $this->actingAs($this->superAdmin)->delete(route('admin.pesan-program.destroy', $pesanan))
            ->assertRedirect(route('admin.pesan-program.index'))
            ->assertSessionHas('success', 'Program berhasil di hapus')
            ->assertSessionMissing('peringatan');
    }
});

it('tombol hapus di daftar pesanan berduit membawa peringatan untuk dikonfirmasi, pesanan tanpa uang tidak', function () {
    $berduit = F::pesanan('DP', ['nama' => 'Peserta Berduit']);
    F::layanan()->catat($berduit, F::data(['dibayar_at' => '2026-12-02']), $this->admin);
    F::pesanan('FULL', ['nama' => 'Peserta Kosong']);

    $param = [
        'draw' => 1, 'start' => 0, 'length' => 100,
        'search' => ['value' => '', 'regex' => 'false'],
        'columns' => array_map(fn ($d) => [
            'data' => $d, 'name' => '', 'searchable' => 'false', 'orderable' => 'false',
            'search' => ['value' => '', 'regex' => 'false'],
        ], ['DT_RowIndex', 'nama', 'created_at', 'program.title', 'status', 'pembayaran', 'action']),
        'order' => [['column' => 2, 'dir' => 'desc']],
    ];
    $respons = $this->actingAs($this->superAdmin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
        ->get(route('admin.pesan-program.index').'?'.http_build_query($param))
        ->assertOk();
    $baris = collect($respons->json('data'))->keyBy('nama');

    $aksiBerduit = $baris['Peserta Berduit']['action'];
    expect($aksiBerduit)->toContain('deletePost('.$berduit->id.')')
        ->and($aksiBerduit)->toContain('data-peringatan-hapus="')
        ->and($aksiBerduit)->toContain('Rp 500.000')
        ->and($aksiBerduit)->toContain('omzet');

    $aksiKosong = $baris['Peserta Kosong']['action'];
    expect($aksiKosong)->toContain('deletePost(')->and($aksiKosong)->not->toContain('data-peringatan-hapus');
});

it('konfirmasi hapus di halaman daftar PBK dan webinar menampilkan peringatan dari tombolnya', function (string $rute) {
    $html = $this->actingAs($this->superAdmin)->get(route($rute))->assertOk()->getContent();

    expect($html)->toContain('data-peringatan-hapus')->and($html)->toContain('function deletePost');
})->with(['admin.pesan-program.index', 'admin.pesan-webinar.index']);

it('deletePost menunggu respons DELETE tanpa mengikuti redirect-nya, supaya flash peringatan/sukses sampai ke halaman yang dimuat ulang', function (string $rute) {
    $html = $this->actingAs($this->superAdmin)->get(route($rute))->assertOk()->getContent();

    expect(preg_match('/function deletePost\(postId\) \{(.*?)\n        \}\n/s', $html, $cocok))->toBe(1);
    $badan = $cocok[1];

    // Redirect balasan DELETE membawa flash; bila fetch mengikutinya, GET daftar menghabiskan flash itu dan muat ulang tidak
    // menampilkan peringatan "uang tetap di omzet" maupun toast sukses.
    expect($badan)->toContain("redirect: 'manual'")
        // Batal di dialog konfirmasi tidak boleh memuat ulang halaman (dulu location.reload() berada di luar if)
        ->and($badan)->toContain('if (!confirm(pesan)) return;')
        // Muat ulang hanya sesudah respons diterima, tidak langsung sesudah fetch dikirim
        ->and($badan)->not->toMatch('/location\.reload\(\);\s*$/')
        ->and(substr_count($badan, 'location.reload()'))->toBe(2);
})->with(['admin.pesan-program.index', 'admin.pesan-webinar.index']);

it('admin biasa tidak bisa menghapus pesanan (ditolak dengan pesan), pesanan dan pembayaran utuh', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);

    $this->actingAs($this->admin)->delete(route('admin.pesan-program.destroy', $pesanan))
        ->assertRedirect(route('admin.pesan-program.index'))
        ->assertSessionHas('error', 'Anda tidak memiliki izin untuk menghapus data pendaftaran.');

    expect(PesanProgram::query()->whereKey($pesanan->id)->exists())->toBeTrue()
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1);
});

it('tamu dan alumni tidak bisa menghapus pesanan', function () {
    $pesanan = F::pesanan('FULL');
    $alumni = F::superAdmin();
    $alumni->syncRoles(['alumni']);

    $this->delete(route('admin.pesan-program.destroy', $pesanan))->assertRedirect(route('login'));
    $this->actingAs($alumni)->delete(route('admin.pesan-program.destroy', $pesanan))->assertForbidden();

    expect(PesanProgram::query()->whereKey($pesanan->id)->exists())->toBeTrue();
});

it('pesanan yang sudah di-soft-delete: halaman detail 404 dan pencatatan pembayaran baru ditolak', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['dibayar_at' => '2026-11-20']), $this->admin);
    $pesanan->fresh()->delete();

    $this->actingAs($this->admin)->get(route('admin.pesan-program.show', $pesanan->id))->assertNotFound();
    $this->actingAs($this->admin)->post('/admin/pesan-program/'.$pesanan->id.'/pembayaran', [
        'jenis' => 'pelunasan', 'nominal' => '100000', 'dibayar_at' => '2026-12-02', 'metode' => 'tunai',
    ])->assertNotFound();

    // Lewat service (jalur lain, mis. pekerjaan terjadwal): ditolak dengan pesan, bukan menulis ke pesanan terhapus
    $terhapus = PesanProgram::withTrashed()->findOrFail($pesanan->id);
    $e = F::tolak(fn () => F::layanan()->catat($terhapus, F::data(['jenis' => 'pelunasan', 'nominal' => 100000]), $this->admin));
    expect($e->getMessage())->toContain('dihapus');

    expect(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1);
});
