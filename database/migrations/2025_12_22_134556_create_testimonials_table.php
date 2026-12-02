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
        Schema::create('testimonials', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('position')->nullable(); // Manager Operasional ABC, dll
            $table->string('company')->nullable();  // Bank Dunia, dll
            $table->string('photo')->nullable();    // foto alumni
            $table->string('youtube_url')->nullable();
            $table->tinyInteger('rating')->default(5);
            $table->text('testimonial');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('testimonials');
    }
};
