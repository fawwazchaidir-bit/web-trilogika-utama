<?php

namespace App\Support;

/**
 * Urutan bawaan daftar Surat.
 *
 * Draft surat yang menunggu publish super-admin tampil PALING ATAS, yang terbaru dibuat di atas, lalu surat terbit
 * menurut nomornya. Tanpa aturan ini, urutan "No. Surat menurun" menaruh draft di halaman paling belakang: draft belum
 * punya nomor (NULL, nomor baru dibuat saat dipublish) dan NULL dianggap nilai terkecil, sehingga pada urutan menurun
 * ia jatuh paling akhir. Pola yang sama dengan daftar sertifikat (App\Support\UrutanDaftarSertifikat).
 *
 * Dipakai untuk (1) urutan kolom "No. Surat" dari DataTables dan (2) permintaan tanpa parameter urutan.
 * Tie-break id menjaga urutan antar-halaman tetap pasti; pada urutan majemuk (shift-klik) urutan sekunder pilihan
 * admin tidak berlaku di antara draft yang sama-sama tanpa nomor.
 */
class UrutanDaftarSurat
{
    /**
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     * @param  string  $tabel  nama tabel tetap dari kode pemanggil (bukan masukan pengguna)
     * @param  string  $arah  arah urutan kolom nomor: 'asc' atau 'desc' (nilai lain dianggap 'desc')
     */
    public static function terapkan($query, string $tabel, string $arah = 'desc'): void
    {
        $arah = strtolower($arah) === 'asc' ? 'asc' : 'desc';

        $query->orderByRaw("CASE WHEN {$tabel}.status = 'draft' THEN 0 ELSE 1 END")
            ->orderBy("{$tabel}.nomor_surat", $arah)
            ->orderByDesc("{$tabel}.id");
    }
}
