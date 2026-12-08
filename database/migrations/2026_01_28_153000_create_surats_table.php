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
        Schema::create('surats', function (Blueprint $table) {
            $table->id();
            $table->string('nomor_surat')->nullable()->unique();
            $table->enum('tipe', ['internal', 'external'])->default('external');
            $table->string('perihal');
            $table->date('tanggal_surat');
            $table->string('tujuan_nama');
            $table->string('tujuan_perusahaan')->nullable();
            $table->string('tujuan_tempat')->nullable()->default('Di Tempat');
            $table->string('salam_pembuka')->default('Salam Sejahtera,');
            $table->text('isi_surat');
            $table->string('lampiran')->nullable();
            $table->string('penandatangan_nama');
            $table->string('penandatangan_jabatan');
            $table->string('uuid')->nullable()->unique();
            $table->string('qr_code_path')->nullable();
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('surats');
    }
};
