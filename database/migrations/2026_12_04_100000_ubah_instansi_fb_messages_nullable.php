<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * fb_messages.instansi dulu NOT NULL tanpa default: insert dari jalur mana pun yang tidak mengisinya
 * (atau mengirim kosong, yang oleh middleware dijadikan null) gagal. Instansi bersifat opsional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fb_messages', function (Blueprint $table) {
            $table->text('instansi')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Kembali ke NOT NULL: baris yang kosong diisi string kosong lebih dulu.
        DB::table('fb_messages')->whereNull('instansi')->update(['instansi' => '']);

        Schema::table('fb_messages', function (Blueprint $table) {
            $table->text('instansi')->nullable(false)->change();
        });
    }
};
