<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pendaftar manual (peserta yang membayar langsung di kantor/lokasi dan diinput admin dari panel). Aditif, semua
 * kolom nullable sehingga data lama tidak berubah.
 *
 *  - catatan_admin       : catatan bebas admin (mis. "bayar di lokasi Bandung, diterima Sdr. X").
 *  - dibuat_oleh         : admin yang menginput pesanan (FK users, SET NULL bila akunnya dihapus).
 *  - alasan_harga_khusus : wajib terisi bila super-admin menimpa harga (nego); dicatat juga di log aktivitas.
 *  - index payment_type  : dipakai filter sumber (online/manual) dan agregasi dashboard; dilewati bila kolom itu
 *                          sudah punya index (nama apa pun).
 *
 * Metode bayar, nomor kwitansi, bukti bayar, dan tanggal bayar TIDAK disimpan di sini: semuanya ada di baris
 * pembayaran_pesanan (Riwayat Pembayaran), karena pesanan manual yang sudah bayar dicatat lewat PembayaranService.
 *
 * Idempoten: tiap kolom dan index dilewati bila sudah ada (mis. ditambahkan manual lewat phpMyAdmin di cPanel).
 * Tidak memakai ->change() maupun doctrine/dbal (hanya require-dev).
 *
 * Cek di produksi sebelum migrate (opsional):
 *   SHOW INDEX FROM pesan_programs WHERE Column_name = 'payment_type';
 */
return new class extends Migration
{
    private const TABEL = 'pesan_programs';

    private const INDEX = 'pesan_programs_payment_type_index';

    private const FK = 'pesan_programs_dibuat_oleh_foreign';

    public function up(): void
    {
        Schema::table(self::TABEL, function (Blueprint $table) {
            if (! Schema::hasColumn(self::TABEL, 'catatan_admin')) {
                $table->text('catatan_admin')->nullable();
            }

            if (! Schema::hasColumn(self::TABEL, 'alasan_harga_khusus')) {
                $table->string('alasan_harga_khusus', 255)->nullable();
            }

            if (! Schema::hasColumn(self::TABEL, 'dibuat_oleh')) {
                $table->foreignId('dibuat_oleh')->nullable()->constrained('users')->nullOnDelete();
            }
        });

        if (! $this->adaIndexPaymentType()) {
            Schema::table(self::TABEL, function (Blueprint $table) {
                $table->index('payment_type', self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if ($this->adaIndexBernama(self::INDEX)) {
            Schema::table(self::TABEL, function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }

        if (Schema::hasColumn(self::TABEL, 'dibuat_oleh')) {
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && $this->adaFkBernama(self::FK)) {
                Schema::table(self::TABEL, function (Blueprint $table) {
                    $table->dropForeign(self::FK);
                });
            }

            Schema::table(self::TABEL, function (Blueprint $table) {
                $table->dropColumn('dibuat_oleh');
            });
        }

        foreach (['alasan_harga_khusus', 'catatan_admin'] as $kolom) {
            if (Schema::hasColumn(self::TABEL, $kolom)) {
                Schema::table(self::TABEL, function (Blueprint $table) use ($kolom) {
                    $table->dropColumn($kolom);
                });
            }
        }
    }

    /** Kolom payment_type sudah menjadi kolom pertama sebuah index (nama apa pun). */
    private function adaIndexPaymentType(): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            return DB::selectOne(
                "select 1 as ada from pragma_index_list('".self::TABEL."') il join pragma_index_info(il.name) ii where ii.name = 'payment_type' and ii.seqno = 0 limit 1"
            ) !== null;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return DB::selectOne(
                'select 1 as ada from information_schema.statistics where table_schema = database() and table_name = ? and column_name = ? and seq_in_index = 1 limit 1',
                [self::TABEL, 'payment_type']
            ) !== null;
        }

        return false;
    }

    private function adaIndexBernama(string $nama): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            return DB::selectOne("select 1 as ada from sqlite_master where type = 'index' and name = ?", [$nama]) !== null;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return DB::selectOne(
                'select 1 as ada from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ? limit 1',
                [self::TABEL, $nama]
            ) !== null;
        }

        return false;
    }

    private function adaFkBernama(string $nama): bool
    {
        return DB::selectOne(
            'select 1 as ada from information_schema.table_constraints where table_schema = database() and table_name = ? and constraint_name = ? and constraint_type = ? limit 1',
            [self::TABEL, $nama, 'FOREIGN KEY']
        ) !== null;
    }
};
