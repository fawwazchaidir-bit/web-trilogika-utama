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
        Schema::table('e_sertifs', function (Blueprint $table) {
            // Make columns nullable for Draft status
            $table->string('no_sertifikat')->nullable()->change();
            $table->date('tanggal_terbit')->nullable()->change();
            $table->string('uuid')->nullable()->change();
            
            // Add status column
            $table->string('status')->default('draft')->after('uuid'); // draft, published
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('e_sertifs', function (Blueprint $table) {
            // Revert to not null (CAUTION: Data might be lost or error if nulls exist)
            // Ideally we should handle this carefully, but for dev:
            $table->string('no_sertifikat')->nullable(false)->change();
            $table->date('tanggal_terbit')->nullable(false)->change();
            $table->string('uuid')->nullable(false)->change();
            
            $table->dropColumn('status');
        });
    }
};
