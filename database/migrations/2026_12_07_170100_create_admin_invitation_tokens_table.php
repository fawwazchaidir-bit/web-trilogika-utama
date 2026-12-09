<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token undangan disimpan di tabel terpisah dari password_reset_tokens supaya:
 *  - undangan dan reset password tidak saling menimpa token satu sama lain;
 *  - parameter ?invite=1 yang dipalsukan tidak bisa memperpanjang umur token reset (60 menit)
 *    menjadi umur token undangan (24 jam).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_invitation_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_invitation_tokens');
    }
};
