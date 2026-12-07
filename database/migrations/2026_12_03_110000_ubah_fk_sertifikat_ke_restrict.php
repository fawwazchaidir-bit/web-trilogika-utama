<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FK program_id dan schema_id pada e_sertifs dan sertifikat_kompetensis semula ON DELETE CASCADE:
 * hapus keras (forceDelete) program atau skema akan ikut menghapus sertifikat yang sudah terbit.
 * Diubah menjadi RESTRICT supaya database menolak penghapusan tersebut. Program dan skema memakai
 * soft delete, jadi alur normal aplikasi tidak terpengaruh. FK peserta_id TIDAK diubah (dijaga di
 * PesertaController::destroy). Tidak ada data yang diubah; hanya constraint.
 *
 * Nama constraint mengikuti konvensi Laravel dari migrasi pembuat tabel
 * (foreignId()->constrained() tanpa nama): {tabel}_{kolom}_foreign.
 *
 * Catatan: SQLite (dipakai test) di Laravel 10 tidak mendukung dropForeign, sehingga migrasi dilewati
 * di SQLite. Basis data SQLite hanya untuk test/dev sementara, produksi memakai MySQL.
 */
return new class extends Migration
{
    private const TABEL = ['e_sertifs', 'sertifikat_kompetensis'];

    private const KOLOM_INDUK = ['program_id' => 'programs', 'schema_id' => 'schemas'];

    public function up(): void
    {
        $this->terapkan('restrict');
    }

    public function down(): void
    {
        $this->terapkan('cascade');
    }

    /**
     * Susun perintah drop + tambah ulang FK pada satu tabel. Publik agar test dapat membangun
     * SQL MySQL-nya dengan MySqlGrammar tanpa koneksi MySQL.
     */
    public function definisikan(Blueprint $table, string $namaTabel, string $aksi): void
    {
        foreach (self::KOLOM_INDUK as $kolom => $induk) {
            $table->dropForeign($namaTabel.'_'.$kolom.'_foreign');

            $fk = $table->foreign($kolom)->references('id')->on($induk);
            $aksi === 'restrict' ? $fk->restrictOnDelete() : $fk->cascadeOnDelete();
        }
    }

    private function terapkan(string $aksi): void
    {
        // SQLite tidak bisa dropForeign (RuntimeException di Laravel 10); lewati.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach (self::TABEL as $tabel) {
            Schema::table($tabel, function (Blueprint $table) use ($tabel, $aksi) {
                $this->definisikan($table, $tabel, $aksi);
            });
        }
    }
};
