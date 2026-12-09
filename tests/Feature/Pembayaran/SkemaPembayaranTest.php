<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PembayaranFixtures;

/**
 * Skema Riwayat Pembayaran: kolom, kunci asing, keunikan, dan dampaknya ke alur hapus (spesifikasi test 17).
 */
const MIGRASI_KOLOM = 'database/migrations/2026_12_09_100000_add_tagihan_columns_to_pesan_programs_table.php';
const MIGRASI_TABEL = 'database/migrations/2026_12_09_100100_create_pembayaran_pesanan_table.php';

function jalankanMigrasi(string $berkas, string $arah): void
{
    $migrasi = require base_path($berkas);
    $migrasi->{$arah}();
}

it('menambah kolom tagihan di pesan_programs dengan nilai awal yang aman untuk data lama', function () {
    expect(Schema::hasColumns('pesan_programs', ['total_tagihan', 'total_dibayar', 'lunas_at']))->toBeTrue();

    $pesanan = PesanProgram::factory()->belumDibackfill()->create();

    $baris = DB::table('pesan_programs')->where('id', $pesanan->id)->first();
    // NULL = belum di-backfill (beda artinya dengan 0 = gratis); total_dibayar mulai dari 0
    expect($baris->total_tagihan)->toBeNull()
        ->and((int) $baris->total_dibayar)->toBe(0)
        ->and($baris->lunas_at)->toBeNull();
});

it('membuat tabel pembayaran_pesanan lengkap dengan seluruh kolom spesifikasi', function () {
    expect(Schema::hasColumns('pembayaran_pesanan', [
        'id', 'pesan_program_id', 'jenis', 'nominal', 'admin_fee', 'sumber', 'metode', 'midtrans_order_id',
        'dibayar_at', 'no_kwitansi', 'bukti_bayar', 'catatan', 'dicatat_oleh', 'perlu_rekonsiliasi',
        'dibatalkan_at', 'dibatalkan_oleh', 'alasan_batal', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

it('menolak hapus permanen pesanan yang sudah punya pembayaran (FK restrict)', function () {
    $pesanan = PembayaranFixtures::pesanan();
    PembayaranPesanan::factory()->create(['pesan_program_id' => $pesanan->id]);

    expect(fn () => $pesanan->forceDelete())->toThrow(QueryException::class);

    expect(PesanProgram::withTrashed()->whereKey($pesanan->id)->exists())->toBeTrue()
        ->and(PembayaranPesanan::query()->where('pesan_program_id', $pesanan->id)->count())->toBe(1);
});

it('tetap mengizinkan hapus permanen pesanan yang belum punya pembayaran', function () {
    $pesanan = PembayaranFixtures::pesanan();

    $pesanan->forceDelete();

    expect(PesanProgram::withTrashed()->whereKey($pesanan->id)->exists())->toBeFalse();
});

it('tetap mengizinkan soft delete dan baris pembayaran ikut terbaca lewat withTrashed', function () {
    $pesanan = PembayaranFixtures::pesanan();
    $pembayaran = PembayaranPesanan::factory()->create(['pesan_program_id' => $pesanan->id]);

    $pesanan->delete();

    expect(PesanProgram::query()->whereKey($pesanan->id)->exists())->toBeFalse();
    $tersimpan = PembayaranPesanan::query()->with('pesanan')->findOrFail($pembayaran->id);
    // relasi tidak boleh null hanya karena pesanannya di-soft-delete (laporan keuangan tetap butuh namanya)
    expect($tersimpan->pesanan)->not->toBeNull()
        ->and($tersimpan->pesanan->trashed())->toBeTrue();
});

it('menolak midtrans_order_id ganda tetapi membolehkan NULL berulang', function () {
    $pesanan = PembayaranFixtures::pesanan();

    PembayaranPesanan::factory()->count(2)->create(['pesan_program_id' => $pesanan->id, 'midtrans_order_id' => null]);
    PembayaranPesanan::factory()->midtrans('ORDER-UNIK-1')->create(['pesan_program_id' => $pesanan->id]);

    expect(fn () => PembayaranPesanan::factory()->midtrans('ORDER-UNIK-1')->create(['pesan_program_id' => $pesanan->id]))
        ->toThrow(QueryException::class);
});

it('mengosongkan pelaku (SET NULL) saat akun admin yang mencatat dihapus langsung, baris pembayaran bertahan', function () {
    $admin = PembayaranFixtures::admin();
    $pesanan = PembayaranFixtures::pesanan();
    $pembayaran = PembayaranPesanan::factory()->create(['pesan_program_id' => $pesanan->id, 'dicatat_oleh' => $admin->id]);

    DB::table('users')->where('id', $admin->id)->delete();

    $pembayaran->refresh();
    expect($pembayaran->dicatat_oleh)->toBeNull();
});

it('menganggap akun yang pernah mencatat atau membatalkan pembayaran sebagai punya data transaksional', function () {
    $pencatat = PembayaranFixtures::admin();
    $pembatal = PembayaranFixtures::superAdmin();
    $bersih = PembayaranFixtures::admin();
    $pesanan = PembayaranFixtures::pesanan();

    expect($pencatat->hasTransactionalData())->toBeFalse();

    PembayaranPesanan::factory()->create([
        'pesan_program_id' => $pesanan->id,
        'dicatat_oleh' => $pencatat->id,
        'dibatalkan_at' => now(),
        'dibatalkan_oleh' => $pembatal->id,
        'alasan_batal' => 'Salah input',
    ]);

    expect(User::find($pencatat->id)->hasTransactionalData())->toBeTrue()
        ->and(User::find($pembatal->id)->hasTransactionalData())->toBeTrue()
        ->and(User::find($bersih->id)->hasTransactionalData())->toBeFalse();
});

it('tidak membuat kolom baru bisa diisi lewat mass assignment', function () {
    $pesanan = PembayaranFixtures::pesanan();

    expect($pesanan->isFillable('total_tagihan'))->toBeFalse()
        ->and($pesanan->isFillable('total_dibayar'))->toBeFalse()
        ->and($pesanan->isFillable('lunas_at'))->toBeFalse()
        ->and((new PembayaranPesanan)->getFillable())->toBe([]);
});

it('menjalankan migrasi dua kali tanpa error (idempoten) dan down lalu up kembali memulihkan skema', function () {
    // Kedua migrasi sudah terpasang oleh RefreshDatabase: up() kedua harus dilewati diam-diam
    jalankanMigrasi(MIGRASI_TABEL, 'up');
    jalankanMigrasi(MIGRASI_KOLOM, 'up');
    expect(Schema::hasTable('pembayaran_pesanan'))->toBeTrue()
        ->and(Schema::hasColumn('pesan_programs', 'total_tagihan'))->toBeTrue();

    // down() juga harus aman dipanggil dua kali
    jalankanMigrasi(MIGRASI_TABEL, 'down');
    jalankanMigrasi(MIGRASI_TABEL, 'down');
    jalankanMigrasi(MIGRASI_KOLOM, 'down');
    jalankanMigrasi(MIGRASI_KOLOM, 'down');

    expect(Schema::hasTable('pembayaran_pesanan'))->toBeFalse()
        ->and(Schema::hasColumn('pesan_programs', 'total_tagihan'))->toBeFalse()
        ->and(Schema::hasColumn('pesan_programs', 'total_dibayar'))->toBeFalse()
        ->and(Schema::hasColumn('pesan_programs', 'lunas_at'))->toBeFalse();

    jalankanMigrasi(MIGRASI_KOLOM, 'up');
    jalankanMigrasi(MIGRASI_TABEL, 'up');

    expect(Schema::hasColumns('pesan_programs', ['total_tagihan', 'total_dibayar', 'lunas_at']))->toBeTrue()
        ->and(Schema::hasTable('pembayaran_pesanan'))->toBeTrue();
});

it('seeder data contoh mengosongkan pembayaran_pesanan sebelum pesan_programs, supaya tidak ada baris yatim yang menempel ke pesanan baru', function () {
    $daftar = (new ReflectionProperty(Database\Seeders\JsonDataSeeder::class, 'tablesToTruncate'))->getValue(new Database\Seeders\JsonDataSeeder);

    $anak = array_search('pembayaran_pesanan', $daftar, true);
    $induk = array_search('pesan_programs', $daftar, true);

    expect($anak)->not->toBeFalse()
        ->and($induk)->not->toBeFalse()
        ->and($anak)->toBeLessThan($induk);
});
