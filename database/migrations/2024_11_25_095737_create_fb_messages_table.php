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
        Schema::create('fb_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fbads_id');
            $table->string('name');
            $table->string('no_tlp');
            $table->text('instansi');
            $table->string('status')->default('uncheck');
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fb_messages');
    }
};
