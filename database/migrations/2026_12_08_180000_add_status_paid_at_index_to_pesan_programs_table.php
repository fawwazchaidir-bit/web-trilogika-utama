<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Index (status, paid_at) untuk query omzet dashboard (lihat App\Support\DashboardMetrics):
 * pesanan lunas dikelompokkan/disaring berdasarkan paid_at. Sebelumnya hanya ada
 * (status, created_at) dan order_id (2026_12_02_100000), jadi paid_at belum punya index.
 *
 * Idempoten: dilewati bila index bernama sama sudah ada (mis. dibuat manual di cPanel).
 * Tidak memakai ->change() maupun doctrine/dbal (hanya require-dev).
 *
 * Cek di produksi sebelum migrate (opsional, hasil kosong = aman dijalankan):
 *   SHOW INDEX FROM pesan_programs WHERE Key_name = 'pesan_programs_status_paid_at_index';
 */
return new class extends Migration
{
    private const INDEX = 'pesan_programs_status_paid_at_index';

    public function up(): void
    {
        if ($this->indexAda()) {
            return;
        }

        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->index(['status', 'paid_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! $this->indexAda()) {
            return;
        }

        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }

    private function indexAda(): bool
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            return DB::selectOne(
                "select 1 as ada from sqlite_master where type = 'index' and name = ?",
                [self::INDEX]
            ) !== null;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return DB::selectOne(
                'select 1 as ada from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ? limit 1',
                ['pesan_programs', self::INDEX]
            ) !== null;
        }

        return false;
    }
};
