<?php

namespace App\Http\Controllers;

use App\Actions\Alumni\PromoteToAlumni;
use App\DataTables\ReferralCodeDataTable;
use App\Models\Category;
use App\Models\Program;
use App\Models\ReferralCode;
use App\Models\Setting;
use App\Models\User;
use App\Rules\KodeBelumDipakai;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Support\AuditLog;
use App\Support\PasswordResetLinks;

class ReferralCodeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if (request()->ajax()) {
            return (new ReferralCodeDataTable)->response();
        }

        $defaultCashback = Setting::getValue('referral_cashback_percentage', 5);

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

        Setting::setValue(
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
        $eligibleUsers = User::whereDoesntHave('referralCodes')
            ->orderBy('name')
            ->get();

        [$categories, $uncategorizedPrograms] = $this->programOptions();

        return view('referral_code.create', compact('eligibleUsers', 'categories', 'uncategorizedPrograms'));
    }

    /**
     * Store a newly created resource in storage.
     * Creates referral code for alumni from PesanProgram
     */
    public function store(Request $request, PromoteToAlumni $promoteToAlumni)
    {
        $validated = $request->validate([
            'selection_type' => 'required|in:existing,new',
            'user_id' => 'required_if:selection_type,existing|nullable|exists:users,id',
            'new_name' => 'required_if:selection_type,new|nullable|string|max:255',
            'new_email' => 'required_if:selection_type,new|nullable|email|max:255|unique:users,email',
            'type' => 'required|in:discount,cashback',
            'value' => 'required|numeric|min:0'.($request->has('is_percentage') ? '|max:100' : ''), // persen maksimal 100
            'expired_at' => 'nullable|date',
            'max_usage' => 'nullable|integer|min:1',
            'programs' => 'nullable|array',
            'programs.*' => 'exists:programs,id',
        ]);

        // Akun baru, kode, dan sinkron program satu transaksi agar kegagalan di tengah
        // tidak meninggalkan akun alumni yatim (termasuk baris model_has_roles-nya).
        try {
            $hasil = DB::transaction(function () use ($request, $validated, $promoteToAlumni) {
                $akunBaru = false;

                if ($request->selection_type === 'existing') {
                    // Query pertama di dalam transaksi: kunci baris user agar klik ganda atau dua
                    // permintaan bersamaan menunggu giliran, lalu pemeriksaan di bawah melihat
                    // kode yang baru saja dibuat permintaan pertama.
                    $user = User::whereKey($request->user_id)->lockForUpdate()->firstOrFail();
                    $user = $promoteToAlumni->ensureRole($user);
                } else {
                    // Akun baru: password acak yang tidak pernah ditampilkan; pemilik diundang mengatur sendiri
                    [$user, $akunBaru] = $promoteToAlumni->forEmail($request->new_name, $request->new_email, 'kode_referral');
                }

                // Satu user satu kode. Diperiksa di dalam transaksi (setelah kunci) agar klik ganda
                // tidak menghasilkan dua kode (mis. CITRA dan CITRA1).
                if ($user->referralCodes()->exists()) {
                    return ['ditolak' => 'User ini sudah memiliki kode referral.'];
                }

                // Generate unique referral code from name
                $code = $this->generateUniqueCodeFromName($user->name);

                // Create the referral code
                $referralCode = ReferralCode::create([
                    'code' => $code,
                    'name' => 'Referral '.$user->name,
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

                return ['user' => $user, 'akun_baru' => $akunBaru, 'code' => $code];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Kode referral atau email bentrok dengan permintaan lain yang selesai lebih dulu.
            // Transaksi sudah dibatalkan; detail hanya masuk log server.
            Log::warning('Pembuatan kode referral bentrok unik', [
                'selection_type' => $request->selection_type,
                'user_id' => $request->user_id,
                'error' => $e->getMessage(),
            ]);

            return back()->withInput()->withErrors([
                'referral' => 'Kode referral atau akun untuk user ini baru saja dibuat oleh permintaan lain. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        if (isset($hasil['ditolak'])) {
            return back()->withInput()->withErrors(['user_id' => $hasil['ditolak']]);
        }

        ['user' => $user, 'akun_baru' => $akunBaru, 'code' => $code] = $hasil;

        $nameForCode = $user->name;
        $emailForMsg = $user->email;

        // Build success message. Password tidak pernah dibuat/ditampilkan: akun baru diundang lewat email.
        $message = "Kode referral berhasil dibuat untuk {$nameForCode}. Kode: {$code}";
        if ($akunBaru) {
            // Email dikirim setelah transaksi selesai: kegagalan SMTP tidak boleh membatalkan akun/kode.
            $undangan = $promoteToAlumni->undang($user, $request->user());

            $message .= $undangan['terkirim']
                ? " | Akun alumni baru dibuat. Email undangan untuk mengatur password sudah dikirim ke {$emailForMsg} (berlaku {$this->jam($undangan['berlaku_menit'])} jam)."
                : " | Akun alumni baru dibuat untuk {$emailForMsg}, tetapi email undangan GAGAL terkirim. Buka menu Daftar User, cari akun ini, lalu pakai tombol Salin Link Reset (ikon tautan) dan sampaikan link-nya lewat kanal yang aman.";
        } else {
            $message .= " (User sudah ada, role alumni/affiliate dipastikan)";
        }

        return redirect()->route('admin.referral-code.index')
            ->with('success', $message);
    }

    /** Menit -> jam bulat (minimal 1), untuk teks masa berlaku link undangan. */
    private function jam(int $menit): int
    {
        return max(1, (int) round($menit / 60));
    }

    /**
     * Pilihan program untuk form: kategori beserta programnya, dan program tanpa kategori.
     *
     * @return array{0: \Illuminate\Database\Eloquent\Collection, 1: \Illuminate\Database\Eloquent\Collection}
     */
    private function programOptions(): array
    {
        $categories = Category::with(['programs' => function ($q) {
            $q->orderBy('title');
        }])->orderBy('name')->get();

        $uncategorizedPrograms = Program::whereNull('category_id')->orderBy('title')->get();

        return [$categories, $uncategorizedPrograms];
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
        
        // Kode referral dan kode promo diketik di kolom yang sama, jadi tidak boleh kembar lintas tabel.
        while (KodeBelumDipakai::ada(KodeBelumDipakai::REFERRAL, $code) || KodeBelumDipakai::ada(KodeBelumDipakai::PROMO, $code)) {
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
        $alumniUsers = User::role('alumni')->orderBy('name')->get();

        [$categories, $uncategorizedPrograms] = $this->programOptions();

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
            'code' => ['required', 'string', 'max:50', 'unique:referral_codes,code,' . $referralCode->id, new KodeBelumDipakai(KodeBelumDipakai::PROMO, $referralCode->code)],
            'name' => 'required|string|max:255',
            'type' => 'required|in:discount,cashback',
            'value' => 'required|numeric|min:0'.($request->has('is_percentage') ? '|max:100' : ''), // persen maksimal 100
            'user_id' => 'nullable|exists:users,id',
            'expired_at' => 'nullable|date',
            'max_usage' => 'nullable|integer|min:1',
            'programs' => 'nullable|array',
            'programs.*' => 'exists:programs,id',
        ], [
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
     * Reset password alumni: mengirim LINK reset ke email alumni (berlaku 60 menit).
     * Admin tidak membuat dan tidak melihat password; respons tidak memuat password.
     */
    public function resetAlumniPassword(Request $request, $userId)
    {
        $user = User::findOrFail($userId);

        // Verify user has alumni role
        if (! $user->hasRole('alumni')) {
            return response()->json([
                'success' => false,
                'message' => 'User bukan alumni',
            ], 400);
        }

        $this->authorize('resetPassword', $user);

        // Aksi yang sama dengan tombol "Kirim link reset password" di daftar user.
        $galat = PasswordResetLinks::kirim($user);

        if ($galat !== null) {
            return response()->json(['success' => false, 'message' => $galat], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Link reset password dikirim ke '.$user->email.'.',
            'email' => $user->email,
        ]);
    }
}
