<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel log aktivitas (skema sama dengan migrasi bawaan spatie/laravel-activitylog 4.x).
 *
 * Berkas ini sengaja MANDIRI. Checklist deploy menjalankan `migrate` sebelum kode, paket, dan
 * config/activitylog.php ada di server, dan saat itu config('activitylog.table_name') bernilai null:
 * Schema::create(null, ...) gagal di MySQL (error 1103 "Incorrect table name ''"), padahal di SQLite/tes
 * tidak terlihat karena config selalu ada. Karena itu nama tabel punya cadangan literal 'activity_log'
 * dan tidak ada referensi ke kelas paket atau kelas aplikasi.
 *
 * Aman diulang: DDL MySQL tidak transaksional, jadi bila migrasi berhenti di tengah, `migrate` berikutnya
 * tidak boleh error karena tabel/kolom/indeks sudah terlanjur terbentuk. Di MySQL, CREATE TABLE dan tiap
 * ADD INDEX adalah statement terpisah, sehingga tabel bisa ada tanpa indeksnya. Karena itu indeks tidak
 * dibuat bersama tabel, melainkan satu per satu dan hanya bila belum ada (dibaca dari information_schema atau
 * sqlite_master; doctrine/dbal hanya ada di require-dev sehingga tidak dipakai).
 */
return new class extends Migration
{
    /** nama indeks (tanpa awalan tabel) => kolom. Nama indeks log_name mengikuti konvensi Laravel: {tabel}_log_name_index. */
    private const INDEKS = [
        'subject' => ['subject_type', 'subject_id'],
        'causer' => ['causer_type', 'causer_id'],
        '{tabel}_log_name_index' => ['log_name'],
    ];

    public function up(): void
    {
        $skema = Schema::connection($this->koneksi());
        $tabel = $this->tabel();

        // CREATE TABLE atomik di MySQL (tabel ada utuh atau tidak sama sekali), cukup dilewati bila sudah ada.
        if (! $skema->hasTable($tabel)) {
            $skema->create($tabel, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('log_name')->nullable();
                $table->text('description');
                // Sama dengan nullableMorphs() bawaan paket, tetapi indeksnya dibuat terpisah di bawah.
                $table->string('subject_type')->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('causer_type')->nullable();
                $table->unsignedBigInteger('causer_id')->nullable();
                $table->json('properties')->nullable();
                $table->timestamps();
            });
        }

        foreach ($this->indeks() as $nama => $kolom) {
            if (! $this->indeksAda($nama)) {
                $skema->table($tabel, fn (Blueprint $table) => $table->index($kolom, $nama));
            }
        }
    }

    public function down(): void
    {
        Schema::connection($this->koneksi())->dropIfExists($this->tabel());
    }

    /** @return array<string, list<string>> nama indeks sebenarnya => kolom */
    private function indeks(): array
    {
        $awalan = Schema::connection($this->koneksi())->getConnection()->getTablePrefix();
        $hasil = [];

        foreach (self::INDEKS as $nama => $kolom) {
            $hasil[str_replace('{tabel}', $awalan.$this->tabel(), $nama)] = $kolom;
        }

        return $hasil;
    }

    private function indeksAda(string $nama): bool
    {
        $koneksi = Schema::connection($this->koneksi())->getConnection();
        $tabel = $koneksi->getTablePrefix().$this->tabel();

        $baris = match ($koneksi->getDriverName()) {
            'mysql', 'mariadb' => $koneksi->selectOne(
                'select 1 as ada from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ? limit 1',
                [$tabel, $nama],
            ),
            'sqlite' => $koneksi->selectOne(
                "select 1 as ada from sqlite_master where type = 'index' and tbl_name = ? and name = ? limit 1",
                [$tabel, $nama],
            ),
            // Driver lain tidak dipakai proyek ini: anggap belum ada (perilaku Laravel biasa, error bila ternyata sudah ada).
            default => null,
        };

        return $baris !== null;
    }

    /** Nama tabel dari config bila ada; cadangan literal bila config belum ada, null, atau kosong. */
    private function tabel(): string
    {
        return config('activitylog.table_name') ?: 'activity_log';
    }

    /** Koneksi dari config bila diisi; null berarti koneksi bawaan. */
    private function koneksi(): ?string
    {
        return config('activitylog.database_connection') ?: null;
    }
};
