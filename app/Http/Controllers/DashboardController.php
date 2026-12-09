<?php

// namespace App\Http\Controllers;

// use App\Models\DataSertifikasi;
// use Illuminate\Http\Request;
namespace App\Http\Controllers;

use App\Models\DataSertifikasi;
use App\Models\ESertif;
use App\Support\DashboardMetrics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{

    public function index(Request $request)
    {
        // $data = DataSertifikasi::where('user_id', auth()->user()->id)->first();
        // if ($data->status ?? '' == 'diterima') {
        //     session()->flash('check', 'Anda sudah diterima oleh admin');
        // }

        // return view('dashboard2');

        $data = DataSertifikasi::where('user_id', auth()->user()->id)->first();
        if (($data->status ?? '') === 'diterima') {
            session()->flash('check', 'Anda sudah diterima oleh admin');
        }

        // Check if user is admin
        if (auth()->user()->hasRole('admin') || auth()->user()->hasRole('super-admin')) {
            return $this->adminDashboard($request);
        }

        // Check if user is alumni
        if (auth()->user()->hasRole('alumni')) {
            // Pertahankan flash message (mis. info akun Google) melewati redirect ini.
            session()->reflash();

            return redirect()->route('alumni.dashboard');
        }

        return view('dashboard3');
        
    }

    /**
     * Dashboard admin/super-admin. Semua definisi angka ada di App\Support\DashboardMetrics;
     * angka berat di-cache 5 menit per periode dan per peran. Omzet hanya dihitung dan
     * dikirim ke view untuk super-admin.
     */
    private function adminDashboard(Request $request)
    {
        $superAdmin = auth()->user()->hasRole('super-admin');
        $periode = DashboardMetrics::periodeValid($request->query('periode'));
        $rentang = DashboardMetrics::rentang($periode);
        $metrik = DashboardMetrics::ringkasan($periode, $superAdmin);

        // Daftar pendaftar yang perlu ditindaklanjuti (menunggu bayar aktif + DP lunas)
        $pendaftaranNeedAction = DashboardMetrics::perluFollowUp()
            ->with(['program', 'schedule'])
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get()
            ->each(function ($pesanan) {
                [$label, $kelas] = DashboardMetrics::labelStatus($pesanan);
                $pesanan->setAttribute('label_status', $label);
                $pesanan->setAttribute('kelas_status', $kelas);
            });

        $programsThisWeek = DashboardMetrics::jadwalMingguIni();

        $latestDraftSertif = ESertif::with(['peserta', 'program'])
            ->where('status', 'draft')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        return view('dashboard3', [
            'superAdmin' => $superAdmin,
            'periode' => $periode,
            'rentang' => $rentang,
            'periodeOpsi' => DashboardMetrics::PERIODE,
            'jamAktif' => DashboardMetrics::jamAktif(),
            'metrik' => $metrik,
            'pendaftaranNeedAction' => $pendaftaranNeedAction,
            'programsThisWeek' => $programsThisWeek,
            'latestDraftSertif' => $latestDraftSertif,
            'chartDates' => $metrik['grafik']['labels'],
            'chartMasuk' => $metrik['grafik']['masuk'],
            'chartLunas' => $metrik['grafik']['lunas'],
            // Omzet per hari/bulan: hanya ada di hasil super-admin (admin biasa tidak pernah menerimanya)
            'chartOmzetLabels' => $superAdmin ? $metrik['omzet']['grafik']['labels'] : [],
            'chartOmzet' => $superAdmin ? $metrik['omzet']['grafik']['nilai'] : [],
            'programLabels' => array_column($metrik['program_favorit'], 'label'),
            'programData' => array_column($metrik['program_favorit'], $superAdmin ? 'omzet' : 'transaksi'),
            'programTransaksi' => array_column($metrik['program_favorit'], 'transaksi'),
        ]);
    }

    /**
     * Tandai batal pesanan menggantung (pending lewat jendela sinkron 72 jam).
     * Hanya super-admin; hanya mengubah status ke canceled, tidak menghapus data. Tiap pesanan dicek
     * dulu ke Midtrans (lihat DashboardMetrics::tandaiBatalMenggantung): yang ternyata sudah dibayar
     * tidak dibatalkan, dan pesan hasil menyebut berapa yang dilewati atau belum sempat diproses.
     */
    public function tandaiBatalMenggantung(): RedirectResponse
    {
        abort_unless(auth()->user()->hasRole('super-admin'), 403);

        // Jejak audit (siapa, kapan, id/order_id) dicatat di DashboardMetrics di dalam transaksi pembatalan
        $hasil = DashboardMetrics::tandaiBatalMenggantung(auth()->user());

        return redirect()->route('dashboard')
            ->with('success', $this->pesanHasilTandaiBatal($hasil));
    }

    /**
     * Satu kalimat per kategori yang tidak nol, supaya super-admin tahu apa yang TIDAK dibatalkan dan mengapa.
     *
     * @param  array{dibatalkan: int, jadi_lunas: int, perlu_dicek: int, gagal_cek: int, belum_diproses: int}  $hasil
     */
    private function pesanHasilTandaiBatal(array $hasil): string
    {
        $pesan = $hasil['dibatalkan'].' pesanan menggantung ditandai batal.';

        if ($hasil['jadi_lunas'] > 0) {
            $pesan .= ' '.$hasil['jadi_lunas'].' pesanan ternyata sudah dibayar di Midtrans dan diubah menjadi lunas (tidak dibatalkan).';
        }
        if ($hasil['perlu_dicek'] > 0) {
            $pesan .= ' '.$hasil['perlu_dicek'].' pesanan dilewati karena uang sudah masuk atau status di Midtrans belum jelas (cek manual).';
        }
        if ($hasil['gagal_cek'] > 0) {
            $pesan .= ' '.$hasil['gagal_cek'].' pesanan dilewati karena gagal menghubungi Midtrans (coba lagi nanti).';
        }
        if ($hasil['belum_diproses'] > 0) {
            $pesan .= ' '.$hasil['belum_diproses'].' pesanan belum diproses karena melebihi batas per klik; tekan Tandai batal lagi untuk melanjutkan.';
        }

        return $pesan;
    }
}
