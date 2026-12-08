<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sertifikat kompetensi sebelumnya mencetak durasi dari batch pertama program, apa pun batch
 * pesertanya. Kolom ini menyimpan batch yang dipilih saat pengajuan (pola sama dengan e_sertifs).
 * Nullable: baris lama tetap null dan memakai batch pertama program (perilaku lama). FK ON DELETE
 * SET NULL (program_schedules memakai soft delete, jadi alur normal tidak menyentuhnya).
 *
 * Idempoten: dilewati bila kolom sudah ada. Tidak ada data yang diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sertifikat_kompetensis', 'program_schedule_id')) {
            return;
        }

        Schema::table('sertifikat_kompetensis', function (Blueprint $table) {
            $this->definisikan($table);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sertifikat_kompetensis', 'program_schedule_id')) {
            return;
        }

        Schema::table('sertifikat_kompetensis', function (Blueprint $table) {
            // SQLite (test/dev) tidak membuat FK pada ALTER TABLE dan tidak bisa dropForeign.
            if (DB::getDriverName() !== 'sqlite') {
                $table->dropForeign(['program_schedule_id']);
            }

            $table->dropColumn('program_schedule_id');
        });
    }

    /**
     * Definisi kolom dan FK. Publik agar test dapat membangun SQL MySQL-nya dengan MySqlGrammar
     * tanpa koneksi MySQL.
     */
    public function definisikan(Blueprint $table): void
    {
        $table->foreignId('program_schedule_id')
            ->nullable()
            ->after('program_id')
            ->constrained('program_schedules')
            ->nullOnDelete();
    }
};
