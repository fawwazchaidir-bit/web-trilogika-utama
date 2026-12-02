<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('e_sertifs', function (Blueprint $table) {
            $table->string('predikat')->nullable()->after('qr_code_path');
            $table->string('predikat_en')->nullable()->after('predikat');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('e_sertifs', function (Blueprint $table) {
            $table->dropColumn(['predikat', 'predikat_en']);
        });
    }
};
