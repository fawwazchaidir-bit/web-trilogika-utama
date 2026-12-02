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
        Schema::create('sertifikat_kompetensis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('peserta_id')->constrained('pesertas')->onDelete('cascade');
            $table->foreignId('program_id')->constrained('programs')->onDelete('cascade');
            $table->foreignId('schema_id')->constrained('schemas')->onDelete('cascade');
            $table->string('no_sertifikat')->nullable()->unique();
            $table->date('tanggal_terbit')->nullable();
            $table->string('uuid')->nullable()->unique();
            $table->string('status')->default('draft'); // draft, published
            $table->string('qr_code_path')->nullable();
            $table->string('predikat')->nullable();
            $table->string('predikat_en')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sertifikat_kompetensis');
    }
};
