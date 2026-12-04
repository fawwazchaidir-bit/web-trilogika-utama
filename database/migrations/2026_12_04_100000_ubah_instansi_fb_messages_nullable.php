<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * fb_messages.instansi dulu NOT NULL tanpa default: insert dari jalur mana pun yang tidak mengisinya
 * (atau mengirim kosong, yang oleh middleware dijadikan null) gagal. Instansi bersifat opsional.
 *
 * Di MySQL/MariaDB dipakai ALTER langsung, bukan Schema::change(): change() butuh doctrine/dbal
 * (Laravel 10), padahal paket itu hanya ada di require-dev dan produksi memakai `composer install --no-dev`.
 * Driver lain (SQLite untuk test) memakai Schema::change() dengan dbal dari dev.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->ubah(nullable: true);
    }

    public function down(): void
    {
        // Kembali ke NOT NULL: baris yang kosong diisi string kosong lebih dulu.
        DB::table('fb_messages')->whereNull('instansi')->update(['instansi' => '']);

        $this->ubah(nullable: false);
    }

    private function ubah(bool $nullable): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `fb_messages` MODIFY `instansi` TEXT '.($nullable ? 'NULL' : 'NOT NULL'));

            return;
        }

        Schema::table('fb_messages', function (Blueprint $table) use ($nullable) {
            $table->text('instansi')->nullable($nullable)->change();
        });
    }
};
