<?php

namespace App\Http\Controllers;

use App\Models\ReferralCode;
use App\Models\PromoCode;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class ReferralCodeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if (request()->ajax()) {
            $data = ReferralCode::with(['creator', 'user'])->orderBy('created_at', 'desc');
            
            return DataTables::of($data)
                ->addIndexColumn()
                ->addColumn('type_badge', function ($row) {
                    if ($row->type === 'discount') {
                        return '<span class="badge bg-success">Diskon</span>';
                    }
                    return '<span class="badge bg-info">Cashback</span>';
                })
                ->addColumn('value_formatted', function ($row) {
                    if ($row->is_percentage) {
                        return number_format($row->value, 0) . '%';
                    }
                    return 'Rp ' . number_format($row->value, 0, ',', '.');
                })
                ->addColumn('status_badge', function ($row) {
                    if ($row->is_active) {
                        return '<span class="badge bg-success">Aktif</span>';
                    }
                    return '<span class="badge bg-secondary">Nonaktif</span>';
                })
                ->addColumn('creator_name', function ($row) {
                    return $row->creator->name ?? '-';
                })
                ->addColumn('owner_name', function ($row) {
                    if ($row->user) {
                        return $row->user->name . '<br><small class="text-muted">' . $row->user->email . '</small>';
                    }
                    return '<span class="text-muted">-</span>';
                })
                ->addColumn('action', function ($row) {
                    $editBtn = '<a href="' . route('admin.referral-code.edit', $row->id) . '" class="btn btn-sm btn-warning" title="Edit"><i class="bi bi-pencil"></i></a>';
                    $deleteBtn = '<button type="button" class="btn btn-sm btn-danger" onclick="deleteReferral(' . $row->id . ')" title="Hapus"><i class="bi bi-trash"></i></button>';
                    $resetPwdBtn = '';
                    if ($row->user) {
                        $resetPwdBtn = '<button type="button" class="btn btn-sm btn-info" onclick="resetPassword(' . $row->user->id . ', \'' . addslashes($row->user->name) . '\')" title="Reset Password"><i class="bi bi-key"></i></button>';
                    }
                    return '<div class="btn-group">' . $editBtn . $resetPwdBtn . $deleteBtn . '</div>';
                })
                ->rawColumns(['type_badge', 'value_formatted', 'status_badge', 'owner_name', 'action'])
                ->make(true);
        }

        $defaultCashback = \App\Models\Setting::getValue('referral_cashback_percentage', 5);

        return view('referral_code.index', compact('defaultCashback'));
    }

    /**
     * Update global configuration
     */
    public function updateConfiguration(Request $request)
    {
        $request->validate([
            'cashback_percentage' => 'required|numeric|min:0|max:100',
        ]);

        \App\Models\Setting::setValue(
            'referral_cashback_percentage', 
            $request->cashback_percentage, 
            'integer', 
            'Persentase Default Cashback Referral Alumni'
        );

        return back()->with('success', 'Konfigurasi berhasil disimpan');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        // Get Users that don't have a referral code yet
        $eligibleUsers = \App\Models\User::whereDoesntHave('referralCodes')
            ->orderBy('name')
            ->get();
        
        // Get categories with their programs for grouped selection
        $categories = \App\Models\Category::with(['programs' => function($q) {
            $q->orderBy('title');
        }])->orderBy('name')->get();
        
        // Also get programs without category
        $uncategorizedPrograms = \App\Models\Program::whereNull('category_id')->orderBy('title')->get();
        
        return view('referral_code.create', compact('eligibleUsers', 'categories', 'uncategorizedPrograms'));
    }


    /**
     * Store a newly created resource in storage.
     * Creates referral code for alumni from PesanProgram
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'selection_type' => 'required|in:existing,new',
            'user_id' => 'required_if:selection_type,existing|nullable|exists:users,id',
            'new_name' => 'required_if:selection_type,new|nullable|string|max:255',
            'new_email' => 'required_if:selection_type,new|nullable|email|max:255|unique:users,email',
            'type' => 'required|in:discount,cashback',
            'value' => 'required|numeric|min:0',
            'expired_at' => 'nullable|date',
            'max_usage' => 'nullable|integer|min:1',
            'programs' => 'nullable|array',
            'programs.*' => 'exists:programs,id',
        ]);

        $password = null;
        $user = null;
        $nameForCode = '';
        $emailForMsg = '';

        if ($request->selection_type === 'existing') {
            $user = \App\Models\User::findOrFail($request->user_id);
            
            // Ensure they have alumni/affiliate role
            if (!$user->hasRole('alumni')) {
                $user->assignRole('alumni');
            }
            
            $nameForCode = $user->name;
            $emailForMsg = $user->email;
        } else {
            // Create new user with generated password
            $password = \Illuminate\Support\Str::random(8);
            $user = \App\Models\User::create([
                'name' => $request->new_name,
                'email' => $request->new_email,
                'password' => \Illuminate\Support\Facades\Hash::make($password),
                'email_verified_at' => now(),
            ]);
            $user->assignRole('alumni');
            
            $nameForCode = $user->name;
            $emailForMsg = $user->email;
        }

        // Generate unique referral code from name
        $code = $this->generateUniqueCodeFromName($nameForCode);
        
        // Create the referral code
        $referralCode = ReferralCode::create([
            'code' => $code,
            'name' => 'Referral ' . $nameForCode,
            'type' => $validated['type'],
            'value' => $validated['value'],
            'is_percentage' => $request->has('is_percentage'),
            'is_active' => $request->has('is_active'),
            'expired_at' => $validated['expired_at'] ?? null,
            'max_usage' => $validated['max_usage'] ?? null,
            'created_by' => auth()->id(),
            'user_id' => $user->id,
            'is_admin_created' => true,
        ]);
        
        // Sync programs
        $referralCode->programs()->sync($request->programs);

        // Build success message
        $message = "Kode referral berhasil dibuat untuk {$nameForCode}. Kode: {$code}";
        if ($password) {
            $message .= " | Email: {$emailForMsg} | Password: {$password}";
        } else {
            $message .= " (User sudah ada, role alumni/affiliate dipastikan)";
        }

        return redirect()->route('admin.referral-code.index')
            ->with('success', $message);
    }

    /**
     * Generate unique referral code from name
     */
    private function generateUniqueCodeFromName(string $name): string
    {
        // Clean name: remove special chars, take first word or initials
        $cleanName = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($name));
        
        // Take first 6 characters
        $baseCode = substr($cleanName, 0, 6);
        
        // If too short, pad with X
        if (strlen($baseCode) < 3) {
            $baseCode = str_pad($baseCode, 3, 'X');
        }
        
        // Check if code exists, if so add number suffix
        $code = $baseCode;
        $counter = 1;
        
        while (ReferralCode::where('code', $code)->exists()) {
            $code = $baseCode . $counter;
            $counter++;
        }
        
        return $code;
    }

    /**
 * Show the form for editing the specified resource.
 */
public function edit(ReferralCode $referralCode)
{
    // Get alumni users for owner selection (users with 'alumni' role)
    $alumniUsers = \App\Models\User::role('alumni')->orderBy('name')->get();
    
    // Get categories with their programs for grouped selection
    $categories = \App\Models\Category::with(['programs' => function($q) {
        $q->orderBy('title');
    }])->orderBy('name')->get();
    
    // Also get programs without category
    $uncategorizedPrograms = \App\Models\Program::whereNull('category_id')->orderBy('title')->get();
    
    // Get selected program IDs
    $selectedPrograms = $referralCode->programs->pluck('id')->toArray();
    
    return view('referral_code.edit', compact('referralCode', 'alumniUsers', 'categories', 'uncategorizedPrograms', 'selectedPrograms'));
}    

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, ReferralCode $referralCode)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:50|unique:referral_codes,code,' . $referralCode->id,
            'name' => 'required|string|max:255',
            'type' => 'required|in:discount,cashback',
            'value' => 'required|numeric|min:0',
            'user_id' => 'nullable|exists:users,id',
            'expired_at' => 'nullable|date',
            'max_usage' => 'nullable|integer|min:1',
            'programs' => 'nullable|array',
            'programs.*' => 'exists:programs,id',
        ], [
            // 'programs.required' => 'Pilih minimal satu program', // No longer required
        ]);

        $validated['is_percentage'] = $request->has('is_percentage');
        $validated['is_active'] = $request->has('is_active');
        $validated['code'] = strtoupper($validated['code']);

        $referralCode->update($validated);
        
        // Sync programs
        $referralCode->programs()->sync($request->programs);

        return redirect()->route('admin.referral-code.index')
            ->with('success', 'Kode referral berhasil diupdate');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(ReferralCode $referralCode)
    {
        $referralCode->delete();

        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['success' => 'Kode referral berhasil dihapus']);
        }

        return redirect()->route('admin.referral-code.index')
            ->with('success', 'Kode referral berhasil dihapus');
    }

    /**
     * API endpoint to validate promo/referral code
     * Checks both promo_codes and referral_codes tables
     */
    /**
     * Respons penolakan kode (status 422).
     *
     * Kode yang TIDAK DITEMUKAN selalu dijawab generik ("Kode tidak valid").
     * Kode yang ditemukan tetapi tidak bisa dipakai dijawab dengan alasan
     * spesifik (kuota penuh / kedaluwarsa / tidak berlaku untuk program),
     * supaya peserta tahu harus berbuat apa. Brute force tebak-tebakan kode
     * ditahan throttle `promo-check` (10/menit per IP).
     */
    private function invalidCodeResponse(string $message = 'Kode tidak valid')
    {
        return response()->json([
            'valid' => false,
            'message' => $message,
        ], 422);
    }

    public function validateCode(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'price' => 'required|numeric|min:0',
            'program_id' => 'required|integer|exists:programs,id',
        ]);

        $code = strtoupper($request->code);
        $price = $request->price;
        $programId = $request->program_id;

        // First, check promo_codes table (discount)
        $promo = PromoCode::where('code', $code)->first();
        if ($promo) {
            if ($error = $promo->getValidationError($programId)) {
                return $this->invalidCodeResponse($error);
            }

            $discountAmount = (float) ceil($promo->calculateDiscount($price));

            return response()->json([
                'valid' => true,
                'type' => 'promo',
                'promo' => [
                    'id' => $promo->id,
                    'code' => $promo->code,
                    'name' => $promo->name,
                    'value' => $promo->value,
                    'is_percentage' => $promo->is_percentage,
                ],
                'discount_amount' => $discountAmount,
                'final_price' => $price - $discountAmount,
                'cashback_amount' => 0,
                'message' => 'Potongan Rp ' . number_format($discountAmount, 0, ',', '.'),
            ]);
        }

        // Then, check referral_codes table (cashback)
        $referral = ReferralCode::where('code', $code)->first();

        if (!$referral) {
            return $this->invalidCodeResponse();
        }

        if ($error = $referral->getValidationError($programId)) {
            return $this->invalidCodeResponse($error);
        }

        $cashbackAmount = (float) ceil($referral->calculateDiscount($price));

        return response()->json([
            'valid' => true,
            'type' => 'referral',
            'referral' => [
                'id' => $referral->id,
                'code' => $referral->code,
                'name' => $referral->name,
                'value' => $referral->value,
                'is_percentage' => $referral->is_percentage,
            ],
            'discount_amount' => 0,
            'final_price' => $price, // Referral tidak potong harga
            'cashback_amount' => $cashbackAmount,
            'message' => 'Kode referral valid!',
        ]);
    }

    /**
     * Display cashback report for admin
     */
    public function cashbackReport()
    {
        if (request()->ajax()) {
            // Get all PesanPrograms that used a cashback referral code and are paid
            $data = \App\Models\PesanProgram::with(['referralCode.user', 'program'])
                ->where('cashback_amount', '>', 0)
                ->whereIn('status', ['paid_full', 'paid_dp'])
                ->orderBy('created_at', 'desc');
            
            return DataTables::of($data)
                ->addIndexColumn()
                ->addColumn('user_info', function ($row) {
                    return $row->nama . '<br><small class="text-muted">' . $row->email . '</small>';
                })
                ->addColumn('program_name', function ($row) {
                    return $row->program->title ?? '-';
                })
                ->addColumn('referral_code', function ($row) {
                    return $row->referralCode->code ?? '-';
                })
                ->addColumn('owner_info', function ($row) {
                    if ($row->referralCode && $row->referralCode->user) {
                        $owner = $row->referralCode->user;
                        return $owner->name . '<br><small class="text-muted">' . $owner->email . '</small>';
                    }
                    return '<span class="text-muted">Belum ditentukan</span>';
                })
                ->addColumn('cashback_formatted', function ($row) {
                    return 'Rp ' . number_format($row->cashback_amount, 0, ',', '.');
                })
                ->addColumn('status_badge', function ($row) {
                    if ($row->status === 'paid_full') {
                        return '<span class="badge bg-success">Lunas</span>';
                    }
                    return '<span class="badge bg-warning">DP</span>';
                })
                ->addColumn('transfer_status', function ($row) {
                    $checked = $row->cashback_transferred ? 'checked' : '';
                    $label = $row->cashback_transferred ? 'Sudah Transfer' : 'Belum Transfer';
                    $badgeClass = $row->cashback_transferred ? 'bg-success' : 'bg-secondary';
                    return '<div class="form-check form-switch">
                        <input class="form-check-input toggle-transfer" type="checkbox" data-id="' . $row->id . '" ' . $checked . '>
                        <label class="badge ' . $badgeClass . '">' . $label . '</label>
                    </div>';
                })
                ->addColumn('created_date', function ($row) {
                    return $row->created_at->format('d M Y H:i');
                })
                ->rawColumns(['user_info', 'owner_info', 'status_badge', 'transfer_status'])
                ->make(true);
        }

        // Summary statistics
        $totalCashback = \App\Models\PesanProgram::where('cashback_amount', '>', 0)
            ->whereIn('status', ['paid_full', 'paid_dp'])
            ->sum('cashback_amount');
        
        $totalTransactions = \App\Models\PesanProgram::where('cashback_amount', '>', 0)
            ->whereIn('status', ['paid_full', 'paid_dp'])
            ->count();

        return view('referral_code.cashback_report', compact('totalCashback', 'totalTransactions'));
    }

    /**
     * Toggle cashback transferred status
     */
    public function toggleCashbackTransferred(Request $request, $id)
    {
        $pesanProgram = \App\Models\PesanProgram::findOrFail($id);
        
        $pesanProgram->cashback_transferred = !$pesanProgram->cashback_transferred;
        $pesanProgram->cashback_transferred_at = $pesanProgram->cashback_transferred ? now() : null;
        $pesanProgram->save();
        
        return response()->json([
            'success' => true,
            'transferred' => $pesanProgram->cashback_transferred,
            'message' => $pesanProgram->cashback_transferred 
                ? 'Cashback ditandai sudah ditransfer' 
                : 'Cashback ditandai belum ditransfer'
        ]);
    }

    /**
     * Reset alumni password and return new password to admin
     */
    public function resetAlumniPassword(Request $request, $userId)
    {
        $user = \App\Models\User::findOrFail($userId);
        
        // Verify user has alumni role
        if (!$user->hasRole('alumni')) {
            return response()->json([
                'success' => false,
                'message' => 'User bukan alumni'
            ], 400);
        }
        
        // Generate new password
        $newPassword = \Illuminate\Support\Str::random(8);
        
        $user->update([
            'password' => \Illuminate\Support\Facades\Hash::make($newPassword),
        ]);
        
        return response()->json([
            'success' => true,
            'message' => 'Password berhasil direset',
            'email' => $user->email,
            'password' => $newPassword,
        ]);
    }
}
