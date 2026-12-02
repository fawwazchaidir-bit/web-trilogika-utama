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
        Schema::create('certificates', function (Blueprint $table) {
            $table->id();

            // $table->string('certificate_number')->unique();

            // $table->foreignId('participant_id')->constrained()->cascadeOnDelete();
            // $table->foreignId('schema_id')->constrained()->cascadeOnDelete();

            // $table->string('result')->default('KOMPETEN');
            // $table->date('issue_date');
            // $table->string('city')->nullable()->default('Yogyakarta');

            // $table->string('qr_code_path')->nullable();
            // $table->string('signed_by')->nullable();      // nama direktur
            // $table->string('signer_title')->nullable();  // jabatan
            // $table->string('signer_signature_path')->nullable();

            // $table->string('batch')->nullable();
            // $table->text('notes')->nullable();
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('certificates');
    }
};
