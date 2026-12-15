<?php

namespace App\Http\Controllers;

use App\Exceptions\SuratGagalDipublishException;
use App\Models\Surat;
use App\Services\SuratService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;
use App\Support\AuditLog;
use App\Support\UrutanDaftarSurat;

class SuratController extends Controller
{
    protected $suratService;

    public function __construct(SuratService $suratService)
    {
        $this->suratService = $suratService;
    }

    /**
     * Display a listing of surat
     */
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $data = Surat::with('creator')->select('surats.*');

            // Draft surat (belum bernomor) harus tampil di depan, bukan di halaman paling belakang.
            // Tanpa parameter urutan dari klien pakai urutan bawaan yang sama.
            if (! $request->has('order')) {
                UrutanDaftarSurat::terapkan($data, 'surats');
            }

            return DataTables::of($data)
                ->addIndexColumn()
                // Whitelist: hanya kolom yang tampil yang boleh dicari/diurutkan (hash password pembuat tidak boleh jadi oracle)
                ->whitelist(['nomor_surat', 'tipe', 'perihal', 'tujuan_nama', 'status'])
                // Urutan kolom nomor: draft menunggu publish selalu di depan (lihat UrutanDaftarSurat).
                ->orderColumn('nomor_surat', fn ($query, $arah) => UrutanDaftarSurat::terapkan($query, 'surats', $arah))
                // Header Status: kolom hasil addColumn() otomatis masuk daftar hitam Yajra dan urutannya dibuang,
                // jadi tanpa ini klik Status tidak mengurutkan apa pun. 'draft' < 'published': menaik = draft dulu.
                ->orderColumn('status', fn ($query, $arah) => $query->orderBy('surats.status', $arah)->orderByDesc('surats.id'))
                ->editColumn('tipe', function ($row) {
                    if ($row->tipe == 'external') {
                        return '<span class="badge bg-primary">External</span>';
                    } else {
                        return '<span class="badge bg-secondary">Internal</span>';
                    }
                })
                ->addColumn('perihal', function ($row) {
                    return '<div class="text-truncate-2" title="' . e($row->perihal) . '">' . e($row->perihal) . '</div>';
                })
                ->addColumn('tujuan', function ($row) {
                    $tujuan = e($row->tujuan_nama . ', ' . $row->tujuan_perusahaan);
                    return '<div class="text-truncate-2" title="' . $tujuan . '">' . $tujuan . '</div>';
                })
                ->editColumn('tanggal_surat', function ($row) {
                    return $row->tanggal_surat ? $row->tanggal_surat->format('d/m/Y') : '-';
                })
                ->addColumn('status', function ($row) {
                    $statusBadge = $row->status == 'draft'
                        ? '<span class="badge bg-warning">Draft</span>'
                        : '<span class="badge bg-success">Published</span>';
                    $tanggal = $row->tanggal_surat ? $row->tanggal_surat->format('d M Y') : '-';
                    return $statusBadge . '<br><span class="badge bg-secondary">' . $tanggal . '</span>';
                })
                ->addColumn('action', function ($row) {
                    $surat = $row;
                    return view('surat.partials.actions', compact('surat'))->render();
                })
                ->rawColumns(['tipe', 'perihal', 'tujuan', 'status', 'action'])
                ->make(true);
        }

        return view('surat.index');
    }

    /**
     * Show the form for creating a new surat
     */
    public function create()
    {
        return view('surat.create');
    }

    /**
     * Store a newly created surat
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'tipe' => 'required|in:internal,external',
            'perihal' => 'required|string|max:255',
            'sequence' => 'nullable|string|max:50',
            'custom_number' => 'nullable|numeric|digits_between:1,5',
            'tanggal_surat' => 'required|date',
            'tujuan_nama' => 'required|string|max:255',
            'tujuan_perusahaan' => 'nullable|string|max:255',
            'tujuan_tempat' => 'nullable|string|max:255',
            'salam_pembuka' => 'nullable|string|max:255',
            'isi_surat' => 'required|string',
            'lampiran' => 'nullable|string|max:255',
            'penandatangan_nama' => 'required|string|max:255',
            'penandatangan_jabatan' => 'required|string|max:255',
        ]);

        try {
            // Sanitize isi_surat - allow only safe HTML tags
            $allowedTags = '<p><strong><em><br><u><b><i><ul><ol><li>';
            $validated['isi_surat'] = strip_tags($request->input('isi_surat'), $allowedTags);

            $surat = $this->suratService->createSurat($validated);

            return redirect()
                ->route('admin.surat.index')
                ->with('success', 'Surat berhasil dibuat (Status: Draft)');
        } catch (\Exception $e) {
            Log::error('Gagal membuat surat', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return back()
                ->withInput()
                ->with('error', 'Gagal membuat surat. Silakan coba lagi.');
        }
    }

    /**
     * Display the specified surat
     */
    public function show(Surat $surat)
    {
        $data = $this->suratService->getSuratData($surat->id);
        return view('surat.show', $data);
    }

    /**
     * Show the form for editing the specified surat
     */
    public function edit(Surat $surat)
    {
        if ($surat->isPublished()) {
            return back()->with('error', 'Surat yang sudah dipublish tidak dapat diedit.');
        }

        return view('surat.edit', compact('surat'));
    }

    /**
     * Update the specified surat
     */
    public function update(Request $request, Surat $surat)
    {
        if ($surat->isPublished()) {
            return back()->with('error', 'Surat yang sudah dipublish tidak dapat diedit.');
        }

        $validated = $request->validate([
            'tipe' => 'required|in:internal,external',
            'perihal' => 'required|string|max:255',
            'sequence' => 'nullable|string|max:50',
            'custom_number' => 'nullable|numeric|digits_between:1,5',
            'tanggal_surat' => 'required|date',
            'tujuan_nama' => 'required|string|max:255',
            'tujuan_perusahaan' => 'nullable|string|max:255',
            'tujuan_tempat' => 'nullable|string|max:255',
            'salam_pembuka' => 'nullable|string|max:255',
            'isi_surat' => 'required|string',
            'lampiran' => 'nullable|string|max:255',
            'penandatangan_nama' => 'required|string|max:255',
            'penandatangan_jabatan' => 'required|string|max:255',
        ]);

        try {
            // Sanitize isi_surat - allow only safe HTML tags
            $allowedTags = '<p><strong><em><br><u><b><i><ul><ol><li>';
            $validated['isi_surat'] = strip_tags($request->input('isi_surat'), $allowedTags);

            $surat->update($validated);

            return redirect()
                ->route('admin.surat.show', $surat->id)
                ->with('success', 'Surat berhasil diupdate!');
        } catch (\Exception $e) {
            Log::error('Gagal mengupdate surat', ['id' => $surat->id, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return back()
                ->withInput()
                ->with('error', 'Gagal mengupdate surat. Silakan coba lagi.');
        }
    }

    /**
     * Remove the specified surat
     */
    public function destroy(Surat $surat)
    {
        // Surat terbit sudah dikirim ke mitra dan QR-nya dipakai verifikasi publik, jadi hanya
        // super-admin yang boleh menghapusnya. Pola sama dengan sertifikat. Di luar try: abort(403)
        // adalah exception dan tidak boleh tertelan catch di bawah.
        if ($surat->isPublished() && ! auth()->user()?->hasRole('super-admin')) {
            abort(403, 'Surat yang sudah terbit hanya dapat dihapus oleh super-admin.');
        }

        try {
            // Delete QR code file if exists
            if ($surat->qr_code_path) {
                \Storage::disk('public')->delete($surat->qr_code_path);
            }

            $surat->delete();

            return redirect()
                ->route('admin.surat.index')
                ->with('success', 'Surat berhasil dihapus!');
        } catch (\Exception $e) {
            Log::error('Gagal menghapus surat', ['id' => $surat->id, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return back()
                ->with('error', 'Gagal menghapus surat. Silakan coba lagi.');
        }
    }

    /**
     * Publish surat (ACC)
     */
    public function publish($id)
    {
        try {
            $this->suratService->publishSurat($id);
            AuditLog::record('surat_dipublish', Surat::find($id), ['jenis' => 'surat']);

            return back()->with('success', 'Surat berhasil dipublish!');
        } catch (SuratGagalDipublishException $e) {
            // Sebab sudah dipahami dan pesannya aman (tanpa SQL/path): tampilkan apa adanya.
            Log::warning('Surat tidak bisa dipublish', ['id' => $id, 'alasan' => $e->getMessage()]);

            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Gagal mempublish surat', ['id' => $id, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return back()->with('error', 'Gagal mempublish surat. Silakan coba lagi.');
        }
    }

    /**
     * Preview surat (HTML)
     */
    public function preview($id)
    {
        return $this->suratService->previewSurat($id);
    }

    /**
     * Download PDF surat
     */
    public function download($id)
    {
        return $this->suratService->generatePDF($id);
    }

    /**
     * Check nomor surat availability and preview
     */
    public function checkNomor(Request $request)
    {
        $tipe = $request->input('tipe', 'external');
        $customSequence = $request->input('sequence');
        $customNumber = $request->input('custom_number');
        $tanggalSurat = $request->input('tanggal_surat');
        $ignoreId = $request->input('ignore_id'); // For edit mode

        // Generate preview
        $previewNomor = $this->suratService->previewNomorSurat($tipe, $customSequence, $customNumber, $tanggalSurat);

        // Check availability
        $query = Surat::where('nomor_surat', $previewNomor);

        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        $isTaken = $query->exists();

        return response()->json([
            'nomor' => $previewNomor,
            'available' => !$isTaken,
            'is_auto' => empty($customNumber)
        ]);
    }
}
