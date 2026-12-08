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
        Schema::create('referral_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique(); // Kode unik, e.g. "DISKON20"
            $table->string('name'); // Nama deskriptif, e.g. "Promo Akhir Tahun"
            $table->enum('type', ['discount', 'cashback']); // discount = potongan langsung, cashback = uang kembali setelah bayar
            $table->decimal('value', 12, 2); // Nilai diskon/cashback
            $table->boolean('is_percentage')->default(false); // True = persen, False = nominal
            $table->boolean('is_active')->default(true); // Status aktif
            $table->unsignedInteger('used_count')->default(0); // Jumlah penggunaan
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete(); // Admin yang membuat
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('referral_codes');
    }
};
