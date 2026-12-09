<?php

namespace App\Http\Controllers;

use App\DataTables\CashbackTransactionsDataTable;
use App\Models\PesanProgram;
use App\Models\ReferralCode;
use App\Models\Program;
use App\Models\User;
use App\Services\Payment\MidtransPaymentService;
use App\Support\DataTableOrder;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class CashbackReportController extends Controller
{
    /**
     * Display cashback report dashboard
     */
    public function index(Request $request)
    {
        // Get summary statistics
        $totalCashback = PesanProgram::whereNotNull('referral_code_id')
            ->where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->sum('cashback_amount');

        $transferredCashback = PesanProgram::whereNotNull('referral_code_id')
            ->where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->where('cashback_transferred', true)
            ->sum('cashback_amount');

        $pendingCashback = $totalCashback - $transferredCashback;

        $totalTransactions = PesanProgram::whereNotNull('referral_code_id')
            ->where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->count();

        // Get unique owners count
        $uniqueOwners = ReferralCode::whereHas('pesanPrograms', function ($q) {
            $q->where('cashback_amount', '>', 0)
              ->whereIn('status', MidtransPaymentService::PAID_STATUSES);
        })->distinct()->count();

        return view('cashback_report.index', compact(
            'totalCashback',
            'transferredCashback',
            'pendingCashback',
            'totalTransactions',
            'uniqueOwners'
        ));
    }

    /**
     * Get DataTable data - summary per owner
     */
    public function summaryData(Request $request)
    {
        // Get referral codes with their owners and cashback summary
        // select('referral_codes.*'): hanya kolom tabel sendiri (join relasi tidak boleh membawa users.* / hash password)
        $query = ReferralCode::with(['user', 'pesanPrograms' => function ($q) {
            $q->where('cashback_amount', '>', 0)
              ->whereIn('status', MidtransPaymentService::PAID_STATUSES);
        }])
        ->select('referral_codes.*')
        ->whereHas('pesanPrograms', function ($q) {
            $q->where('cashback_amount', '>', 0)
              ->whereIn('status', MidtransPaymentService::PAID_STATUSES);
        });

        return DataTables::eloquent($query)
            // Whitelist: hanya kolom yang tampil yang boleh dicari/diurutkan (hash password tidak boleh jadi oracle)
            ->whitelist(['code', 'user.name', 'user.email'])
            // Urutan lewat subquery (bukan join users), hanya kolom yang tampil
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'code' => 'referral_codes.code $1',
                    'user.name' => function ($q, $dir) {
                        $q->orderBy(User::select('name')->whereColumn('users.id', 'referral_codes.user_id')->limit(1), $dir);
                    },
                    'user.email' => function ($q, $dir) {
                        $q->orderBy(User::select('email')->whereColumn('users.id', 'referral_codes.user_id')->limit(1), $dir);
                    },
                ], 'referral_codes.id asc');
            })
            ->addIndexColumn()
            ->addColumn('owner_name', function ($row) {
                if ($row->user) {
                    return e($row->user->name ?? '-');
                }
                return '<span class="text-muted">Tidak ada pemilik</span>';
            })
            ->addColumn('owner_email', function ($row) {
                return $row->user?->email ?? '-';
            })
            ->addColumn('total_usage', function ($row) {
                return $row->pesanPrograms->count();
            })
            ->addColumn('total_cashback', function ($row) {
                $total = $row->pesanPrograms->sum('cashback_amount');
                return 'Rp ' . number_format($total, 0, ',', '.');
            })
            ->addColumn('total_cashback_raw', function ($row) {
                return $row->pesanPrograms->sum('cashback_amount');
            })
            ->addColumn('transferred', function ($row) {
                $transferred = $row->pesanPrograms->where('cashback_transferred', true)->sum('cashback_amount');
                return 'Rp ' . number_format($transferred, 0, ',', '.');
            })
            ->addColumn('pending', function ($row) {
                $total = $row->pesanPrograms->sum('cashback_amount');
                $transferred = $row->pesanPrograms->where('cashback_transferred', true)->sum('cashback_amount');
                $pending = $total - $transferred;
                
                if ($pending > 0) {
                    return '<span class="text-warning fw-bold">Rp ' . number_format($pending, 0, ',', '.') . '</span>';
                }
                return '<span class="text-success">Rp 0</span>';
            })
            ->addColumn('pending_count', function ($row) {
                return $row->pesanPrograms->where('cashback_transferred', false)->count();
            })
            ->addColumn('action', function ($row) {
                $detailUrl = route('admin.cashback-report.detail', $row->id);
                return '<a href="' . $detailUrl . '" class="btn btn-sm btn-info">
                            <i class="bi bi-eye"></i> Detail
                        </a>';
            })
            ->rawColumns(['owner_name', 'pending', 'action'])
            ->make(true);
    }

    /**
     * Show detail transactions for a specific referral code
     */
    public function detail(ReferralCode $referralCode)
    {
        $referralCode->load('user');

        // Get summary for this code
        $totalCashback = PesanProgram::where('referral_code_id', $referralCode->id)
            ->where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->sum('cashback_amount');

        $transferredCashback = PesanProgram::where('referral_code_id', $referralCode->id)
            ->where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->where('cashback_transferred', true)
            ->sum('cashback_amount');

        $pendingCashback = $totalCashback - $transferredCashback;

        return view('cashback_report.detail', compact(
            'referralCode',
            'totalCashback',
            'transferredCashback',
            'pendingCashback'
        ));
    }

    /**
     * Get transactions for a specific referral code
     */
    public function transactionsData(Request $request, ReferralCode $referralCode)
    {
        // select('pesan_programs.*') + kolom di-qualify: join relasi saat diurutkan tidak boleh menimpa id/created_at
        $query = PesanProgram::with('program')
            ->select('pesan_programs.*')
            ->where('pesan_programs.referral_code_id', $referralCode->id)
            ->where('pesan_programs.cashback_amount', '>', 0)
            ->whereIn('pesan_programs.status', MidtransPaymentService::PAID_STATUSES);

        return DataTables::eloquent($query)
            ->order(function ($q) {
                DataTableOrder::apply($q, [
                    'nama' => 'pesan_programs.nama $1',
                    'created_at' => 'pesan_programs.created_at $1',
                    'harga' => 'pesan_programs.harga $1',
                    'cashback_amount' => 'pesan_programs.cashback_amount $1',
                    'cashback_transferred' => 'pesan_programs.cashback_transferred $1',
                    'program.title' => function ($q, $dir) {
                        $q->orderBy(Program::withTrashed()->select('title')->whereColumn('programs.id', 'pesan_programs.id_program')->limit(1), $dir);
                    },
                ], 'pesan_programs.created_at desc, pesan_programs.id desc');
            })
            // Whitelist: hanya kolom yang tampil yang boleh dicari/diurutkan
            ->whitelist(['nama', 'program.title', 'created_at', 'harga', 'cashback_amount', 'cashback_transferred'])
            ->addIndexColumn()
            ->addColumn('customer_name', function ($row) {
                return $row->nama;
            })
            ->addColumn('program_title', function ($row) {
                return $row->program?->title ?? '-';
            })
            ->addColumn('order_date', function ($row) {
                return $row->created_at->format('d M Y H:i');
            })
            ->addColumn('order_amount', function ($row) {
                return 'Rp ' . number_format($row->harga, 0, ',', '.');
            })
            ->addColumn('cashback_formatted', function ($row) {
                return 'Rp ' . number_format($row->cashback_amount, 0, ',', '.');
            })
            ->addColumn('status_badge', function ($row) {
                if ($row->cashback_transferred) {
                    return '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Sudah Transfer</span>';
                }
                return '<span class="badge bg-warning text-dark"><i class="bi bi-clock me-1"></i>Belum Transfer</span>';
            })
            ->addColumn('action', function ($row) {
                if ($row->cashback_transferred) {
                    return '<button class="btn btn-sm btn-outline-secondary" disabled>
                                <i class="bi bi-check"></i> Sudah
                            </button>';
                }
                return '<button class="btn btn-sm btn-success btn-transfer" data-id="' . $row->id . '">
                            <i class="bi bi-cash-coin"></i> Tandai Transfer
                        </button>';
            })
            ->rawColumns(['status_badge', 'action'])
            ->make(true);
    }

    /**
     * Mark a transaction as transferred
     */
    public function markTransferred(Request $request, PesanProgram $pesanProgram)
    {
        if (!$pesanProgram->referral_code_id || $pesanProgram->cashback_amount <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Transaksi ini tidak memiliki cashback'
            ], 400);
        }

        $pesanProgram->forceFill([
            'cashback_transferred' => true,
            'cashback_transferred_at' => now(),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Cashback berhasil ditandai sudah ditransfer'
        ]);
    }

    /**
     * Mark all pending transactions for a referral code as transferred
     */
    public function markAllTransferred(Request $request, ReferralCode $referralCode)
    {
        $updated = PesanProgram::where('referral_code_id', $referralCode->id)
            ->where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->where('cashback_transferred', false)
            ->update([
                'cashback_transferred' => true,
                'cashback_transferred_at' => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => "{$updated} cashback berhasil ditandai sudah ditransfer"
        ]);
    }

    /**
     * Laporan cashback lama (rute referral-code-cashback-report): satu baris per pesanan.
     * Laporan per pemilik kode ada di index() dan summaryData().
     */
    public function legacyIndex()
    {
        if (request()->ajax()) {
            return (new CashbackTransactionsDataTable)->response();
        }

        // Summary statistics
        $totalCashback = PesanProgram::where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->sum('cashback_amount');

        $totalTransactions = PesanProgram::where('cashback_amount', '>', 0)
            ->whereIn('status', MidtransPaymentService::PAID_STATUSES)
            ->count();

        return view('referral_code.cashback_report', compact('totalCashback', 'totalTransactions'));
    }

    /**
     * Toggle cashback transferred status (saklar di laporan lama)
     */
    public function toggleTransferred(Request $request, $id)
    {
        $pesanProgram = PesanProgram::findOrFail($id);

        $pesanProgram->cashback_transferred = ! $pesanProgram->cashback_transferred;
        $pesanProgram->cashback_transferred_at = $pesanProgram->cashback_transferred ? now() : null;
        $pesanProgram->save();

        return response()->json([
            'success' => true,
            'transferred' => $pesanProgram->cashback_transferred,
            'message' => $pesanProgram->cashback_transferred
                ? 'Cashback ditandai sudah ditransfer'
                : 'Cashback ditandai belum ditransfer',
        ]);
    }
}
