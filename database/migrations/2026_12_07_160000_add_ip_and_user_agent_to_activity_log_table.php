<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log aktivitas: siapa melakukan apa, kapan, DARI MANA. Tambah IP dan user agent (additive, aman di-rollback)
 * serta indeks untuk filter halaman log (pelaku + waktu, jenis log + waktu).
 *
 * Mandiri dan aman diulang (alasannya di migrasi create_activity_log_table). Migrasi ini paling rawan terhenti
 * di tengah di MySQL karena tiap kolom/indeks adalah statement ALTER terpisah yang tidak bisa di-rollback.
 * Maka tiap kolom dan tiap indeks diperiksa sendiri-sendiri dan hanya yang belum ada yang dibuat.
 *
 * Indeks ini tidak butuh doctrine/dbal (hanya ada di require-dev): keberadaan indeks dibaca langsung dari
 * information_schema (MySQL/MariaDB) atau sqlite_master (SQLite, dipakai tes).
 */
return new class extends Migration
{
    /** nama indeks => kolom */
    private const INDEKS = [
        'activity_log_causer_created_idx' => ['causer_id', 'created_at'],
        'activity_log_logname_created_idx' => ['log_name', 'created_at'],
    ];

    public function up(): void
    {
        $skema = Schema::connection($this->koneksi());
        $tabel = $this->tabel();

        $perluIp = ! $skema->hasColumn($tabel, 'ip_address');
        $perluAgen = ! $skema->hasColumn($tabel, 'user_agent');

        if ($perluIp || $perluAgen) {
            $skema->table($tabel, function (Blueprint $t) use ($perluIp, $perluAgen) {
                if ($perluIp) {
                    $t->string('ip_address', 45)->nullable()->after('properties');
                }
                if ($perluAgen) {
                    $t->string('user_agent', 255)->nullable()->after('ip_address');
                }
            });
        }

        // Satu Schema::table per indeks: bila satu gagal, indeks lain yang sudah jadi tidak ikut dibuat ulang saat run berikutnya.
        foreach (self::INDEKS as $nama => $kolom) {
            if (! $this->indeksAda($nama)) {
                $skema->table($tabel, fn (Blueprint $t) => $t->index($kolom, $nama));
            }
        }
    }

    public function down(): void
    {
        $skema = Schema::connection($this->koneksi());
        $tabel = $this->tabel();

        // Indeks dilepas di panggilan terpisah SEBELUM kolom: di SQLite yang memakai doctrine/dbal (lingkungan dev/tes),
        // DDL sebuah Blueprint disusun dari skema sebelum perintah apa pun dijalankan, sehingga indeks yang dilepas
        // di Blueprint yang sama akan terbentuk lagi saat tabel dibangun ulang untuk membuang kolom.
        foreach (array_keys(self::INDEKS) as $nama) {
            if ($this->indeksAda($nama)) {
                $skema->table($tabel, fn (Blueprint $t) => $t->dropIndex($nama));
            }
        }

        $kolom = array_values(array_filter(
            ['ip_address', 'user_agent'],
            fn (string $nama) => $skema->hasColumn($tabel, $nama),
        ));

        if ($kolom !== []) {
            $skema->table($tabel, fn (Blueprint $t) => $t->dropColumn($kolom));
        }
    }

    private function indeksAda(string $nama): bool
    {
        $koneksi = Schema::connection($this->koneksi())->getConnection();
        $tabel = $koneksi->getTablePrefix().$this->tabel();

        $baris = match ($koneksi->getDriverName()) {
            'mysql', 'mariadb' => $koneksi->selectOne(
                'select 1 as ada from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ? limit 1',
                [$tabel, $nama],
            ),
            'sqlite' => $koneksi->selectOne(
                "select 1 as ada from sqlite_master where type = 'index' and tbl_name = ? and name = ? limit 1",
                [$tabel, $nama],
            ),
            // Driver lain tidak dipakai proyek ini: anggap belum ada (perilaku Laravel biasa, error bila ternyata sudah ada).
            default => null,
        };

        return $baris !== null;
    }

    /** Nama tabel dari config bila ada; cadangan literal bila config belum ada, null, atau kosong. */
    private function tabel(): string
    {
        return config('activitylog.table_name') ?: 'activity_log';
    }

    /** Koneksi dari config bila diisi; null berarti koneksi bawaan. */
    private function koneksi(): ?string
    {
        return config('activitylog.database_connection') ?: null;
    }
};
