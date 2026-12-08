<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * T2: program lama yang tersimpan tanpa link (NULL atau kosong) membuat halaman publik /program/{slug}
 * error 500 saat punya jadwal terbuka (route('mendaftar.program', null)). Link diisi dari slug.
 *
 * Kolom link UNIK (termasuk baris soft-delete), jadi bila slug sudah dipakai sebagai link program lain
 * ditambah akhiran -2, -3, dst. Program aktif diproses lebih dulu agar mendapat link tanpa akhiran.
 * Idempoten: hanya menyentuh baris yang link-nya masih kosong. Memakai query builder (tanpa event model)
 * dan hanya fungsi SQL yang ada di MySQL maupun SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('programs') || ! Schema::hasColumn('programs', 'link')) {
            return;
        }

        $punyaSoftDelete = Schema::hasColumn('programs', 'deleted_at');

        $query = DB::table('programs')
            ->where(fn ($q) => $q->whereNull('link')->orWhereRaw("TRIM(link) = ''"))
            ->select(['id', 'title', 'slug']);

        if ($punyaSoftDelete) {
            // Program aktif lebih dulu (deleted_at NULL = 0), baru yang sudah dihapus.
            $query->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END');
        }

        $query->orderBy('id');

        foreach ($query->get() as $program) {
            DB::table('programs')
                ->where('id', $program->id)
                ->update(['link' => $this->linkUnik($program)]);
        }
    }

    /**
     * Link yang diisi tidak dikembalikan: setelah migrasi tidak ada cara membedakan link yang
     * diisi di sini dengan link yang memang diisi admin.
     */
    public function down(): void
    {
        //
    }

    private function linkUnik(object $program): string
    {
        $dasar = trim((string) $program->slug);

        if ($dasar === '') {
            $dasar = Str::slug((string) $program->title);
        }

        if ($dasar === '') {
            $dasar = 'program-'.$program->id;
        }

        $dasar = mb_substr($dasar, 0, 240);
        $calon = $dasar;
        $urut = 2;

        while (DB::table('programs')->where('id', '!=', $program->id)->where('link', $calon)->exists()) {
            $calon = $dasar.'-'.$urut++;
        }

        return $calon;
    }
};
