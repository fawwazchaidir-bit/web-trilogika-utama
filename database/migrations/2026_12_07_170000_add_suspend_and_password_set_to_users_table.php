<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menonaktifkan akun (suspend) tanpa menghapus datanya, dan menandai kapan password
 * terakhir ditetapkan oleh pemiliknya sendiri.
 *
 * - suspended_at / suspended_by : akun ter-suspend tidak bisa login dan sesinya diputus.
 * - password_set_at             : NULL = akun diundang tetapi belum mengaktifkan (belum memasang
 *                                 password sendiri). Akun lama yang sudah punya password diisi
 *                                 dari updated_at/created_at supaya tidak tampil "belum aktivasi".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_set_at')->nullable()->after('password');
            $table->timestamp('suspended_at')->nullable()->after('remember_token');
            $table->foreignId('suspended_by')->nullable()->after('suspended_at')
                ->constrained('users')->nullOnDelete();

            $table->index('suspended_at', 'users_suspended_at_index');
        });

        // Backfill: akun yang sudah punya password dianggap sudah aktif.
        DB::table('users')
            ->whereNotNull('password')
            ->where('password', '!=', '')
            ->update(['password_set_at' => DB::raw('COALESCE(updated_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['suspended_by']);
            $table->dropIndex('users_suspended_at_index');
            $table->dropColumn(['password_set_at', 'suspended_at', 'suspended_by']);
        });
    }
};
