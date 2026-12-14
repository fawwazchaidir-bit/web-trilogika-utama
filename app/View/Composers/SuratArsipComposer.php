<?php

namespace App\View\Composers;

use App\Http\Middleware\EnsureFiturAktif;
use App\Support\FiturModul;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Menyediakan $modeArsip ke view surat (daftar, detail, kolom aksi DataTables) dan, khusus banner arsip, $infoArsip.
 *
 * $modeArsip true bila middleware fitur:surat,arsip menandai request sebagai arsip baca-saja (fitur Surat nonaktif dan
 * pemintanya super-admin): view menyembunyikan tombol Tambah/Edit/Hapus/Publish dan menampilkan banner. Dibaca dari
 * atribut request, tanpa kueri. $infoArsip (FiturModul::info) hanya dihitung untuk banner dan hanya pada mode arsip,
 * jadi kolom aksi yang dirender per baris DataTables tidak ikut membaca database.
 */
class SuratArsipComposer
{
    public const VIEW_BANNER = 'surat.partials.banner-arsip';

    public function __construct(private Request $request) {}

    public function compose(View $view): void
    {
        $arsip = (bool) $this->request->attributes->get(EnsureFiturAktif::ATRIBUT_MODE_ARSIP, false);

        $view->with('modeArsip', $arsip);

        if ($arsip && $view->name() === self::VIEW_BANNER) {
            $view->with('infoArsip', $this->infoArsip());
        }
    }

    /**
     * Tanggal dan nama pelaku untuk banner. Pelaku bisa null (akun sudah dihapus): tampil sebagai "super-admin".
     * Gagal membaca tidak boleh merusak halaman arsip: banner tampil tanpa keterangan "sejak ... oleh ...".
     *
     * @return array{tanggal: ?string, pelaku: string}
     */
    private function infoArsip(): array
    {
        try {
            $info = FiturModul::info(FiturModul::SURAT);
        } catch (Throwable) {
            return ['tanggal' => null, 'pelaku' => 'super-admin'];
        }

        return ['tanggal' => $info['diubah_at_teks'], 'pelaku' => $info['diubah_oleh'] ?? 'super-admin'];
    }
}
