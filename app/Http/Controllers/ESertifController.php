<?php

namespace App\Http\Controllers;

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Services\SertifikatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;
use App\Support\AuditLog;
use App\Support\UrutanDaftarSertifikat;

class ESertifController extends Controller
{
    protected $sertifikatService;

    public function __construct(SertifikatService $sertifikatService)
    {
        $this->sertifikatService = $sertifikatService;
    }

    /**
     * Display a listing of the resource.
     * Also displays status labels.
     */
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $data = ESertif::with(['peserta', 'program', 'schema'])->select('e_sertifs.*');

            // Draft pengajuan (belum bernomor) harus tampil di depan, bukan di halaman paling belakang.
            // Tanpa parameter urutan dari klien pakai urutan bawaan yang sama.
            if (! $request->has('order')) {
                UrutanDaftarSertifikat::terapkan($data, 'e_sertifs');
            }

            return DataTables::of($data)
                // Whitelist: hanya kolom yang tampil di tabel yang boleh dicari/diurutkan, supaya
                // relasi atau kolom baru kelak tidak otomatis bisa dijadikan oracle pencarian.
                ->whitelist(['no_sertifikat', 'peserta.nama', 'schema.judul', 'status'])
                // Urutan kolom nomor: draft menunggu ACC selalu di depan (lihat UrutanDaftarSertifikat).
                ->orderColumn('no_sertifikat', fn ($query, $arah) => UrutanDaftarSertifikat::terapkan($query, 'e_sertifs', $arah))
                // Header Status: kolom hasil addColumn() otomatis masuk daftar hitam Yajra dan urutannya dibuang,
                // jadi tanpa ini klik Status tidak mengurutkan apa pun. 'draft' < 'published': menaik = draft dulu.
                ->orderColumn('status', fn ($query, $arah) => $query->orderBy('e_sertifs.status', $arah)->orderByDesc('e_sertifs.id'))
                ->addIndexColumn()
                ->addColumn('peserta_nama', function ($row) {
                    return $row->peserta->nama ?? '-';
                })
                ->addColumn('program_title', function ($row) {
                    $title = $row->program->title ?? ($row->program->nama ?? '-');
                    return '<div class="text-truncate-2" title="' . $title . '">' . $title . '</div>';
                })
                ->addColumn('schema_judul', function ($row) {
                    return $row->schema->judul ?? ($row->schema->nama ?? '-');
                })
                ->editColumn('tanggal_terbit', function ($row) {
                    return $row->tanggal_terbit ? $row->tanggal_terbit->format('d/m/Y') : '-';
                })
                ->addColumn('status', function ($row) {
                    $statusBadge = $row->status == 'draft'
                        ? '<span class="badge bg-warning">Draft</span>'
                        : '<span class="badge bg-success">Published</span>';
                    $tanggal = $row->tanggal_terbit ? $row->tanggal_terbit->format('d M Y') : '-';
                    return $statusBadge . '<br><span class="badge bg-secondary">' . $tanggal . '</span>';
                })
                ->addColumn('action', function ($row) {
                    $sertifikat = $row;
                    return view('esertif.partials.actions', compact('sertifikat'))->render();
                })
                ->rawColumns(['status', 'action'])
                ->make(true);
        }

        return view('esertif.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $pesertas = Peserta::orderBy('nama')->get();
        $programs = Program::orderBy('title')->get();
        // schemas table uses 'judul' column
        $schemas = Schema::orderBy('judul')->get();

        return view('esertif.create', compact('pesertas', 'programs', 'schemas'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'peserta_id' => 'required|exists:pesertas,id',
            'program_id' => 'required|exists:programs,id',
            'program_schedule_id' => 'nullable|exists:program_schedules,id',
            'schema_id' => 'required|exists:schemas,id',
            'predikat' => 'required|string',
            'predikat_en' => 'required|string',
        ]);

        try {
            // Create draft certificate using service
            $sertifikat = $this->sertifikatService->createSertifikat([
                'peserta_id' => $validated['peserta_id'],
                'program_id' => $validated['program_id'],
                'program_schedule_id' => $validated['program_schedule_id'] ?? null,
                'schema_id' => $validated['schema_id'],
                'predikat' => $validated['predikat'],
                'predikat_en' => $validated['predikat_en'],
                // Status will be 'draft' by default in service
            ]);

            // If request expects JSON (e.g. from AJAX in Peserta Index)
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Pengajuan sertifikat berhasil (Status: Draft)',
                    'data' => $sertifikat
                ]);
            }

            return redirect()
                ->route('admin.esertif.index') // Redirect to list
                ->with('success', 'Pengajuan sertifikat berhasil (Status: Draft)');

        } catch (\Exception $e) {
            // Detail exception (bisa berisi SQL/path) hanya ke log; pengguna menerima pesan umum.
            Log::error('Gagal membuat e-sertifikat', [
                'peserta_id' => $validated['peserta_id'],
                'program_id' => $validated['program_id'],
                'schema_id' => $validated['schema_id'],
                'exception' => $e,
            ]);

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal mengajukan sertifikat. Silakan coba lagi.'
                ], 500);
            }
            return back()
                ->withInput()
                ->with('error', 'Gagal membuat sertifikat. Silakan coba lagi.');
        }
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $data = $this->sertifikatService->getSertifikatData($id);

        return view('esertif.show', $data);
    }

    /**
     * Edit certificate (disabled/simplified for now)
     */
    public function edit(ESertif $esertif)
    {
        $this->pastikanBolehDiubah($esertif);

        $pesertas = Peserta::orderBy('nama')->get();
        $programs = Program::orderBy('title')->get();
        $schemas = Schema::orderBy('judul')->get();

        return view('esertif.edit', compact('esertif', 'pesertas', 'programs', 'schemas'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, ESertif $esertif)
    {
        // Di luar try: abort(403) adalah exception dan tidak boleh tertelan catch di bawah.
        $this->pastikanBolehDiubah($esertif);

        $validated = $request->validate([
            'peserta_id' => 'required|exists:pesertas,id',
            'program_id' => 'required|exists:programs,id',
            'schema_id' => 'required|exists:schemas,id',
            'predikat' => 'required|string',
            'predikat_en' => 'required|string',
            // 'tanggal_terbit' => 'required|date', // Not strictly required if still draft
        ]);

        try {
            $esertif->update($validated);

            return redirect()
                ->route('admin.esertif.show', $esertif->id)
                ->with('success', 'Sertifikat berhasil diupdate!');
        } catch (\Exception $e) {
            Log::error('Gagal mengupdate e-sertifikat', ['id' => $esertif->id, 'exception' => $e]);

            return back()
                ->withInput()
                ->with('error', 'Gagal mengupdate sertifikat. Silakan coba lagi.');
        }
    }

    /**
     * Publish sertifikat (ACC)
     */
    public function publish($id)
    {
        try {
            $this->sertifikatService->publishSertifikat($id);
            AuditLog::record('sertifikat_dipublish', ESertif::find($id), ['jenis' => 'esertif']);

            return back()->with('success', 'Sertifikat berhasil di-ACC (Published).');
        } catch (\Exception $e) {
            Log::error('Gagal mempublish e-sertifikat', ['id' => $id, 'exception' => $e]);

            return back()->with('error', 'Gagal mempublish sertifikat. Silakan coba lagi.');
        }
    }

    /**
     * Sertifikat yang sudah di-ACC (published) nomor, UUID, dan QR-nya dipakai verifikasi
     * publik, jadi hanya super-admin (pihak yang berwenang ACC) yang boleh menghapusnya.
     * Admin biasa tetap boleh menghapus draft. Pola sama dengan SertifikatKompetensiController.
     */
    private function pastikanBolehDiubah(ESertif $esertif): void
    {
        if ($esertif->status === 'published' && ! auth()->user()?->hasRole('super-admin')) {
            abort(403, 'Sertifikat yang sudah terbit hanya dapat diubah atau dihapus oleh super-admin.');
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(ESertif $esertif)
    {
        // Di luar try: abort(403) adalah exception dan tidak boleh tertelan catch di bawah.
        $this->pastikanBolehDiubah($esertif);

        try {
            // Hapus file QR code jika ada
            if ($esertif->qr_code_path) {
                \Storage::disk('public')->delete($esertif->qr_code_path);
            }

            $esertif->delete();

            return redirect()
                ->route('admin.esertif.index')
                ->with('success', 'Sertifikat berhasil dihapus!');
        } catch (\Exception $e) {
            Log::error('Gagal menghapus e-sertifikat', ['id' => $esertif->id, 'exception' => $e]);

            return back()
                ->with('error', 'Gagal menghapus sertifikat. Silakan coba lagi.');
        }
    }

    /**
     * Preview sertifikat (HTML)
     */
    public function preview($id)
    {
        return $this->sertifikatService->previewSertifikat($id);
    }

    /**
     * Download PDF sertifikat
     */
    public function download($id)
    {
        return $this->sertifikatService->generatePDF($id);
    }

    /**
     * Process bulk create
     */
    public function bulkStore(Request $request)
    {
        $validated = $request->validate([
            'peserta_ids' => 'required|array',
            'peserta_ids.*' => 'exists:pesertas,id',
            'program_id' => 'required|exists:programs,id',
            'schema_id' => 'required|exists:schemas,id',
        ]);

        $result = $this->sertifikatService->bulkCreateSertifikat(
            $validated['peserta_ids'],
            $validated['program_id'],
            $validated['schema_id']
        );

        $message = "Berhasil membuat {$result['total']} sertifikat.";
        if ($result['failed'] > 0) {
            $message .= " {$result['failed']} gagal.";
        }

        return redirect()
            ->route('admin.esertif.index')
            ->with('success', $message);
    }
}
