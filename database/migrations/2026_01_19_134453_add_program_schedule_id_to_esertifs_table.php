<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('e_sertifs', function (Blueprint $table) {
            $table->foreignId('program_schedule_id')->nullable()->constrained('program_schedules')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('e_sertifs', function (Blueprint $table) {
            $table->dropForeign(['program_schedule_id']);
            $table->dropColumn('program_schedule_id');
        });
    }
};
