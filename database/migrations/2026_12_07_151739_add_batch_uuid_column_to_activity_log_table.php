<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom `batch_uuid` pada log aktivitas (skema sama dengan migrasi bawaan spatie/laravel-activitylog 4.x).
 *
 * Mandiri dan aman diulang, alasannya sama dengan migrasi create_activity_log_table: dijalankan sebelum
 * config/paket ada, dan DDL MySQL tidak transaksional.
 */
return new class extends Migration
{
    public function up(): void
    {
        $skema = Schema::connection($this->koneksi());
        $tabel = $this->tabel();

        if ($skema->hasColumn($tabel, 'batch_uuid')) {
            return;
        }

        $skema->table($tabel, function (Blueprint $table) {
            $table->uuid('batch_uuid')->nullable()->after('properties');
        });
    }

    public function down(): void
    {
        $skema = Schema::connection($this->koneksi());
        $tabel = $this->tabel();

        if (! $skema->hasColumn($tabel, 'batch_uuid')) {
            return;
        }

        $skema->table($tabel, function (Blueprint $table) {
            $table->dropColumn('batch_uuid');
        });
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
