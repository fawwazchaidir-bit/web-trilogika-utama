<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use phpDocumentor\Reflection\Types\Nullable;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pesan_programs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('id_program');
            $table->string('nama');
            $table->string('email');
            $table->string('no_hp');
            $table->string('tempat_lahir');
            $table->date('tgl_lahir');
            $table->string('jenis_kelamin');
            $table->string('alamat_ktp');
            $table->string('alamat_domisili');
            $table->string('pendidikan');
            $table->string('instansi')->nullable();
            $table->string('profesi')->nullable();
            $table->string('nama_sekolah')->nullable();
            $table->decimal('harga', 14, 2)->nullable();
            $table->string('status')->default('pending');
            $table->string('snap_token')->nullable();
            $table->string('order_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pesan_programs');
    }
};
