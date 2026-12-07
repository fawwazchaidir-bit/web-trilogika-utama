<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migrasi tabel activity_log HARUS jalan pada urutan deploy di checklist: berkas migrasi diunggah dan
 * `migrate` dijalankan SEBELUM kode/paket/config baru ada. Saat itu config('activitylog.table_name') bernilai null,
 * dan `Schema::create(null, ...)` di MySQL gagal (error 1103 "Incorrect table name ''"). Di tes config selalu ada,
 * jadi kondisi itu direproduksi dengan mengosongkan config. DDL MySQL tidak transaksional, jadi migrasi juga harus
 * aman diulang bila gagal di tengah (kolom/indeks sudah terbentuk sebagian).
 */
const ALM_MIGRASI = [
    'create_activity_log_table' => 'database/migrations/2026_12_07_151737_create_activity_log_table.php',
    'add_event_column' => 'database/migrations/2026_12_07_151738_add_event_column_to_activity_log_table.php',
    'add_batch_uuid_column' => 'database/migrations/2026_12_07_151739_add_batch_uuid_column_to_activity_log_table.php',
    'add_ip_and_user_agent' => 'database/migrations/2026_12_07_160000_add_ip_and_user_agent_to_activity_log_table.php',
];

/** Instans migrasi seperti yang dibuat Migrator (mendukung kelas bernama maupun anonim). */
function almMigrasi(string $kunci): Migration
{
    $migrator = app('migrator');
    $resolve = new ReflectionMethod($migrator, 'resolvePath');

    return $resolve->invoke($migrator, base_path(ALM_MIGRASI[$kunci]));
}

function almUp(): void
{
    foreach (array_keys(ALM_MIGRASI) as $kunci) {
        almMigrasi($kunci)->up();
    }
}

function almDown(): void
{
    foreach (array_reverse(array_keys(ALM_MIGRASI)) as $kunci) {
        almMigrasi($kunci)->down();
    }
}

/** @return list<string> */
function almIndeks(string $tabel = 'activity_log'): array
{
    $baris = DB::select("select name from sqlite_master where type = 'index' and tbl_name = ? and name not like 'sqlite_%' order by name", [$tabel]);

    return array_map(fn ($b) => $b->name, $baris);
}

/** @return list<string> */
function almKolom(string $tabel = 'activity_log'): array
{
    $kolom = Schema::getColumnListing($tabel);
    sort($kolom);

    return $kolom;
}

const ALM_KOLOM_LENGKAP = [
    'batch_uuid', 'causer_id', 'causer_type', 'created_at', 'description', 'event', 'id', 'ip_address',
    'log_name', 'properties', 'subject_id', 'subject_type', 'updated_at', 'user_agent',
];

const ALM_INDEKS_LENGKAP = [
    'activity_log_causer_created_idx', 'activity_log_log_name_index', 'activity_log_logname_created_idx', 'causer', 'subject',
];

dataset('config activitylog saat deploy', [
    'config belum ada (paket/config belum diunggah)' => [['activitylog' => []]],
    'table_name null eksplisit' => [['activitylog.table_name' => null, 'activitylog.database_connection' => null]],
    'table_name string kosong (env kosong)' => [['activitylog.table_name' => '', 'activitylog.database_connection' => '']],
]);

test('skema lengkap setelah migrate (acuan untuk tes lain)', function () {
    expect(almKolom())->toBe(ALM_KOLOM_LENGKAP)
        ->and(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
});

test('up() keempat migrasi jalan tanpa config activitylog dan membentuk tabel, kolom, dan indeks', function (array $config) {
    almDown();
    expect(Schema::hasTable('activity_log'))->toBeFalse();

    config($config);
    almUp();

    expect(Schema::hasTable('activity_log'))->toBeTrue()
        ->and(almKolom())->toBe(ALM_KOLOM_LENGKAP)
        ->and(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
})->with('config activitylog saat deploy');

test('down() tanpa config activitylog membersihkan semuanya (rollback --step=4 pada urutan checklist)', function (array $config) {
    config($config);

    almDown();

    expect(Schema::hasTable('activity_log'))->toBeFalse();
})->with('config activitylog saat deploy');

test('down() bertahap melepas kolom dan indeks tiap migrasi tanpa menyentuh yang lain', function () {
    almMigrasi('add_ip_and_user_agent')->down();
    expect(almKolom())->not->toContain('ip_address')->not->toContain('user_agent')
        ->and(almIndeks())->toBe(['activity_log_log_name_index', 'causer', 'subject']);

    almMigrasi('add_batch_uuid_column')->down();
    expect(almKolom())->not->toContain('batch_uuid')->toContain('event');

    almMigrasi('add_event_column')->down();
    expect(almKolom())->not->toContain('event')->toContain('log_name');

    almMigrasi('create_activity_log_table')->down();
    expect(Schema::hasTable('activity_log'))->toBeFalse();
});

test('nama tabel dari config tetap dihormati bila config ada', function () {
    almDown();
    config(['activitylog.table_name' => 'audit_trail']);

    almUp();

    expect(Schema::hasTable('audit_trail'))->toBeTrue()
        ->and(Schema::hasTable('activity_log'))->toBeFalse()
        ->and(Schema::hasColumns('audit_trail', ['event', 'batch_uuid', 'ip_address', 'user_agent']))->toBeTrue()
        ->and(almIndeks('audit_trail'))->toContain('activity_log_causer_created_idx', 'activity_log_logname_created_idx');

    almDown();
    expect(Schema::hasTable('audit_trail'))->toBeFalse();
});

test('menjalankan up() dua kali tidak error dan skema tidak berubah (aman diulang)', function (array $config) {
    config($config);

    almUp();
    almUp();

    expect(almKolom())->toBe(ALM_KOLOM_LENGKAP)
        ->and(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
})->with('config activitylog saat deploy');

test('menjalankan down() dua kali tidak error', function () {
    almDown();
    almDown();

    expect(Schema::hasTable('activity_log'))->toBeFalse();
});

test('data log yang sudah ada tidak hilang bila up() diulang', function () {
    DB::table('activity_log')->insert([
        'log_name' => 'auth', 'description' => 'login', 'event' => 'login', 'ip_address' => '203.0.113.9',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    almUp();

    expect(DB::table('activity_log')->count())->toBe(1)
        ->and(DB::table('activity_log')->value('ip_address'))->toBe('203.0.113.9');
});

test('migrasi create pulih dari kegagalan di tengah: tabel sudah ada tetapi indeksnya belum (CREATE TABLE dan ADD INDEX adalah statement terpisah di MySQL)', function () {
    Schema::table('activity_log', function ($t) {
        $t->dropIndex('subject');
        $t->dropIndex('causer');
        $t->dropIndex('activity_log_log_name_index');
    });
    expect(almIndeks())->toBe(['activity_log_causer_created_idx', 'activity_log_logname_created_idx']);

    almMigrasi('create_activity_log_table')->up();

    expect(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
});

test('migrasi create pulih dari kegagalan di tengah: sebagian indeks sudah ada', function () {
    Schema::table('activity_log', fn ($t) => $t->dropIndex('causer'));

    almMigrasi('create_activity_log_table')->up();

    expect(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
});

test('migrasi ip/user agent pulih dari kegagalan di tengah: kolom sudah ada tetapi indeks belum', function () {
    Schema::table('activity_log', function ($t) {
        $t->dropIndex('activity_log_causer_created_idx');
        $t->dropIndex('activity_log_logname_created_idx');
    });
    expect(almIndeks())->toBe(['activity_log_log_name_index', 'causer', 'subject']);

    almMigrasi('add_ip_and_user_agent')->up();

    expect(almKolom())->toBe(ALM_KOLOM_LENGKAP)
        ->and(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
});

test('migrasi ip/user agent pulih dari kegagalan di tengah: satu indeks sudah ada, satu belum', function () {
    Schema::table('activity_log', fn ($t) => $t->dropIndex('activity_log_logname_created_idx'));

    almMigrasi('add_ip_and_user_agent')->up();

    expect(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
});

test('migrasi ip/user agent pulih dari kegagalan di tengah: hanya satu kolom yang sudah ada', function () {
    Schema::table('activity_log', function ($t) {
        $t->dropIndex('activity_log_causer_created_idx');
        $t->dropIndex('activity_log_logname_created_idx');
        $t->dropColumn('user_agent');
    });

    almMigrasi('add_ip_and_user_agent')->up();

    expect(almKolom())->toBe(ALM_KOLOM_LENGKAP)
        ->and(almIndeks())->toBe(ALM_INDEKS_LENGKAP);
});

test('migrasi event dan batch_uuid tidak error bila kolomnya sudah ada', function () {
    almMigrasi('add_event_column')->up();
    almMigrasi('add_batch_uuid_column')->up();

    expect(almKolom())->toBe(ALM_KOLOM_LENGKAP);
});

test('migrasi tidak bergantung pada kode aplikasi atau paket (berkasnya diunggah lebih dulu dari kode)', function (string $berkas) {
    $isi = file_get_contents(base_path($berkas));

    expect($isi)->not->toContain('Spatie\\')
        ->and($isi)->not->toContain('App\\')
        ->and($isi)->not->toContain('->change(');
})->with(array_values(ALM_MIGRASI));
