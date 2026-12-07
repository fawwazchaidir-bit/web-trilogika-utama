<?php

namespace App\Http\Controllers\Alumni;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use App\Models\PesanProgram;
use App\Models\ReferralCode;
use App\Models\Program;
use App\Support\GantiPasswordAktif;

class AlumniController extends Controller
{
    /**
     * Display alumni dashboard
     */
    public function dashboard()
    {
        $user = Auth::user();
        
        // Get alumni's referral code (1 per alumni)
        $referralCode = $user->referralCodes()->with('programs')->first();
        
        // Calculate stats
        $totalUsage = 0;
        $totalCashback = 0;
        $recentTransactions = collect();
        
        if ($referralCode) {
            $totalUsage = $referralCode->used_count ?? 0;
            
            // Base query for transactions using this referral code
            $baseQuery = PesanProgram::where('referral_code_id', $referralCode->id)
                ->whereIn('status', ['paid_full', 'paid_dp']);
                
            // Update total usage if db count is higher
            $totalTransactions = $baseQuery->count();
            $totalUsage = max($totalUsage, $totalTransactions);
            
            // Calculate real total cashback from all transactions
            $totalCashback = (clone $baseQuery)->sum('cashback_amount');
            
            // Get recent transactions (without filtering by cashback_transferred=true)
            $recentTransactions = (clone $baseQuery)->with('program')
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();
        }
        
        return view('alumni.dashboard', compact(
            'user',
            'referralCode',
            'totalUsage',
            'totalCashback',
            'recentTransactions'
        ));
    }

    /**
     * Show settings/profile page
     */
    public function settings()
    {
        $user = Auth::user();
        return view('alumni.settings', compact('user'));
    }

    /**
     * Update password
     */
    public function updatePassword(Request $request)
    {
        // Aturan kekuatan password SAMA dengan form lain (Password::defaults(), dipasang di AppServiceProvider),
        // jangan menulis aturan sendiri di sini: dulu 'min:8' saja meloloskan "password123". Pesan galat datang
        // dari lang/id/validation.php. Password saat ini diperiksa dengan aturan bawaan 'current_password'
        // (guard web), jadi akun tanpa password (login Google) otomatis ditolak tanpa error server.
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        // Cara yang sama dengan halaman profil: sesi ini tetap hidup, cookie remember perangkat ini
        // dibuat ulang, perangkat lain terputus (lihat GantiPasswordAktif).
        GantiPasswordAktif::terapkan($request, $request->password);

        return back()->with('success', 'Password berhasil diubah!');
    }
}
