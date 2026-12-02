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
        Schema::create('certificate_unit', function (Blueprint $table) {
            $table->id();

            // $table->foreignId('certificate_id')->constrained()->cascadeOnDelete();
            // $table->foreignId('unit_id')->constrained()->cascadeOnDelete();

            // $table->integer('order_number')->default(0);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('certificate_unit');
    }
};
