<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat slug lama -> konten yang sama. Saat slug program/artikel/portofolio/kategori
 * berubah, slug lamanya dicatat otomatis (trait TracksSlugHistory) sehingga URL lama
 * dialihkan 301 ke URL baru dan peringkat/tautan tidak hilang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slug_redirects', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);
            $table->string('old_slug', 191);
            $table->unsignedBigInteger('model_id');
            $table->timestamps();

            $table->unique(['type', 'old_slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slug_redirects');
    }
};
