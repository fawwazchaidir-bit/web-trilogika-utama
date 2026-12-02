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
        Schema::create('schemas', function (Blueprint $table) {
            $table->id();
            $table->string('jenis');
            $table->string('nomor');
            $table->string('judul');
            $table->string('deskripsi')->nullable();
            $table->enum('status',['active','inactive'])->default('active');
            $table->timestamps();

            // $table->id();
            // $table->string('code')->nullable();
            // $table->string('title');
            // $table->string('subtitle')->nullable();
            // $table->text('description')->nullable();
            // $table->string('reference')->nullable(); // contoh: SKKNI No 333
            // $table->integer('total_hours')->nullable();
            // $table->enum('status',['active','inactive'])->default('active');
            // $table->timestamps();


        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schemas');
    }
};
