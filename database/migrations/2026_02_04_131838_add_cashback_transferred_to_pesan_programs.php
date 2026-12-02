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
        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->boolean('cashback_transferred')->default(false)->after('cashback_amount');
            $table->timestamp('cashback_transferred_at')->nullable()->after('cashback_transferred');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->dropColumn(['cashback_transferred', 'cashback_transferred_at']);
        });
    }
};
