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
        // Create promo_codes table (only if not exists)
        if (!Schema::hasTable('promo_codes')) {
            Schema::create('promo_codes', function (Blueprint $table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
                $table->decimal('value', 12, 2);
                $table->boolean('is_percentage')->default(false);
                $table->boolean('is_active')->default(true);
                $table->dateTime('expired_at')->nullable();
                $table->unsignedInteger('max_usage')->nullable();
                $table->unsignedInteger('used_count')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        // Create pivot table for promo_code - program relationship (only if not exists)
        if (!Schema::hasTable('promo_code_program')) {
            Schema::create('promo_code_program', function (Blueprint $table) {
                $table->foreignId('promo_code_id')->constrained()->onDelete('cascade');
                $table->foreignId('program_id')->constrained()->onDelete('cascade');
                $table->primary(['promo_code_id', 'program_id']);
            });
        }

        // Add promo_code_id and discount_amount to pesan_programs (only if not exists)
        Schema::table('pesan_programs', function (Blueprint $table) {
            if (!Schema::hasColumn('pesan_programs', 'promo_code_id')) {
                $table->foreignId('promo_code_id')->nullable()->after('referral_code_id')->constrained('promo_codes')->nullOnDelete();
            }
            if (!Schema::hasColumn('pesan_programs', 'discount_amount')) {
                $table->decimal('discount_amount', 12, 2)->nullable()->after('promo_code_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->dropForeign(['promo_code_id']);
            $table->dropColumn(['promo_code_id', 'discount_amount']);
        });

        Schema::dropIfExists('promo_code_program');
        Schema::dropIfExists('promo_codes');
    }
};
