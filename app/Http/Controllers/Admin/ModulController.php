<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Surat;
use App\Support\FiturModul;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Halaman Setting > Modul & Fitur (khusus super-admin; grup role:super-admin di routes/web.php).
 * Satu kartu per modul di FiturModul::DAFTAR, dengan tombol ON/OFF. Semua penulisan lewat FiturModul::atur().
 */
class ModulController extends Controller
{
    /**
     * Panjang maksimal alasan, dihitung per karakter (multibyte). Form sengaja tanpa atribut maxlength: peramban
     * menghitung dalam satuan UTF-16 (emoji = 2) dan akan memotong lebih awal. Batas ini dijaga skrip dialog (lewat
     * data-maks, dihitung per karakter) dan validasi server di update(); jangan menambahkan maxlength.
     */
    public const ALASAN_MAKS = 200;

    public function index(): View
    {
        $modul = [];

        foreach (FiturModul::DAFTAR as $kunci => $_) {
            $info = FiturModul::info($kunci);

            $modul[] = [
                'kunci' => $kunci,
                'label' => FiturModul::label($kunci),
                'deskripsi' => FiturModul::deskripsi($kunci),
                'aktif' => $info['aktif'],
                'diubah_at_teks' => $info['diubah_at_teks'],
                // Akun pelaku bisa sudah dihapus: tampilkan sebagai "super-admin".
                'diubah_oleh' => $info['diubah_oleh'] ?? 'super-admin',
                'dampak' => $this->dampak($kunci),
            ];
        }

        return view('admin.modul.index', ['modul' => $modul, 'alasanMaks' => self::ALASAN_MAKS]);
    }

    public function update(Request $request, string $modul): RedirectResponse
    {
        // Segmen URL belum tentu modul yang ada: saring dulu, jangan sampai menjadi exception 500 atau kunci cache.
        abort_unless(FiturModul::dikenal($modul), 404);

        $data = $request->validate([
            'aktif' => ['required', 'boolean'],
            // Wajib hanya saat mematikan. max memakai mb_strlen: emoji dan huruf beraksen dihitung per karakter.
            'alasan' => [Rule::requiredIf(fn () => ! $request->boolean('aktif')), 'nullable', 'string', 'max:'.self::ALASAN_MAKS],
        ], [
            'aktif.required' => 'Pilihan nyalakan atau matikan wajib dikirim.',
            'aktif.boolean' => 'Pilihan nyalakan atau matikan tidak valid.',
            'alasan.required' => 'Alasan wajib diisi saat mematikan fitur.',
            'alasan.string' => 'Alasan harus berupa teks.',
            'alasan.max' => 'Alasan maksimal '.self::ALASAN_MAKS.' karakter.',
        ]);

        $aktif = $request->boolean('aktif');
        $label = FiturModul::label($modul);

        $berubah = FiturModul::atur($modul, $aktif, $request->user(), $data['alasan'] ?? null);

        if (! $berubah) {
            return redirect()->route('admin.modul.index')
                ->with('warning', 'Fitur '.$label.' sudah '.($aktif ? 'aktif' : 'nonaktif').'. Tidak ada yang diubah.');
        }

        return redirect()->route('admin.modul.index')
            ->with('success', 'Fitur '.$label.($aktif ? ' diaktifkan kembali.' : ' dinonaktifkan. Data tidak dihapus dan bisa dinyalakan lagi kapan saja.'));
    }

    /**
     * Angka dampak mematikan modul, dihitung di server untuk teks dialog konfirmasi (dirender sebagai teks ter-escape,
     * bukan HTML mentah). Untuk surat: jumlah draft yang belum terbit. Surat tidak memakai soft delete, jadi kolom
     * status saja yang menentukan.
     *
     * @return array<string, int>
     */
    private function dampak(string $modul): array
    {
        return match ($modul) {
            FiturModul::SURAT => ['jumlah_draft' => Surat::query()->draft()->count()],
            default => [],
        };
    }
}
