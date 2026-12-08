<?php

namespace App\Http\Controllers;

use App\Models\PromoCode;
use App\Models\User;
use App\Rules\KodeBelumDipakai;
use App\Support\DataTableOrder;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class PromoCodeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if (request()->ajax()) {
            // select('promo_codes.*'): hanya kolom tabel sendiri (join relasi tidak boleh membawa users.* / hash password)
            $data = PromoCode::with(['creator'])->select('promo_codes.*');

            return DataTables::of($data)
                ->addIndexColumn()
                // Whitelist: hanya kolom yang tampil yang boleh dicari (hash password pembuat tidak boleh jadi oracle)
                ->whitelist(['code', 'name', 'value', 'expired_at', 'used_count', 'is_active', 'creator.name'])
                // Urutan lewat subquery (bukan join users), hanya kolom yang tampil
                ->order(function ($q) {
                    DataTableOrder::apply($q, [
                        'code' => 'promo_codes.code $1',
                        'name' => 'promo_codes.name $1',
                        'value' => 'promo_codes.value $1',
                        'expired_at' => 'promo_codes.expired_at $1',
                        'used_count' => 'promo_codes.used_count $1',
                        'is_active' => 'promo_codes.is_active $1',
                        'creator.name' => function ($q, $dir) {
                            $q->orderBy(User::select('name')->whereColumn('users.id', 'promo_codes.created_by')->limit(1), $dir);
                        },
                    ], 'promo_codes.created_at desc, promo_codes.id desc');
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
                ->addColumn('expiry_info', function ($row) {
                    if (!$row->expired_at) {
                        return '<span class="text-muted">Tidak ada</span>';
                    }
                    $isExpired = $row->isExpired();
                    $class = $isExpired ? 'text-danger' : 'text-success';
                    return '<span class="' . $class . '">' . $row->expired_at->format('d M Y') . '</span>';
                })
                ->addColumn('usage_info', function ($row) {
                    $used = $row->used_count ?? 0;
                    $max = $row->max_usage ? '/' . $row->max_usage : '';
                    return $used . $max . ' kali';
                })
                ->addColumn('creator_name', function ($row) {
                    return $row->creator->name ?? '-';
                })
                ->addColumn('action', function ($row) {
                    $editBtn = '<a href="' . route('admin.promo-code.edit', $row->id) . '" class="btn btn-sm btn-warning"><i class="bi bi-pencil"></i></a>';
                    $deleteBtn = '<button type="button" class="btn btn-sm btn-danger" onclick="deletePromo(' . $row->id . ')"><i class="bi bi-trash"></i></button>';
                    return '<div class="btn-group">' . $editBtn . $deleteBtn . '</div>';
                })
                ->rawColumns(['value_formatted', 'status_badge', 'expiry_info', 'action'])
                ->make(true);
        }

        return view('promo_code.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        // Get categories with their programs for grouped selection
        $categories = \App\Models\Category::with(['programs' => function($q) {
            $q->orderBy('title');
        }])->orderBy('name')->get();
        
        // Also get programs without category
        $uncategorizedPrograms = \App\Models\Program::whereNull('category_id')->orderBy('title')->get();
        
        return view('promo_code.create', compact('categories', 'uncategorizedPrograms'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:promo_codes,code', new KodeBelumDipakai(KodeBelumDipakai::REFERRAL)],
            'name' => 'required|string|max:255',
            'value' => 'required|numeric|min:0'.($request->has('is_percentage') ? '|max:100' : ''), // persen maksimal 100
            'expired_at' => 'nullable|date',
            'max_usage' => 'nullable|integer|min:1',
            'programs' => 'nullable|array',
            'programs.*' => 'exists:programs,id',
        ]);

        $validated['is_percentage'] = $request->has('is_percentage');
        $validated['is_active'] = $request->has('is_active');
        $validated['created_by'] = auth()->id();
        $validated['code'] = strtoupper($validated['code']);

        $promoCode = PromoCode::create($validated);
        
        // Sync programs
        if ($request->programs) {
            $promoCode->programs()->sync($request->programs);
        }

        return redirect()->route('admin.promo-code.index')
            ->with('success', 'Kode promo berhasil dibuat');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(PromoCode $promoCode)
    {
        // Get categories with their programs for grouped selection
        $categories = \App\Models\Category::with(['programs' => function($q) {
            $q->orderBy('title');
        }])->orderBy('name')->get();
        
        // Also get programs without category
        $uncategorizedPrograms = \App\Models\Program::whereNull('category_id')->orderBy('title')->get();
        
        // Get selected program IDs
        $selectedPrograms = $promoCode->programs->pluck('id')->toArray();
        
        return view('promo_code.edit', compact('promoCode', 'categories', 'uncategorizedPrograms', 'selectedPrograms'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PromoCode $promoCode)
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:promo_codes,code,' . $promoCode->id, new KodeBelumDipakai(KodeBelumDipakai::REFERRAL, $promoCode->code)],
            'name' => 'required|string|max:255',
            'value' => 'required|numeric|min:0'.($request->has('is_percentage') ? '|max:100' : ''), // persen maksimal 100
            'expired_at' => 'nullable|date',
            'max_usage' => 'nullable|integer|min:1',
            'programs' => 'nullable|array',
            'programs.*' => 'exists:programs,id',
        ]);

        $validated['is_percentage'] = $request->has('is_percentage');
        $validated['is_active'] = $request->has('is_active');
        $validated['code'] = strtoupper($validated['code']);

        $promoCode->update($validated);
        
        // Sync programs
        $promoCode->programs()->sync($request->programs ?? []);

        return redirect()->route('admin.promo-code.index')
            ->with('success', 'Kode promo berhasil diupdate');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PromoCode $promoCode)
    {
        $promoCode->delete();

        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['success' => 'Kode promo berhasil dihapus']);
        }

        return redirect()->route('admin.promo-code.index')
            ->with('success', 'Kode promo berhasil dihapus');
    }

    /**
     * API endpoint to validate promo code
     */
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

        $promo = PromoCode::where('code', $code)->first();

        if (!$promo) {
            return response()->json([
                'valid' => false,
                'message' => 'Kode promo tidak ditemukan',
            ], 404);
        }

        // Check validation with detailed error message
        $errorMessage = $promo->getValidationError($programId);
        if ($errorMessage) {
            return response()->json([
                'valid' => false,
                'message' => $errorMessage,
            ], 400);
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
            'message' => 'Potongan Rp ' . number_format($discountAmount, 0, ',', '.'),
        ]);
    }
}
