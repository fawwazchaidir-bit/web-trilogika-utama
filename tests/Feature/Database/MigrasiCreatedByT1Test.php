<?php

use Illuminate\Support\Facades\DB;

/**
 * Migrasi T1: created_by pada surats, promo_codes, referral_codes -> nullable + ON DELETE SET NULL.
 * Produksi memakai MySQL sedangkan tes memakai SQLite, jadi SQL MySQL-nya diperiksa lewat method murni
 * susunSql() (masukan = kondisi information_schema yang disimulasikan, keluaran = daftar statement),
 * tanpa koneksi MySQL.
 */
const T1M_MIGRASI = 'database/migrations/2026_12_08_110000_ubah_fk_created_by_menjadi_set_null.php';

function t1mMigrasi(): object
{
    expect(file_exists(base_path(T1M_MIGRASI)))->toBeTrue();

    return require base_path(T1M_MIGRASI);
}

function t1mKolom(string $tipe = 'bigint unsigned', string $bolehNull = 'NO'): object
{
    return (object) ['tipe' => $tipe, 'boleh_null' => $bolehNull];
}

function t1mFk(string $nama, string $aturan = 'CASCADE', string $induk = 'users'): object
{
    return (object) ['nama' => $nama, 'aturan_hapus' => $aturan, 'tabel_induk' => $induk];
}

test('T1 migrasi MySQL: FK lama CASCADE di-drop memakai nama aslinya, kolom dijadikan NULL, yatim dikosongkan, FK SET NULL dipasang', function (string $tabel) {
    $sql = t1mMigrasi()->susunSql($tabel, t1mKolom(), [t1mFk("{$tabel}_created_by_foreign")]);

    expect($sql)->toHaveCount(4)
        ->and($sql[0])->toBe("ALTER TABLE `{$tabel}` DROP FOREIGN KEY `{$tabel}_created_by_foreign`")
        ->and($sql[1])->toBe("ALTER TABLE `{$tabel}` MODIFY `created_by` BIGINT UNSIGNED NULL")
        ->and($sql[2])->toStartWith("UPDATE `{$tabel}` SET `created_by` = NULL WHERE `created_by` IS NOT NULL AND NOT EXISTS")
        ->and($sql[3])->toBe("ALTER TABLE `{$tabel}` ADD CONSTRAINT `{$tabel}_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL");
})->with(['surats', 'promo_codes', 'referral_codes']);

test('T1 migrasi MySQL: nama FK tidak ditebak, nama non-konvensional dari database dipakai apa adanya', function () {
    $sql = t1mMigrasi()->susunSql('promo_codes', t1mKolom(), [t1mFk('fk_promo_pembuat')]);

    expect($sql[0])->toBe('ALTER TABLE `promo_codes` DROP FOREIGN KEY `fk_promo_pembuat`')
        ->and(implode("\n", $sql))->not->toContain('promo_codes_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE');
});

test('T1 migrasi MySQL: tabel tanpa FK sama sekali (dibuat manual) tidak di-drop tetapi tetap diberi FK SET NULL', function () {
    $sql = t1mMigrasi()->susunSql('promo_codes', t1mKolom('int(11)', 'NO'), []);

    expect(implode("\n", $sql))->not->toContain('DROP FOREIGN KEY')
        ->and($sql[0])->toBe('ALTER TABLE `promo_codes` MODIFY `created_by` BIGINT UNSIGNED NULL')
        ->and(end($sql))->toContain('ON DELETE SET NULL');
});

test('T1 migrasi MySQL: urutan drop FK, ubah kolom, bersihkan yatim, pasang FK (UPDATE tidak boleh sebelum kolom NULL)', function () {
    $sql = t1mMigrasi()->susunSql('surats', t1mKolom(), [t1mFk('a'), t1mFk('b')]);

    expect($sql)->toHaveCount(5)
        ->and($sql[0])->toContain('DROP FOREIGN KEY `a`')
        ->and($sql[1])->toContain('DROP FOREIGN KEY `b`')
        ->and($sql[2])->toContain('MODIFY')
        ->and($sql[3])->toStartWith('UPDATE')
        ->and($sql[4])->toContain('ADD CONSTRAINT');
});

test('T1 migrasi MySQL idempoten: kolom sudah NULL dengan satu FK SET NULL ke users tidak menghasilkan statement', function () {
    $migrasi = t1mMigrasi();

    expect($migrasi->susunSql('surats', t1mKolom('bigint unsigned', 'YES'), [t1mFk('surats_created_by_foreign', 'SET NULL')]))->toBe([])
        ->and($migrasi->susunSql('surats', t1mKolom('bigint(20) unsigned', 'YES'), [t1mFk('x', 'set null')]))->toBe([])
        ->and($migrasi->susunSql('surats', null, []))->toBe([]);

    // FK SET NULL tetapi kolom masih NOT NULL, atau FK RESTRICT: belum final.
    expect($migrasi->susunSql('surats', t1mKolom('bigint unsigned', 'NO'), [t1mFk('x', 'SET NULL')]))->not->toBe([])
        ->and($migrasi->susunSql('surats', t1mKolom('bigint unsigned', 'YES'), [t1mFk('x', 'RESTRICT')]))->not->toBe([]);
});

test('T1 migrasi memakai information_schema untuk mencari nama FK dan tidak memakai ->change()', function () {
    $isi = file_get_contents(base_path(T1M_MIGRASI));

    expect($isi)->toContain('information_schema.KEY_COLUMN_USAGE')
        ->and($isi)->toContain('information_schema.REFERENTIAL_CONSTRAINTS')
        ->and($isi)->not->toContain('->change(')
        ->and($isi)->not->toContain('dropForeign(');
});

test('T1 migrasi di SQLite: up() dan down() tidak mengubah apa pun dan skema tetap SET NULL', function () {
    expect(DB::getDriverName())->toBe('sqlite');

    $migrasi = t1mMigrasi();
    $migrasi->up();
    $migrasi->up();
    $migrasi->down();

    foreach (['surats', 'promo_codes', 'referral_codes'] as $tabel) {
        $fk = collect(DB::select("PRAGMA foreign_key_list({$tabel})"))->firstWhere('from', 'created_by');
        expect(strtoupper($fk->on_delete))->toBe('SET NULL');
    }
});

test('T1 migrasi pembuat tabel diubah menjadi nullable + nullOnDelete sehingga database baru langsung memakai skema akhir', function (string $berkas) {
    $isi = file_get_contents(base_path($berkas));

    expect($isi)->toContain("foreignId('created_by')->nullable()->constrained('users')->nullOnDelete()")
        ->and($isi)->not->toContain("onDelete('cascade')->")
        ->and($isi)->not->toMatch("/created_by'\)->constrained\('users'\)->onDelete\('cascade'\)/");
})->with([
    'database/migrations/2026_01_28_153000_create_surats_table.php',
    'database/migrations/2026_02_05_083500_create_promo_codes_table.php',
    'database/migrations/2025_12_23_135647_create_referral_codes_table.php',
]);
