<?php

namespace App\Http\Controllers;

use App\Models\SertifikatKompetensi;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use App\Models\Setting;
use App\Services\SertifikatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Spipu\Html2Pdf\Html2Pdf;
use Yajra\DataTables\Facades\DataTables;
use App\Support\AuditLog;
use App\Support\UrutanDaftarSertifikat;

class SertifikatKompetensiController extends Controller
{
    protected $sertifikatService;

    public function __construct(SertifikatService $sertifikatService)
    {
        $this->sertifikatService = $sertifikatService;
    }

    public function index(Request $request)
    {
        if ($request->ajax()) {
            $data = SertifikatKompetensi::with(['peserta', 'program', 'schema'])->select('sertifikat_kompetensis.*');

            // Draft pengajuan (belum bernomor) harus tampil di depan, bukan di halaman paling belakang.
            // Tanpa parameter urutan dari klien pakai urutan bawaan yang sama.
            if (! $request->has('order')) {
                UrutanDaftarSertifikat::terapkan($data, 'sertifikat_kompetensis');
            }

            return DataTables::of($data)
                // Whitelist: hanya kolom yang tampil di tabel yang boleh dicari/diurutkan, supaya
                // relasi atau kolom baru kelak tidak otomatis bisa dijadikan oracle pencarian.
                ->whitelist(['no_sertifikat', 'peserta.nama', 'schema.judul', 'status'])
                // Urutan kolom nomor: draft menunggu ACC selalu di depan (lihat UrutanDaftarSertifikat).
                ->orderColumn('no_sertifikat', fn ($query, $arah) => UrutanDaftarSertifikat::terapkan($query, 'sertifikat_kompetensis', $arah))
                // Header Status: kolom hasil addColumn() otomatis masuk daftar hitam Yajra dan urutannya dibuang,
                // jadi tanpa ini klik Status tidak mengurutkan apa pun. 'draft' < 'published': menaik = draft dulu.
                ->orderColumn('status', fn ($query, $arah) => $query->orderBy('sertifikat_kompetensis.status', $arah)->orderByDesc('sertifikat_kompetensis.id'))
                ->addIndexColumn()
                ->addColumn('peserta_nama', function ($row) {
                    return $row->peserta->nama ?? '-';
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
                    return view('sertifikat-kompetensi.partials.actions', compact('sertifikat'))->render();
                })
                ->rawColumns(['status', 'action'])
                ->make(true);
        }

        return view('sertifikat-kompetensi.index');
    }

    public function create()
    {
        $pesertas = Peserta::orderBy('nama')->get();
        $programs = Program::orderBy('title')->get();
        $schemas = Schema::orderBy('judul')->get();

        return view('sertifikat-kompetensi.create', compact('pesertas', 'programs', 'schemas'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'peserta_id' => 'required|exists:pesertas,id',
            'program_id' => 'required|exists:programs,id',
            // Batch opsional, tetapi harus milik program yang dipilih (dan belum dihapus).
            'program_schedule_id' => ['nullable', Rule::exists('program_schedules', 'id')
                ->where(fn ($query) => $query->where('program_id', $request->input('program_id'))->whereNull('deleted_at'))],
            'schema_id' => 'required|exists:schemas,id',
            'predikat' => 'required|string',
            'predikat_en' => 'required|string',
        ]);

        try {
            $sertifikat = $this->sertifikatService->createSertifikatKompetensi($validated);

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Pengajuan sertifikat kompetensi berhasil (Status: Draft)',
                    'data' => $sertifikat
                ]);
            }

            return redirect()
                ->route('admin.sertifikat-kompetensi.index')
                ->with('success', 'Pengajuan sertifikat kompetensi berhasil (Status: Draft)');

        } catch (\Exception $e) {
            // Detail exception (bisa berisi SQL/path) hanya ke log; pengguna menerima pesan umum.
            Log::error('Gagal membuat sertifikat kompetensi', [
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

    public function show($id)
    {
        $data = $this->sertifikatService->getSertifikatKompetensiData($id);
        return view('sertifikat-kompetensi.show', $data);
    }

    /**
     * Sertifikat yang sudah di-ACC (published) nomor, UUID, dan QR-nya dipakai verifikasi
     * publik, jadi isinya hanya boleh diubah (dan dihapus) super-admin (pihak yang berwenang ACC).
     * Admin biasa tetap boleh mengubah dan menghapus draft.
     */
    private function pastikanBolehDiubah(SertifikatKompetensi $sertifikat): void
    {
        if ($sertifikat->status === 'published' && ! auth()->user()?->hasRole('super-admin')) {
            abort(403, 'Sertifikat yang sudah terbit hanya dapat diubah atau dihapus oleh super-admin.');
        }
    }

    public function edit(SertifikatKompetensi $sertifikatKompetensi)
    {
        $this->pastikanBolehDiubah($sertifikatKompetensi);

        $pesertas = Peserta::orderBy('nama')->get();
        $programs = Program::orderBy('title')->get();
        $schemas = Schema::orderBy('judul')->get();

        // View edit memakai nama variabel $esertif (disalin dari form e-sertifikat).
        return view('sertifikat-kompetensi.edit', [
            'esertif' => $sertifikatKompetensi,
            'pesertas' => $pesertas,
            'programs' => $programs,
            'schemas' => $schemas,
        ]);
    }

    public function update(Request $request, SertifikatKompetensi $sertifikatKompetensi)
    {
        $this->pastikanBolehDiubah($sertifikatKompetensi);

        // Sama dengan ESertifController::update: nomor, UUID, QR, status, dan tanggal terbit
        // tidak bisa diubah dari form ini.
        $validated = $request->validate([
            'peserta_id' => 'required|exists:pesertas,id',
            'program_id' => 'required|exists:programs,id',
            'schema_id' => 'required|exists:schemas,id',
            'predikat' => 'required|string',
            'predikat_en' => 'required|string',
        ]);

        try {
            $sertifikatKompetensi->update($validated);

            return redirect()
                ->route('admin.sertifikat-kompetensi.show', $sertifikatKompetensi->id)
                ->with('success', 'Sertifikat berhasil diupdate!');
        } catch (\Exception $e) {
            Log::error('Gagal mengupdate sertifikat kompetensi', ['id' => $sertifikatKompetensi->id, 'exception' => $e]);

            return back()
                ->withInput()
                ->with('error', 'Gagal mengupdate sertifikat. Silakan coba lagi.');
        }
    }

    public function publish($id)
    {
        try {
            $this->sertifikatService->publishSertifikatKompetensi($id);
            AuditLog::record('sertifikat_dipublish', SertifikatKompetensi::find($id), ['jenis' => 'sertifikat-kompetensi']);

            return back()->with('success', 'Sertifikat berhasil di-ACC (Published).');
        } catch (\Exception $e) {
            Log::error('Gagal mempublish sertifikat kompetensi', ['id' => $id, 'exception' => $e]);

            return back()->with('error', 'Gagal mempublish sertifikat. Silakan coba lagi.');
        }
    }

    public function destroy(SertifikatKompetensi $sertifikatKompetensi)
    {
        // Di luar try: abort(403) adalah exception dan tidak boleh tertelan catch di bawah.
        $this->pastikanBolehDiubah($sertifikatKompetensi);

        try {
            if ($sertifikatKompetensi->qr_code_path) {
                \Storage::disk('public')->delete($sertifikatKompetensi->qr_code_path);
            }

            $sertifikatKompetensi->delete();

            return redirect()
                ->route('admin.sertifikat-kompetensi.index')
                ->with('success', 'Sertifikat berhasil dihapus!');
        } catch (\Exception $e) {
            Log::error('Gagal menghapus sertifikat kompetensi', ['id' => $sertifikatKompetensi->id, 'exception' => $e]);

            return back()
                ->with('error', 'Gagal menghapus sertifikat. Silakan coba lagi.');
        }
    }

    // Reuse existing template views, just passing different data
    public function preview($id)
    {
        $data = $this->sertifikatService->getSertifikatKompetensiData($id);
        // dd($data);
        $data['is_pdf'] = false;
        // Reusing the same template for now as requested
        return view('certificates.sertif-kompetensi-preview', $data);
        // return view('certificates.coba', $data);
    }

    public function download($id)
    {
        // Reusing the same PDF generation logic via service manually or separate?
        // Service generates PDF using 'certificates.sertif-pdf-spipu' which expects $data.
        // We can replicate the logic here or add a method to service.
        // Let's replicate logic for now to keep it simple or use a new service method if strictly needed.
        // Actually, let's just use the view directly here.

        $data = $this->sertifikatService->getSertifikatKompetensiData($id);
        $data['is_pdf'] = true;

        $html = view('certificates.sertif-kompetensi-pdf', $data)->render();

        // Bersihkan karakter invisible / zero-width unicode (Word Joiner, ZWSP, BOM, dll.) yang dapat memicu tanda ? pada font PDF
        $html = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{2060}\p{Cf}]/u', '', $html);

        $noSertifikat = $data['sertifikat']->no_sertifikat ?? 'unknown';
        // Clean filename
        $safeNo = str_replace(['/', '\\'], '-', $noSertifikat);
        $filename = 'sertifikat-kompetensi-' . $safeNo . '.pdf';

        $pdf = new Html2Pdf('P', 'A4', 'en');
        $pdf->setDefaultFont('helvetica');
        $pdf->writeHTML($html);

        $fileContent = $pdf->output($filename, 'S');

        return response($fileContent)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    public function getSettings()
    {
        $pejabat_nama = Setting::getValue('sertifikat_pejabat_nama', 'Nur Hasanah R, S.Ag., M.M.');
        $pejabat_instansi = Setting::getValue('sertifikat_pejabat_instansi', 'Kepala MAN 2 Bantul');

        return response()->json([
            'pejabat_nama' => $pejabat_nama,
            'pejabat_instansi' => $pejabat_instansi,
        ]);
    }

    public function saveSettings(Request $request)
    {
        $request->validate([
            'pejabat_nama' => 'required|string',
            'pejabat_instansi' => 'required|string',
        ]);

        Setting::setValue('sertifikat_pejabat_nama', $request->pejabat_nama);
        Setting::setValue('sertifikat_pejabat_instansi', $request->pejabat_instansi);

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan penandatangan berhasil disimpan.'
        ]);
    }
}
