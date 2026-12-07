<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Field SEO yang bisa diisi tim lewat form admin (tanpa developer):
 * meta title/description untuk artikel, portofolio, dan kategori, plus teks alt gambar
 * (program, artikel, portofolio). Kosong = otomatis dari judul + ringkasan isi.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['articles', 'portofolios', 'categories'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->string('meta_title', 160)->nullable();
                $t->string('meta_description', 320)->nullable();
                if ($table !== 'categories') {
                    $t->string('image_alt', 255)->nullable();
                }
            });
        }

        Schema::table('programs', function (Blueprint $t) {
            $t->string('image_alt', 255)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['articles', 'portofolios'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn(['meta_title', 'meta_description', 'image_alt']);
            });
        }

        Schema::table('categories', function (Blueprint $t) {
            $t->dropColumn(['meta_title', 'meta_description']);
        });

        Schema::table('programs', function (Blueprint $t) {
            $t->dropColumn('image_alt');
        });
    }
};
