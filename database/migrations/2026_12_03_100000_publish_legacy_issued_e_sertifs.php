<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sertifikat yang terbit SEBELUM kolom `status` ditambahkan
 * (2025_12_18_172000_modify_esertifs_table, default 'draft') ikut berstatus
 * 'draft' padahal sudah resmi diterbitkan. Sejak pencarian publik hanya
 * menampilkan 'published', alumni batch lama tidak bisa menemukan sertifikatnya.
 *
 * Yang dipindah ke 'published' HANYA draft yang sudah punya nomor sertifikat,
 * UUID, dan tanggal terbit. Draft sungguhan (belum di-ACC super-admin) selalu
 * kosong di ketiga kolom itu (lihat SertifikatService::createSertifikat dan
 * publishSertifikat), jadi tidak ikut terbit.
 *
 * Cek dulu di produksi sebelum migrate:
 *   SELECT status, COUNT(*) FROM e_sertifs GROUP BY status;
 *   SELECT COUNT(*) FROM e_sertifs WHERE status = 'draft'
 *     AND no_sertifikat IS NOT NULL AND no_sertifikat <> ''
 *     AND uuid IS NOT NULL AND uuid <> '' AND tanggal_terbit IS NOT NULL;   -- = jumlah yang diperbaiki
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('e_sertifs')
            ->where('status', 'draft')
            ->whereNotNull('no_sertifikat')->where('no_sertifikat', '!=', '')
            ->whereNotNull('uuid')->where('uuid', '!=', '')
            ->whereNotNull('tanggal_terbit')
            ->update(['status' => 'published']);
    }

    /**
     * Tidak bisa dibalik dengan aman: setelah migrasi, sertifikat lama tidak
     * dapat dibedakan dari yang diterbitkan lewat alur normal.
     */
    public function down(): void
    {
        //
    }
};
