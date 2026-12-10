<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kode skema peserta dari aplikasi LSP (sama dengan schemas.nomor). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesertas', function (Blueprint $table) {
            $table->string('kode_skema')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('pesertas', function (Blueprint $table) {
            $table->dropIndex(['kode_skema']);
            $table->dropColumn('kode_skema');
        });
    }
};
