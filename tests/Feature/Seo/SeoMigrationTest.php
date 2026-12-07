<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migrasi SEO harus aditif (kolom baru nullable, tabel baru) supaya aman dijalankan SEBELUM kode baru
 * aktif: kode lama tetap berjalan di skema baru. Lihat docs/CHECKLIST-DEPLOY-SEO.md (urutan wajib).
 * Mengubah migrasi ini menjadi breaking (NOT NULL tanpa default, rename/hapus kolom) membuat tes ini merah.
 */
test('kolom SEO baru semuanya nullable', function () {
    $diharapkan = [
        'articles' => ['meta_title', 'meta_description', 'image_alt'],
        'portofolios' => ['meta_title', 'meta_description', 'image_alt'],
        'categories' => ['meta_title', 'meta_description'],
        'programs' => ['image_alt'],
    ];

    foreach ($diharapkan as $tabel => $kolom) {
        $info = collect(DB::select("PRAGMA table_info($tabel)"))->keyBy('name');

        foreach ($kolom as $nama) {
            expect($info->has($nama))->toBeTrue("$tabel.$nama ada");
            expect((int) $info[$nama]->notnull)->toBe(0, "$tabel.$nama harus nullable");
        }
    }
});

test('tabel slug_redirects ada dengan kunci unik per jenis dan slug lama', function () {
    expect(Schema::hasTable('slug_redirects'))->toBeTrue()
        ->and(Schema::hasColumns('slug_redirects', ['type', 'old_slug', 'model_id']))->toBeTrue();

    DB::table('slug_redirects')->insert(['type' => 'program', 'old_slug' => 'a', 'model_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => DB::table('slug_redirects')->insert(['type' => 'program', 'old_slug' => 'a', 'model_id' => 2, 'created_at' => now(), 'updated_at' => now()]))
        ->toThrow(\Illuminate\Database\QueryException::class);
});
