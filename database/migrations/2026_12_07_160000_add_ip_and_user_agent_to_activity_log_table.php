<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log aktivitas: siapa melakukan apa, kapan, DARI MANA. Tambah IP dan user agent (additive, aman di-rollback)
 * serta indeks untuk filter halaman log (pelaku + waktu, jenis log + waktu).
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('activitylog.table_name');

        Schema::connection(config('activitylog.database_connection'))->table($table, function (Blueprint $t) {
            $t->string('ip_address', 45)->nullable()->after('properties');
            $t->string('user_agent', 255)->nullable()->after('ip_address');

            $t->index(['causer_id', 'created_at'], 'activity_log_causer_created_idx');
            $t->index(['log_name', 'created_at'], 'activity_log_logname_created_idx');
        });
    }

    public function down(): void
    {
        $table = config('activitylog.table_name');

        Schema::connection(config('activitylog.database_connection'))->table($table, function (Blueprint $t) {
            $t->dropIndex('activity_log_causer_created_idx');
            $t->dropIndex('activity_log_logname_created_idx');
            $t->dropColumn(['ip_address', 'user_agent']);
        });
    }
};
