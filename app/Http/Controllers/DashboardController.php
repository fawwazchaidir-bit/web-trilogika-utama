<?php

// namespace App\Http\Controllers;

// use App\Models\DataSertifikasi;
// use Illuminate\Http\Request;
namespace App\Http\Controllers;

use App\Models\DataSertifikasi;
use App\Models\PesanProgram;
use App\Models\ProgramSchedule;
use App\Models\FbAds;
use App\Models\ESertif;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{

    public function index()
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
            return $this->adminDashboard();
        }

        // Check if user is alumni
        if (auth()->user()->hasRole('alumni')) {
            // Pertahankan flash message (mis. info akun Google) melewati redirect ini.
            session()->reflash();

            return redirect()->route('alumni.dashboard');
        }

        return view('dashboard3');
        
    }

    private function adminDashboard()
    {
        // 1. Pendaftaran Langsung - need action & paid dp
        $pendaftaranNeedAction = PesanProgram::with(['program', 'schedule'])
            ->where(function ($query) {
                // Status paid_dp atau dp
                $query->whereIn('status', ['paid_dp', 'dp'])
                    // Atau status process yang sudah > 1 hari (need action)
                    ->orWhere(function ($q) {
                    $q->whereIn('status', ['process_dp', 'process_full'])
                        ->where('created_at', '<=', Carbon::now()->subDay());
                });
            })
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        // Count totals for pendaftaran
        $pendaftaranCounts = [
            'need_action' => PesanProgram::whereIn('status', ['process_dp', 'process_full'])
                ->where('created_at', '<=', Carbon::now()->subDay())
                ->count(),
            'paid_dp' => PesanProgram::whereIn('status', ['paid_dp', 'dp'])->count(),
            'paid_full' => PesanProgram::whereIn('status', ['paid_full', 'full'])->count(),
        ];

        // 2. Programs - jadwal aktif minggu ini
        $startOfWeek = Carbon::now()->startOfWeek();
        $endOfWeek = Carbon::now()->endOfWeek();

        $programsThisWeek = ProgramSchedule::with('program')
            ->where('status', 'open')
            ->where(function ($query) use ($startOfWeek, $endOfWeek) {
                $query->whereBetween('start_time', [$startOfWeek, $endOfWeek])
                    ->orWhereBetween('end_time', [$startOfWeek, $endOfWeek])
                    ->orWhere(function ($q) use ($startOfWeek, $endOfWeek) {
                        $q->where('start_time', '<=', $startOfWeek)
                            ->where('end_time', '>=', $endOfWeek);
                    });
            })
            ->orderBy('start_time', 'asc')
            ->limit(5)
            ->get();

        // 3. FB Ads - latest forms with message counts
        $fbAds = FbAds::withCount('fbmessages')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        // 4. E-Sertifikat - counts by status
        $esertifCounts = [
            'draft' => ESertif::where('status', 'draft')->count(),
            'published' => ESertif::where('status', 'published')->count(),
            'total' => ESertif::count(),
        ];

        $latestDraftSertif = ESertif::with(['peserta', 'program'])
            ->where('status', 'draft')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        // 5. Chart: Pendaftaran per hari (30 hari terakhir)
        $last30Days = Carbon::now()->subDays(29)->startOfDay();
        $pendaftaranPerHari = PesanProgram::selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->where('created_at', '>=', $last30Days)
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get()
            ->keyBy('date');

        // Fill missing dates with 0
        $chartDates = [];
        $chartCounts = [];
        for ($i = 0; $i < 30; $i++) {
            $date = Carbon::now()->subDays(29 - $i)->format('Y-m-d');
            $chartDates[] = Carbon::parse($date)->format('d M');
            $chartCounts[] = $pendaftaranPerHari[$date]->count ?? 0;
        }

        // 6. Chart: Program paling diminati (top 5)
        $programFavorit = PesanProgram::selectRaw('id_program, COUNT(*) as total')
            ->with('program:id,title')
            ->whereNotNull('id_program')
            ->groupBy('id_program')
            ->orderBy('total', 'desc')
            ->limit(5)
            ->get();

        $programLabels = $programFavorit->map(fn($p) => $p->program->title ?? 'Unknown')->toArray();
        $programData = $programFavorit->pluck('total')->toArray();

        return view('dashboard3', compact(
            'pendaftaranNeedAction',
            'pendaftaranCounts',
            'programsThisWeek',
            'fbAds',
            'esertifCounts',
            'latestDraftSertif',
            'chartDates',
            'chartCounts',
            'programLabels',
            'programData'
        ));
    }


}
