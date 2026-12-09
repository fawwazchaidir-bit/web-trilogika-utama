<?php

use App\Models\PembayaranPesanan;
use App\Models\PesanProgram;
use Database\Seeders\JsonDataSeeder;
use Database\Seeders\PesanProgramSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Tests\Support\PembayaranFixtures as F;

/**
 * Seeder impor (restore dari backup JSON, dev/staging) menulis pesan_programs apa adanya dan TIDAK membawa riwayat
 * pembayaran (tabel pembayaran_pesanan tidak ada di backup, dan JsonDataSeeder malah mengosongkannya). Ringkasan yang ikut
 * masuk (total_tagihan, total_dibayar, lunas_at) akan menyimpang dari buku: backfill melewati pesanan ber-total_tagihan
 * dan tidak pernah membangun riwayatnya. Karena itu kolom ringkasan dibuang saat impor sehingga pesanan dianggap "lama"
 * dan `php artisan pembayaran:backfill` membangun riwayat serta ringkasannya (lihat CHECKLIST bagian 12).
 */
beforeEach(function () {
    F::siapkanPeran();
});

/**
 * Satu baris seperti hasil ekspor backup SETELAH fitur riwayat pembayaran aktif: kolom ringkasan terisi, tanpa id.
 *
 * @return array<string, mixed>
 */
function barisBackupPascaMigrasi(array $ubah = []): array
{
    $baris = PesanProgram::factory()->dp()->create($ubah + [
        'id_program' => F::program()->id, // harga program Rp1.500.000, DP Rp500.000
        'status' => 'paid_dp',
        'paid_at' => '2026-11-20 10:00:00',
        'total_tagihan' => 1500000,
    ])->getAttributes();

    DB::table('pesan_programs')->delete();
    unset($baris['id']);

    // Seperti ekspor mentah: kolom ringkasan terisi seolah riwayatnya ada
    return $ubah + $baris + ['total_dibayar' => 500000, 'lunas_at' => null];
}

it('PesanProgramSeeder membuang ringkasan pembayaran dari backup, tetapi mempertahankan status, harga, dan paid_at', function () {
    $baris = barisBackupPascaMigrasi(['total_dibayar' => 500000, 'lunas_at' => '2026-11-25 10:00:00']);

    (new PesanProgramSeeder)->pulihkan([$baris]);

    $pulih = PesanProgram::query()->sole();
    expect($pulih->status)->toBe('paid_dp')
        ->and((int) $pulih->harga)->toBe(500000)
        ->and($pulih->paid_at)->toBe('2026-11-20 10:00:00')
        ->and($pulih->total_tagihan)->toBeNull()
        ->and($pulih->total_dibayar)->toBe(0)
        ->and($pulih->lunas_at)->toBeNull()
        ->and(PembayaranPesanan::query()->count())->toBe(0);
});

it('pesanan hasil PesanProgramSeeder dibangun riwayatnya oleh backfill (bukan dilewati karena ringkasan sudah terisi)', function () {
    (new PesanProgramSeeder)->pulihkan([barisBackupPascaMigrasi()]);

    $this->artisan('pembayaran:backfill')->assertSuccessful();

    $pesanan = PesanProgram::query()->sole();
    expect(F::jenis($pesanan))->toBe(['dp'])
        ->and($pesanan->total_tagihan)->toBe(1500000)
        ->and($pesanan->total_dibayar)->toBe(500000)
        ->and($pesanan->status)->toBe('paid_dp');
});

it('PesanProgramSeeder tetap memulihkan backup lama yang tidak punya kolom ringkasan', function () {
    $baris = barisBackupPascaMigrasi();
    unset($baris['total_tagihan'], $baris['total_dibayar'], $baris['lunas_at']);

    (new PesanProgramSeeder)->pulihkan([$baris]);

    expect(PesanProgram::query()->sole()->total_tagihan)->toBeNull();
});

it('JsonDataSeeder membuang ringkasan pembayaran dari baris pesan_programs, dan tidak menyentuh tabel lain', function () {
    $baris = barisBackupPascaMigrasi(['total_dibayar' => 500000, 'lunas_at' => '2026-11-25 10:00:00']);

    $seeder = new class extends JsonDataSeeder
    {
        public function masukkan(string $tabel, array $data): void
        {
            $this->seedTable($tabel, $data);
        }
    };
    $seeder->setCommand(Mockery::mock(Command::class)->shouldIgnoreMissing());
    $seeder->masukkan('pesan_programs', [$baris]);

    $pulih = PesanProgram::query()->sole();
    expect($pulih->status)->toBe('paid_dp')
        ->and($pulih->total_tagihan)->toBeNull()
        ->and($pulih->total_dibayar)->toBe(0)
        ->and($pulih->lunas_at)->toBeNull();
});

it('JsonDataSeeder mengosongkan pembayaran_pesanan bersama pesan_programs, supaya baris yatim tidak menempel ke pesanan baru ber-id sama', function () {
    $pesanan = F::pesanan('DP');
    F::layanan()->catat($pesanan, F::data(['jenis' => 'dp', 'nominal' => 500000, 'dibayar_at' => '2026-11-20']), F::admin());
    expect(PembayaranPesanan::query()->count())->toBe(1);

    $seeder = new class extends JsonDataSeeder
    {
        public function kosongkan(): void
        {
            $this->truncateTables();
        }
    };
    $seeder->setCommand(Mockery::mock(Command::class)->shouldIgnoreMissing());
    $seeder->kosongkan();

    // Riwayat ikut hilang bersama pesanannya (FK dimatikan saat seeder berjalan, jadi tidak ada cascade yang menolong)
    expect(PesanProgram::query()->count())->toBe(0)
        ->and(PembayaranPesanan::query()->count())->toBe(0);

    // Pesanan baru hasil impor yang kebetulan memakai id lama tidak mewarisi pembayaran siapa pun
    $baru = F::pesanan('DP', ['nama' => 'Peserta Hasil Impor']);
    expect(PembayaranPesanan::query()->where('pesan_program_id', $baru->id)->count())->toBe(0);
});
