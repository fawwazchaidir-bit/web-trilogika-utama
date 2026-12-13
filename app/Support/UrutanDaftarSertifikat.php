<?php

namespace App\Support;

/**
 * Urutan bawaan daftar sertifikat (e-sertifikat dan sertifikat kompetensi).
 *
 * Draft pengajuan yang menunggu ACC super-admin tampil PALING ATAS, yang terbaru diajukan di atas,
 * lalu sertifikat terbit menurut nomornya. Tanpa aturan ini, urutan "No. Sertifikat menurun" menaruh
 * draft di halaman paling belakang: draft belum punya nomor (NULL, nomor baru dibuat saat diterbitkan)
 * dan NULL dianggap nilai terkecil, sehingga pada urutan menurun ia jatuh paling akhir.
 *
 * Dipakai untuk (1) urutan kolom "No. Sertifikat" dari DataTables dan (2) permintaan tanpa parameter urutan.
 *
 * Catatan: tie-break id menutup urutan sebelum klausa berikutnya, jadi pada urutan majemuk (shift-klik) urutan
 * sekunder pilihan admin tidak berlaku di antara draft (sama-sama tanpa nomor). Dibiarkan: tanpa tie-break
 * urutan antar-halaman untuk nomor kosong tidak pasti.
 */
class UrutanDaftarSertifikat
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
            ->orderBy("{$tabel}.no_sertifikat", $arah)
            // Antar-draft (nomor sama-sama NULL) dan nomor kembar: yang terbaru di atas, urutan pasti antar halaman.
            ->orderByDesc("{$tabel}.id");
    }
}
