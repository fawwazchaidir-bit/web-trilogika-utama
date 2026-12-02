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
        Schema::table('referral_codes', function (Blueprint $table) {
            // Pemilik kode referral (PesanProgram yang mendapat cashback)
            $table->foreignId('owner_pesan_program_id')
                  ->nullable()
                  ->after('created_by')
                  ->constrained('pesan_programs')
                  ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('referral_codes', function (Blueprint $table) {
            $table->dropForeign(['owner_pesan_program_id']);
            $table->dropColumn('owner_pesan_program_id');
        });
    }
};
