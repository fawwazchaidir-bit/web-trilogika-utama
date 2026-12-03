<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * programs.kurikulum yang disimpan lewat form admin tersimpan ter-encode dua
 * kali: nilai mentah kolom berupa string JSON di dalam string JSON, bukan JSON
 * array. Migrasi ini menulis ulang HANYA baris yang nilainya berupa string
 * JSON yang, bila di-decode sekali lagi, menghasilkan array/objek. Baris lain
 * (JSON benar, NULL, string kosong, teks biasa, JSON rusak) tidak disentuh.
 *
 * Aman dijalankan ulang (idempoten): baris yang sudah benar tidak lagi cocok.
 * Diproses per potongan (chunkById), memakai query builder sehingga updated_at
 * tidak berubah, dan baris yang di-soft-delete ikut dibereskan.
 *
 * PERHATIAN: migrasi ini MENULIS ULANG data produksi. Backup database
 * (minimal tabel programs) sebelum migrate, dan jalankan saat deploy.
 *
 * Verifikasi hitung baris ter-encode ganda (MySQL), sebelum = N, sesudah = 0:
 *   SELECT COUNT(*) FROM programs
 *   WHERE kurikulum IS NOT NULL
 *     AND JSON_TYPE(kurikulum) = 'STRING'
 *     AND CASE WHEN JSON_VALID(JSON_UNQUOTE(kurikulum))
 *              THEN JSON_TYPE(JSON_UNQUOTE(kurikulum)) IN ('ARRAY', 'OBJECT')
 *              ELSE 0 END;
 * Cadangan cepat sebelum migrate (opsional):
 *   CREATE TABLE programs_kurikulum_backup AS SELECT id, kurikulum FROM programs;
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('programs')
            ->whereNotNull('kurikulum')
            ->chunkById(200, function ($baris) {
                foreach ($baris as $program) {
                    $perbaikan = $this->luruskan($program->kurikulum);

                    if ($perbaikan === null) {
                        continue;
                    }

                    // Query builder: updated_at tidak ikut berubah.
                    DB::table('programs')
                        ->where('id', $program->id)
                        ->update(['kurikulum' => $perbaikan]);
                }
            });
    }

    /**
     * Tidak bisa dibalik: setelah normalisasi, baris yang dulu ter-encode ganda
     * tidak dapat dibedakan dari data yang memang benar sejak awal, dan
     * meng-encode ganda kembali hanya akan mengulang bug. Pulihkan dari backup
     * database bila perlu.
     */
    public function down(): void
    {
        //
    }

    /**
     * JSON satu lapis bila $mentah adalah string JSON yang isinya masih string
     * JSON array/objek; null bila baris tidak perlu disentuh.
     */
    private function luruskan(mixed $mentah): ?string
    {
        if (! is_string($mentah) || $mentah === '') {
            return null;
        }

        $pertama = json_decode($mentah);

        if (! is_string($pertama)) {
            return null;
        }

        $kedua = json_decode($pertama);

        if (! is_array($kedua) && ! is_object($kedua)) {
            return null;
        }

        return json_encode($kedua);
    }
};
