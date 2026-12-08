<?php

namespace App\Http\Controllers\Alumni;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\PesanProgram;
use App\Models\ReferralCode;
use App\Models\Program;
use App\Services\Payment\MidtransPaymentService;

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
                ->whereIn('status', MidtransPaymentService::PAID_STATUSES);
                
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
        $request->validate([
            'current_password' => 'required',
            'password' => 'required|min:8|confirmed',
        ], [
            'current_password.required' => 'Password saat ini wajib diisi',
            'password.required' => 'Password baru wajib diisi',
            'password.min' => 'Password minimal 8 karakter',
            'password.confirmed' => 'Konfirmasi password tidak cocok',
        ]);
        
        $user = Auth::user();

        // Akun tanpa password (masuk lewat Google) tidak punya "password saat ini" untuk dicocokkan.
        if (blank($user->password)) {
            return back()->withErrors(['current_password' => 'Akun Anda belum memiliki password karena masuk lewat Google. Untuk membuat password, keluar lalu gunakan tautan lupa password di halaman login.']);
        }

        if (!Hash::check($request->current_password, $user->password)) {
            return back()->withErrors(['current_password' => 'Password saat ini salah']);
        }
        
        $user->update([
            'password' => Hash::make($request->password),
        ]);
        
        return back()->with('success', 'Password berhasil diubah!');
    }
}
