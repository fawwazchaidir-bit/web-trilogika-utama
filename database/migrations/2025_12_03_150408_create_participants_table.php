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
        Schema::create('participants', function (Blueprint $table) {
            $table->id();
            // $table->string('name');
            // $table->string('nik')->nullable();
            // $table->string('place_of_birth')->nullable();
            // $table->date('date_of_birth')->nullable();
            // $table->enum('gender', ['L','P'])->nullable();
            // $table->string('email')->nullable();
            // $table->string('phone')->nullable();
            // $table->text('address')->nullable();
            // $table->string('photo_path')->nullable();
            // $table->string('signature_path')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('participants');
    }
};
