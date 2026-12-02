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
        Schema::create('programs', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('content');
            $table->string('image')->nullable();
            $table->string('slug')->unique()->nullable();
            $table->string('status')->default('active');
            $table->decimal('harga', 14, 2)->nullable();
            $table->decimal('harga_dp',14,2)->default(500000);
            $table->string('link')->unique()->nullable();
            $table->string('rundown')->nullable();
            // new =====================================================
            // Replace legacy string category with relation to categories table
            $table->unsignedBigInteger('category_id')->nullable();
            $table->decimal('harga_diskon',14,2)->nullable();
            $table->json('kurikulum')->nullable(); //menggantikan rundown
            $table->enum('setifikasi',['pelatihan','bnsp'])->default('pelatihan');
            // SEO / meta fields for MVC layer
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->text('meta_keywords')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('programs');
    }
};
