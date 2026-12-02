<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * Add meta_pixel_id column to programs table for campaign-specific pixel tracking.
     * This column is nullable because not all programs will be advertised.
     */
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->string('meta_pixel_id', 50)->nullable()->after('meta_keywords');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->dropColumn('meta_pixel_id');
        });
    }
};
