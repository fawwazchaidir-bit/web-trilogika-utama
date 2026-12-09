<?php

use App\Exports\PesanProgramExport;
use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;

/**
 * PR-5, temuan S7 dan R2:
 *  - S7: detail pesanan di admin dan halaman bayar tidak boleh error (500/404) bila programnya
 *    sudah dihapus. Relasi PesanProgram::program memuat program terhapus (withTrashed).
 *  - R2: kolom Pendidikan di ekspor Excel terisi, dan "Tanggal Lunas" terisi saat admin menandai
 *    lunas manual.
 */
function pr5SuperAdmin(): User
{
    foreach (['super-admin', 'admin', 'alumni', 'guest'] as $nama) {
        Role::findOrCreate($nama);
    }
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    return $admin;
}

function pr5Program(): Program
{
    return Program::create([
        'title' => 'Pelatihan Audit Mutu', 'slug' => 'pelatihan-audit-mutu', 'link' => 'pelatihan-audit-mutu',
        'harga' => 1000000, 'content' => 'x', 'image' => 'i.jpg', 'rundown' => 'r.jpg', 'status' => 'active',
    ]);
}

function pr5Pesanan(Program $program, array $forced = []): PesanProgram
{
    $order = PesanProgram::create([
        'id_program' => $program->id,
        'nama' => 'Dewi Lestari', 'email' => 'dewi@example.com', 'no_hp' => '081234567890',
        'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'P',
        'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
        'nama_sekolah' => 'Univ Uji', 'profesi' => 'Guru', 'instansi' => 'SMA 1',
    ]);
    $order->forceFill(array_merge(['status' => 'paid_full', 'harga' => 1000000], $forced))->save();

    return $order;
}

test('S7: detail pesanan admin tetap terbuka walau programnya sudah dihapus (soft delete)', function () {
    $program = pr5Program();
    $order = pr5Pesanan($program);
    $program->delete();
    expect(Program::find($program->id))->toBeNull();

    $this->actingAs(pr5SuperAdmin())
        ->get(route('admin.pesan-program.show', $order->id))
        ->assertOk()
        ->assertSee('Pelatihan Audit Mutu');
});

test('S7: detail pesanan admin tidak 500 bila baris program hilang, tampil (Program terhapus)', function () {
    $program = pr5Program();
    $order = pr5Pesanan($program);
    $program->forceDelete();

    $this->actingAs(pr5SuperAdmin())
        ->get(route('admin.pesan-program.show', $order->id))
        ->assertOk()
        ->assertSee('(Program terhapus)');
});

test('S7: halaman bayar pendaftar yang sudah lunas tidak 404 walau programnya dihapus', function () {
    $program = pr5Program();
    $order = pr5Pesanan($program);
    $program->delete();

    $this->get(route('pay.program', $order->uuid))
        ->assertOk()
        ->assertSee('Pelatihan Audit Mutu');
});

test('S7: halaman bayar pesanan lunas (termasuk status lama dp/full) tetap terbuka walau programnya dihapus', function (string $status) {
    $program = pr5Program();
    $order = pr5Pesanan($program, ['status' => $status]);
    $program->delete();

    $this->get(route('pay.program', $order->uuid))
        ->assertOk()
        ->assertSee('Pelatihan Audit Mutu');
})->with(['paid_full', 'paid_dp', 'dp', 'full']);

test('S7: halaman bayar pesanan BELUM lunas dengan program terhapus tetap 404 (tidak ada token Snap untuk program yang sudah dihapus)', function (string $status) {
    $program = pr5Program();
    $order = pr5Pesanan($program, ['status' => $status, 'snap_token' => 'snap-token-lama']);
    $program->delete();

    $this->get(route('pay.program', $order->uuid))
        ->assertNotFound()
        ->assertDontSee('snap-token-lama');
})->with(['process_full', 'process_dp', 'canceled']);

test('S7: halaman bayar pesanan belum lunas dengan program yang masih ada tetap terbuka', function () {
    $order = pr5Pesanan(pr5Program(), ['status' => 'process_full', 'snap_token' => 'snap-token-aktif']);

    $this->get(route('pay.program', $order->uuid))
        ->assertOk()
        ->assertSee('Pelatihan Audit Mutu');
});

test('S7: halaman bayar tetap 404 untuk uuid yang tidak ada', function () {
    $this->get(route('pay.program', 'tidak-ada'))->assertNotFound();
});

test('R2: ekspor Excel mengisi kolom Pendidikan', function () {
    pr5Pesanan(pr5Program());

    $export = new PesanProgramExport(now()->subDay()->toDateString(), now()->addDay()->toDateString());
    $row = $export->collection()->first();

    $kolom = array_search('Pendidikan', $export->headings(), true);
    expect($kolom)->not->toBeFalse()
        ->and(array_values($row)[$kolom])->toBe('S1');
});

test('R2: admin menandai lunas manual mengisi paid_at bila masih kosong', function () {
    Carbon::setTestNow('2026-12-10 09:30:00');
    $order = pr5Pesanan(pr5Program(), ['status' => 'process_full']);
    expect($order->fresh()->paid_at)->toBeNull();

    // Kontrak Riwayat Pembayaran: Paid Full mencatat pembayaran (nominal, tanggal bayar, metode); status lunas
    // diturunkan dari total pembayaran, dan paid_at diisi dari tanggal bayar yang dicatat (bukan jam klik tombol).
    $this->actingAs(pr5SuperAdmin())
        ->put(route('admin.pesan-program.update', $order->id), [
            'status' => 'paid_full', 'nominal' => 1000000, 'dibayar_at' => '2026-12-09', 'metode' => 'tunai',
        ])
        ->assertRedirect(route('admin.pesan-program.index'))
        ->assertSessionHasNoErrors();

    $order->refresh();
    expect($order->status)->toBe('paid_full')
        ->and((string) $order->paid_at)->toBe('2026-12-09 12:00:00');

    // Muncul di kolom "Tanggal Lunas" ekspor
    $row = (new PesanProgramExport('2026-12-01', '2026-12-31'))->collection()->first();
    expect((string) $row['tanggal_lunas'])->toBe('2026-12-09 12:00:00');
});

test('R2: paid_at yang sudah ada dari Midtrans tidak ditimpa saat admin menyimpan status lunas', function () {
    Carbon::setTestNow('2026-12-10 09:30:00');
    // DP Rp400.000 dari program Rp1.000.000, sudah diterima lewat Midtrans pada 3 Desember
    $order = pr5Pesanan(pr5Program(), ['status' => 'paid_dp', 'harga' => 400000, 'paid_at' => '2026-12-03 10:05:00']);

    $this->actingAs(pr5SuperAdmin())
        ->put(route('admin.pesan-program.update', $order->id), [
            'status' => 'paid_full', 'nominal' => 600000, 'dibayar_at' => '2026-12-09', 'metode' => 'transfer_langsung',
        ])
        ->assertRedirect(route('admin.pesan-program.index'))
        ->assertSessionHasNoErrors();

    $order->refresh();
    expect($order->status)->toBe('paid_full')
        ->and((string) $order->paid_at)->toBe('2026-12-03 10:05:00');
});

test('R2: status selain lunas tidak mengisi paid_at', function () {
    $order = pr5Pesanan(pr5Program(), ['status' => 'process_full']);

    $this->actingAs(pr5SuperAdmin())
        ->put(route('admin.pesan-program.update', $order->id), ['status' => 'canceled'])
        ->assertRedirect();

    expect($order->fresh()->paid_at)->toBeNull();
});

afterEach(function () {
    Carbon::setTestNow();
});
