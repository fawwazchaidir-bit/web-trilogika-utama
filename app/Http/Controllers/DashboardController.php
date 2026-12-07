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
use Illuminate\Support\Facades\Log;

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
            'programLabels' => array_column($metrik['program_favorit'], 'label'),
            'programData' => array_column($metrik['program_favorit'], $superAdmin ? 'omzet' : 'transaksi'),
            'programTransaksi' => array_column($metrik['program_favorit'], 'transaksi'),
        ]);
    }

    /**
     * Tandai batal semua pesanan menggantung (pending lewat jendela sinkron 72 jam).
     * Hanya super-admin; hanya mengubah status ke canceled, tidak menghapus data.
     */
    public function tandaiBatalMenggantung(): RedirectResponse
    {
        abort_unless(auth()->user()->hasRole('super-admin'), 403);

        $jumlah = DashboardMetrics::tandaiBatalMenggantung();

        Log::info('Dashboard: pesanan menggantung ditandai batal massal', [
            'user_id' => auth()->id(),
            'jumlah' => $jumlah,
        ]);

        return redirect()->route('dashboard')
            ->with('success', $jumlah.' pesanan menggantung ditandai batal.');
    }

}
