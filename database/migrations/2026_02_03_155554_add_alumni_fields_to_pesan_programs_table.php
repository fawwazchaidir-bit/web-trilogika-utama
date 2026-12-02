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
            $table->boolean('is_alumni')->default(false)->after('status');
            $table->foreignId('alumni_user_id')->nullable()->after('is_alumni')->constrained('users')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pesan_programs', function (Blueprint $table) {
            $table->dropForeign(['alumni_user_id']);
            $table->dropColumn(['is_alumni', 'alumni_user_id']);
        });
    }
};
