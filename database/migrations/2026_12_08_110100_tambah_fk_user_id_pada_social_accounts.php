<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S12: social_accounts.user_id semula BIGINT (bertanda) tanpa FK. Akun yang dihapus meninggalkan
 * baris yatim, dan login Google orang itu ditolak selamanya karena provider_id sudah terdaftar.
 *
 * - Semua database: baris yatim (user_id tidak ada di users) dihapus.
 * - MySQL: kolom disamakan menjadi BIGINT UNSIGNED (syarat FK ke users.id), lalu dipasang FK
 *   user_id -> users.id ON DELETE CASCADE. Nama constraint dicari dari information_schema, bukan
 *   ditebak. Tanpa method change() Blueprint karena doctrine/dbal hanya require-dev.
 * - SQLite (test/dev): migrasi pembuat tabel sudah memasang FK, jadi bagian FK dilewati.
 *
 * Idempoten: bila FK CASCADE ke users dan tipe kolom sudah benar, tidak ada yang diubah.
 */
return new class extends Migration
{
    private const TABEL = 'social_accounts';

    private const KOLOM = 'user_id';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABEL) || ! Schema::hasColumn(self::TABEL, self::KOLOM)) {
            return;
        }

        // Hapus baris yatim lebih dulu (semua driver); tanpa ini FK tidak bisa dipasang.
        DB::table(self::TABEL)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('users')->whereColumn('users.id', self::TABEL.'.'.self::KOLOM))
            ->delete();

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->susunSql($this->infoKolom(), $this->infoFk()) as $sql) {
            DB::statement($sql);
        }
    }

    /**
     * Rollback hanya melepas FK. Baris yatim yang sudah dihapus tidak dapat dikembalikan.
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::TABEL) || ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->infoFk() as $fk) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', self::TABEL, $fk->nama));
        }
    }

    /**
     * Susun statement MySQL dari kondisi nyata tabel. Murni (tanpa akses database) supaya bisa diuji
     * tanpa koneksi MySQL.
     *
     * @param  object|null  $kolom  {tipe, boleh_null} dari information_schema.COLUMNS
     * @param  array<int, object>  $fks  {nama, aturan_hapus, tabel_induk} untuk setiap FK pada user_id
     * @return array<int, string>
     */
    public function susunSql(?object $kolom, array $fks): array
    {
        if ($kolom === null) {
            return [];
        }

        $tipe = strtolower((string) $kolom->tipe);
        $tipeBenar = str_starts_with($tipe, 'bigint') && str_contains($tipe, 'unsigned');
        $fkBenar = count($fks) === 1
            && strtoupper((string) $fks[0]->aturan_hapus) === 'CASCADE'
            && strtolower((string) $fks[0]->tabel_induk) === 'users';

        if ($tipeBenar && $fkBenar) {
            return [];
        }

        $sql = [];

        foreach ($fks as $fk) {
            $sql[] = sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', self::TABEL, $fk->nama);
        }

        if (! $tipeBenar) {
            $sql[] = sprintf('ALTER TABLE `%s` MODIFY `%s` BIGINT UNSIGNED NOT NULL', self::TABEL, self::KOLOM);
        }

        $sql[] = sprintf(
            'ALTER TABLE `%1$s` ADD CONSTRAINT `%1$s_%2$s_foreign` FOREIGN KEY (`%2$s`) REFERENCES `users` (`id`) ON DELETE CASCADE',
            self::TABEL,
            self::KOLOM
        );

        return $sql;
    }

    private function infoKolom(): ?object
    {
        return DB::selectOne(
            'SELECT COLUMN_TYPE AS tipe, IS_NULLABLE AS boleh_null FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [self::TABEL, self::KOLOM]
        );
    }

    /** @return array<int, object> */
    private function infoFk(): array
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
            [self::TABEL, self::KOLOM]
        );
    }
};
