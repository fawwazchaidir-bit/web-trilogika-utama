<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T1: kolom created_by pada surats, promo_codes, dan referral_codes semula NOT NULL dengan FK
 * ON DELETE CASCADE ke users. Menghapus akun admin ikut menghapus semua surat, kode promo, dan
 * kode referral buatannya (tidak bisa dikembalikan). Diubah menjadi nullable + ON DELETE SET NULL.
 *
 * Migrasi ini hanya mengubah database yang SUDAH ada (produksi MySQL). Migrasi pembuat tabel
 * sudah disesuaikan (nullable + nullOnDelete), jadi database baru/test (SQLite) langsung memakai
 * skema akhir dan migrasi ini dilewati. Di MySQL, nama constraint TIDAK ditebak: dicari dari
 * information_schema karena tabel promo_codes dibuat di balik if (!hasTable) sehingga skema
 * produksinya bisa berbeda dari migrasi. Tanpa method change() Blueprint karena doctrine/dbal hanya require-dev.
 *
 * Idempoten: bila kolom sudah nullable dengan satu FK SET NULL ke users, tidak ada yang dijalankan.
 * Baris yatim (created_by menunjuk user yang tidak ada) di-NULL-kan agar FK baru bisa dipasang.
 */
return new class extends Migration
{
    private const TABEL = ['surats', 'promo_codes', 'referral_codes'];

    private const KOLOM = 'created_by';

    public function up(): void
    {
        if (! $this->isMysql()) {
            return;
        }

        foreach (self::TABEL as $tabel) {
            if (! Schema::hasTable($tabel) || ! Schema::hasColumn($tabel, self::KOLOM)) {
                continue;
            }

            foreach ($this->susunSql($tabel, $this->infoKolom($tabel), $this->infoFk($tabel)) as $sql) {
                DB::statement($sql);
            }
        }
    }

    /**
     * Rollback mengembalikan FK ke ON DELETE CASCADE (perilaku lama yang berbahaya). Kolom dibiarkan
     * nullable karena baris dengan created_by NULL mungkin sudah ada dan tidak bisa dipaksa NOT NULL.
     */
    public function down(): void
    {
        if (! $this->isMysql()) {
            return;
        }

        foreach (self::TABEL as $tabel) {
            if (! Schema::hasTable($tabel) || ! Schema::hasColumn($tabel, self::KOLOM)) {
                continue;
            }

            foreach ($this->infoFk($tabel) as $fk) {
                DB::statement(sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', $tabel, $fk->nama));
            }
            DB::statement($this->sqlTambahFk($tabel, 'CASCADE'));
        }
    }

    /**
     * Susun statement MySQL untuk satu tabel dari kondisi nyatanya. Murni (tanpa akses database)
     * supaya bisa diuji tanpa koneksi MySQL.
     *
     * @param  object|null  $kolom  {tipe, boleh_null} dari information_schema.COLUMNS, null bila kolom tidak ada
     * @param  array<int, object>  $fks  {nama, aturan_hapus, tabel_induk} untuk setiap FK pada kolom created_by
     * @return array<int, string>
     */
    public function susunSql(string $tabel, ?object $kolom, array $fks): array
    {
        if ($kolom === null) {
            return [];
        }

        $sudahAkhir = strtoupper((string) $kolom->boleh_null) === 'YES'
            && $this->tipeKolomSamaDenganUsers((string) $kolom->tipe)
            && count($fks) === 1
            && strtoupper((string) $fks[0]->aturan_hapus) === 'SET NULL'
            && strtolower((string) $fks[0]->tabel_induk) === 'users';

        if ($sudahAkhir) {
            return [];
        }

        $sql = [];

        // Nama FK dipakai apa adanya dari database, bukan dari konvensi Laravel.
        foreach ($fks as $fk) {
            $sql[] = sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', $tabel, $fk->nama);
        }

        // Tipe disamakan dengan users.id (BIGINT UNSIGNED) supaya FK bisa dipasang.
        $sql[] = sprintf('ALTER TABLE `%s` MODIFY `%s` BIGINT UNSIGNED NULL', $tabel, self::KOLOM);

        // Baris yatim (user sudah tidak ada) dikosongkan; tanpa ini ADD FOREIGN KEY gagal.
        $sql[] = sprintf(
            'UPDATE `%1$s` SET `%2$s` = NULL WHERE `%2$s` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `users` WHERE `users`.`id` = `%1$s`.`%2$s`)',
            $tabel,
            self::KOLOM
        );

        $sql[] = $this->sqlTambahFk($tabel, 'SET NULL');

        return $sql;
    }

    private function sqlTambahFk(string $tabel, string $aturanHapus): string
    {
        return sprintf(
            'ALTER TABLE `%1$s` ADD CONSTRAINT `%1$s_%2$s_foreign` FOREIGN KEY (`%2$s`) REFERENCES `users` (`id`) ON DELETE %3$s',
            $tabel,
            self::KOLOM,
            $aturanHapus
        );
    }

    private function tipeKolomSamaDenganUsers(string $tipe): bool
    {
        $tipe = strtolower($tipe);

        return str_starts_with($tipe, 'bigint') && str_contains($tipe, 'unsigned');
    }

    private function infoKolom(string $tabel): ?object
    {
        return DB::selectOne(
            'SELECT COLUMN_TYPE AS tipe, IS_NULLABLE AS boleh_null FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$tabel, self::KOLOM]
        );
    }

    /** @return array<int, object> */
    private function infoFk(string $tabel): array
    {
        return DB::select(
            'SELECT k.CONSTRAINT_NAME AS nama, r.DELETE_RULE AS aturan_hapus, k.REFERENCED_TABLE_NAME AS tabel_induk
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
              AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
              AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? AND k.COLUMN_NAME = ?
               AND k.REFERENCED_TABLE_NAME IS NOT NULL',
            [$tabel, self::KOLOM]
        );
    }

    private function isMysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
