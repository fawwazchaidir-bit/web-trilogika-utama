<?php

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema as SchemaModel;
use App\Models\SertifikatKompetensi;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;

/**
 * FK e_sertifs dan sertifikat_kompetensis ke programs dan schemas semula onDelete('cascade'), sehingga
 * forceDelete program/skema di masa depan akan menghapus sertifikat terbit. Migrasi baru mengubahnya
 * menjadi RESTRICT. SQLite (test) tidak mendukung dropForeign, jadi migrasi dilewati di SQLite dan
 * SQL yang akan berjalan di MySQL produksi diperiksa lewat MySqlGrammar.
 */
const FKR_MIGRASI = 'database/migrations/2026_12_03_110000_ubah_fk_sertifikat_ke_restrict.php';

function fkrMigrasi(): object
{
    expect(file_exists(base_path(FKR_MIGRASI)))->toBeTrue();

    return require base_path(FKR_MIGRASI);
}

/** SQL MySQL (satu string per statement) untuk seluruh perubahan FK pada arah tertentu. */
function fkrSqlMysql(string $aksi): array
{
    $migrasi = fkrMigrasi();
    // Koneksi MySQL tiruan (PDO malas, tidak pernah dibuka): hanya untuk memilih grammar/driver saat menyusun SQL.
    $koneksi = new MySqlConnection(fn () => null);
    $grammar = new MySqlGrammar;
    $sql = [];

    foreach (['e_sertifs', 'sertifikat_kompetensis'] as $tabel) {
        $blueprint = new Blueprint($tabel);
        $migrasi->definisikan($blueprint, $tabel, $aksi);
        $sql = array_merge($sql, $blueprint->toSql($koneksi, $grammar));
    }

    return $sql;
}

dataset('tabel sertifikat', ['e_sertifs', 'sertifikat_kompetensis']);
dataset('induk sertifikat', [
    'program_id' => ['program_id', 'programs'],
    'schema_id' => ['schema_id', 'schemas'],
]);

test('SQL MySQL up: constraint program_id dan schema_id di-drop lalu dibuat ulang dengan on delete restrict', function (string $tabel, string $kolom, string $induk) {
    $sql = implode("\n", fkrSqlMysql('restrict'));

    expect($sql)
        ->toContain("alter table `{$tabel}` drop foreign key `{$tabel}_{$kolom}_foreign`")
        ->toContain("alter table `{$tabel}` add constraint `{$tabel}_{$kolom}_foreign` foreign key (`{$kolom}`) references `{$induk}` (`id`) on delete restrict");
})->with('tabel sertifikat')->with('induk sertifikat');

test('SQL MySQL up tidak memakai cascade dan tidak menyentuh FK peserta_id', function () {
    $sql = implode("\n", fkrSqlMysql('restrict'));

    expect($sql)->not->toContain('cascade')
        ->and($sql)->not->toContain('peserta_id')
        ->and($sql)->not->toContain('set null')
        ->and($sql)->not->toContain('drop column')
        ->and(substr_count($sql, 'on delete restrict'))->toBe(4);
});

test('SQL MySQL down mengembalikan on delete cascade untuk keempat FK', function () {
    $sql = implode("\n", fkrSqlMysql('cascade'));

    expect(substr_count($sql, 'on delete cascade'))->toBe(4)
        ->and($sql)->not->toContain('restrict')
        ->and($sql)->not->toContain('peserta_id');
});

test('nama constraint yang di-drop sama dengan konvensi migrasi pembuat tabel (tanpa nama eksplisit)', function () {
    $e = file_get_contents(base_path('database/migrations/2025_12_02_173151_create_e_sertifs_table.php'));
    $k = file_get_contents(base_path('database/migrations/2026_01_09_101029_create_sertifikat_kompetensis_table.php'));

    foreach ([$e, $k] as $isi) {
        expect($isi)
            ->toContain("foreignId('program_id')->constrained('programs')")
            ->toContain("foreignId('schema_id')->constrained('schemas')")
            ->not->toContain('->foreign(');
    }
});

test('migrasi baru tidak memakai cascade dan file migrasi lama tidak diubah menjadi restrict', function () {
    $isi = file_get_contents(base_path(FKR_MIGRASI));

    expect($isi)->toContain('restrictOnDelete()')->and($isi)->not->toContain("onDelete('cascade')");
    expect(file_get_contents(base_path('database/migrations/2025_12_02_173151_create_e_sertifs_table.php')))->toContain("->onDelete('cascade')");
});

test('di SQLite up() dan down() adalah no-op dan tidak melempar exception', function () {
    expect(DB::getDriverName())->toBe('sqlite');

    $migrasi = fkrMigrasi();
    $migrasi->up();
    $migrasi->down();

    expect(Illuminate\Support\Facades\Schema::hasTable('e_sertifs'))->toBeTrue();
});

test('menghapus program atau skema (soft delete) tidak menghapus sertifikat kompetensi maupun e-sertifikat', function () {
    $program = Program::unguarded(fn () => Program::create(['title' => 'Program FK', 'link' => 'program-fk', 'harga' => 1000, 'content' => 'isi', 'status' => 'active']));
    $schema = SchemaModel::unguarded(fn () => SchemaModel::create(['nomor' => 'SKM-FK', 'jenis' => 'KKNI', 'judul' => 'Skema FK']));
    $peserta = Peserta::unguarded(fn () => Peserta::create(['nama' => 'Peserta FK', 'email' => 'fk@example.test', 'alamat' => 'Jl. FK']));
    $attr = ['peserta_id' => $peserta->id, 'program_id' => $program->id, 'schema_id' => $schema->id, 'status' => 'draft'];
    $e = ESertif::unguarded(fn () => ESertif::create($attr));
    $k = SertifikatKompetensi::unguarded(fn () => SertifikatKompetensi::create($attr));

    $program->delete();
    $schema->delete();

    expect(ESertif::find($e->id))->not->toBeNull()
        ->and(SertifikatKompetensi::find($k->id))->not->toBeNull();
});
