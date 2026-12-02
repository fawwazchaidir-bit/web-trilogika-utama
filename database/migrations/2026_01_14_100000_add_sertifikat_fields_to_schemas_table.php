<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('schemas', function (Blueprint $table) {
            if (!Schema::hasColumn('schemas', 'kode_sertifikat')) {
                $table->string('kode_sertifikat')->nullable()->after('status');
            }
            if (!Schema::hasColumn('schemas', 'nomor_sertifikat_start')) {
                $table->integer('nomor_sertifikat_start')->default(1)->after('kode_sertifikat');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('schemas', function (Blueprint $table) {
            $table->dropColumn(['kode_sertifikat', 'nomor_sertifikat_start']);
        });
    }
};
