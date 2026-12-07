<?php

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Migrasi S12: FK social_accounts.user_id -> users.id ON DELETE CASCADE. SQL MySQL diperiksa lewat
 * method murni susunSql(); pembersihan baris yatim dijalankan nyata di SQLite.
 */
const S12M_MIGRASI = 'database/migrations/2026_12_08_110100_tambah_fk_user_id_pada_social_accounts.php';

function s12mMigrasi(): object
{
    expect(file_exists(base_path(S12M_MIGRASI)))->toBeTrue();

    return require base_path(S12M_MIGRASI);
}

function s12mKolom(string $tipe = 'bigint unsigned', string $bolehNull = 'NO'): object
{
    return (object) ['tipe' => $tipe, 'boleh_null' => $bolehNull];
}

function s12mFk(string $nama, string $aturan = 'CASCADE', string $induk = 'users'): object
{
    return (object) ['nama' => $nama, 'aturan_hapus' => $aturan, 'tabel_induk' => $induk];
}

test('S12 migrasi MySQL: kolom BIGINT bertanda diubah ke UNSIGNED lalu FK CASCADE ke users dipasang', function () {
    $sql = s12mMigrasi()->susunSql(s12mKolom('bigint', 'NO'), []);

    expect($sql)->toBe([
        'ALTER TABLE `social_accounts` MODIFY `user_id` BIGINT UNSIGNED NOT NULL',
        'ALTER TABLE `social_accounts` ADD CONSTRAINT `social_accounts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE',
    ]);
});

test('S12 migrasi MySQL: kolom sudah UNSIGNED tidak diubah tipenya, hanya FK dipasang', function () {
    $sql = s12mMigrasi()->susunSql(s12mKolom('bigint(20) unsigned', 'NO'), []);

    expect($sql)->toHaveCount(1)->and($sql[0])->toContain('ADD CONSTRAINT')->and($sql[0])->toContain('ON DELETE CASCADE');
});

test('S12 migrasi MySQL: FK yang ada tetapi bukan CASCADE di-drop memakai namanya lalu dipasang ulang', function () {
    $sql = s12mMigrasi()->susunSql(s12mKolom('bigint unsigned', 'NO'), [s12mFk('fk_sosial_user', 'RESTRICT')]);

    expect($sql)->toHaveCount(2)
        ->and($sql[0])->toBe('ALTER TABLE `social_accounts` DROP FOREIGN KEY `fk_sosial_user`')
        ->and($sql[1])->toContain('ON DELETE CASCADE');
});

test('S12 migrasi MySQL idempoten: tipe benar dan FK CASCADE ke users sudah ada tidak menghasilkan statement', function () {
    $migrasi = s12mMigrasi();

    expect($migrasi->susunSql(s12mKolom('bigint unsigned', 'NO'), [s12mFk('social_accounts_user_id_foreign', 'CASCADE')]))->toBe([])
        ->and($migrasi->susunSql(null, []))->toBe([]);
});

test('S12 migrasi: baris yatim dihapus, baris valid dipertahankan, dan aman dijalankan berulang', function () {
    $user = User::factory()->create();
    $user->socialAccounts()->create(['provider_id' => 'g-valid', 'provider_name' => 'google']);

    // Yatim seperti data produksi lama: dibuat saat FK dimatikan sesaat (tes tidak dibungkus transaksi).
    expect(DB::transactionLevel())->toBe(0);
    DB::statement('PRAGMA foreign_keys = OFF');
    foreach (['g-yatim-1' => 5001, 'g-yatim-2' => 5002] as $provider => $userId) {
        DB::table('social_accounts')->insert(['user_id' => $userId, 'provider_id' => $provider, 'provider_name' => 'google']);
    }
    DB::statement('PRAGMA foreign_keys = ON');
    expect(SocialAccount::count())->toBe(3);

    $migrasi = s12mMigrasi();
    $migrasi->up();
    $migrasi->up();

    expect(SocialAccount::pluck('provider_id')->all())->toBe(['g-valid']);
});

test('S12 migrasi memakai information_schema, tidak memakai ->change(), dan migrasi pembuat tabel memasang FK cascade', function () {
    $isi = file_get_contents(base_path(S12M_MIGRASI));
    $buat = file_get_contents(base_path('database/migrations/2024_03_14_040239_create_social_accounts_table.php'));

    expect($isi)->toContain('information_schema.KEY_COLUMN_USAGE')
        ->and($isi)->not->toContain('->change(')
        ->and($buat)->toContain("foreignId('user_id')->constrained()->cascadeOnDelete()");
});
