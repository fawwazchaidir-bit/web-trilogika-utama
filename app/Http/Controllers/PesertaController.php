<?php

namespace App\Http\Controllers;

use App\Models\Peserta;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;

use Yajra\DataTables\Facades\DataTables;

class PesertaController extends Controller
{

    public function index()
    {
        // If AJAX request, return DataTables JSON
        if (request()->ajax()) {
            $data = Peserta::denganStatusSertifikatTerbit()->orderBy('created_at', 'desc');

            return DataTables::of($data)
                ->addIndexColumn()
                ->addColumn('status_badge', function ($row) {
                    $badges = [
                        'pending' => '<span class="badge bg-warning">Pending</span>',
                        'active' => '<span class="badge bg-success">Active</span>',
                        'inactive' => '<span class="badge bg-secondary">Inactive</span>',
                        'completed' => '<span class="badge bg-primary">Completed</span>',
                    ];
                    return $badges[$row->status] ?? '<span class="badge bg-secondary">-</span>';
                })
                ->addColumn('action', function ($row) {
                    $editBtn = '<a href="' . route('admin.peserta.edit', $row->id) . '" class="btn btn-sm btn-warning"><i class="bi bi-pencil"></i></a>';
                    // Peserta bersertifikat terbit hanya boleh dihapus super-admin (hapus peserta ikut
                    // menghapus sertifikatnya lewat FK cascade).
                    if ($row->punyaSertifikatTerbit() && ! auth()->user()?->hasRole('super-admin')) {
                        $deleteBtn = '<button type="button" class="btn btn-sm btn-danger" disabled title="Peserta memiliki sertifikat terbit, hanya dapat dihapus oleh super-admin"><i class="bi bi-trash"></i></button>';
                    } else {
                        $deleteBtn = '<button type="button" class="btn btn-sm btn-danger" onclick="deletePeserta(' . $row->id . ')"><i class="bi bi-trash"></i></button>';
                    }
                    $programId = $row->program_id ?? '';
                    $sertifBtn = '<button type="button" class="btn btn-sm btn-info btn-submit-sertif" data-id="' . $row->id . '" data-nama="' . e($row->nama) . '" data-program-id="' . $programId . '" title="Pengajuan E-Sertifikat (Pelatihan)"><i class="bi bi-file-earmark-plus"></i></button>';
                    $sertifKompetensiBtn = '<button type="button" class="btn btn-sm btn-primary btn-submit-sertif-kompetensi" data-id="' . $row->id . '" data-nama="' . e($row->nama) . '" data-program-id="' . $programId . '" title="Pengajuan Sertifikat Kompetensi"><i class="bi bi-patch-check"></i></button>';

                    return '<div class="btn-group">' . $editBtn . $deleteBtn . $sertifBtn . $sertifKompetensiBtn . '</div>';
                })
                ->rawColumns(['status_badge', 'action'])
                ->make(true);
        }

        // Regular request - return view
        $schemas = \App\Models\Schema::all(['id', 'judul', 'nomor']);
        $programs = \App\Models\Program::all(['id', 'title', 'schema_id']);

        return view('peserta.index', compact('schemas', 'programs'));
    }

    public function create()
    {
        return view('peserta.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'nik' => 'nullable|string|max:20|unique:pesertas',
            'email' => 'nullable|email|unique:pesertas',
            'telepon' => 'nullable|string|max:20',
            'tempat_lahir' => 'nullable|string|max:255',
            'tanggal_lahir' => 'nullable|date',
            'jenis_kelamin' => 'nullable|in:L,P',
            'warga_negara' => 'nullable|string|max:50',
            'pendidikan' => 'nullable|string|max:50',
            // Kolom pesertas.alamat NOT NULL: dibiarkan kosong, simpan gagal error 500 (S14).
            'alamat' => 'required|string',
            'kode_pos' => 'nullable|string|max:10',
            'nama_sekolah' => 'nullable|string|max:255',
            'foto' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        if ($request->hasFile('foto')) {
            $path = $request->file('foto')->store('public/fotos');
            $validated['foto'] = str_replace('public/', '', $path);
        }

        Peserta::create($validated);

        return redirect()->route('admin.peserta.index')
            ->with('success', 'Peserta berhasil ditambahkan');
    }

    public function edit(Peserta $pesertum)
    {
        // Jika request AJAX, return JSON untuk modal edit
        if (request()->ajax() || request()->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => $pesertum
            ]);
        }

        // Jika bukan AJAX, return view
        return view('peserta.edit', compact('pesertum'));
    }

    public function update(Request $request, Peserta $pesertum)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'nik' => 'nullable|string|max:20|unique:pesertas,nik,' . $pesertum->id,
            'email' => 'nullable|email|unique:pesertas,email,' . $pesertum->id,
            'telepon' => 'nullable|string|max:20',
            'tempat_lahir' => 'nullable|string|max:255',
            'tanggal_lahir' => 'nullable|date',
            'jenis_kelamin' => 'nullable|in:L,P',
            'warga_negara' => 'nullable|string|max:50',
            'pendidikan' => 'nullable|string|max:50',
            // Kolom pesertas.alamat NOT NULL: dibiarkan kosong, simpan gagal error 500 (S14).
            'alamat' => 'required|string',
            'kode_pos' => 'nullable|string|max:10',
            'nama_sekolah' => 'nullable|string|max:255',
            'foto' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        if ($request->hasFile('foto')) {
            // Delete old photo if exists
            if ($pesertum->foto && \Storage::exists('public/' . $pesertum->foto)) {
                \Storage::delete('public/' . $pesertum->foto);
            }

            $path = $request->file('foto')->store('public/fotos');
            $validated['foto'] = str_replace('public/', '', $path);
        }

        $pesertum->update($validated);

        return redirect()->route('admin.peserta.index')
            ->with('success', 'Peserta berhasil diupdate');
    }

    public function destroy(Peserta $pesertum)
    {
        // FK sertifikat memakai onDelete('cascade'): menghapus peserta menghapus semua sertifikatnya.
        // Sertifikat terbit hanya boleh dihapus super-admin, jadi peserta yang memilikinya juga.
        // Pemeriksaan dan penghapusan satu transaksi: baris peserta dikunci lalu status sertifikat
        // dihitung ulang, supaya sertifikat yang di-publish setelah route binding tidak ikut terhapus.
        try {
            $diizinkan = DB::transaction(function () use ($pesertum) {
                $peserta = Peserta::whereKey($pesertum->getKey())->lockForUpdate()->first();

                if (! $peserta) {
                    abort(404);
                }

                if ($peserta->punyaSertifikatTerbitTerkunci() && ! auth()->user()?->hasRole('super-admin')) {
                    return false;
                }

                $peserta->delete();

                return true;
            });
        } catch (QueryException $e) {
            // Deadlock / lock wait timeout: transaksi sudah di-rollback, tidak ada data yang hilang.
            if (! $this->karenaKunciDatabase($e)) {
                throw $e;
            }

            Log::warning('Hapus peserta bentrok kunci database', ['peserta_id' => $pesertum->getKey(), 'error' => $e->getMessage()]);

            $pesan = 'Data sedang diproses, silakan coba lagi.';

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['message' => $pesan, 'error' => $pesan], 409);
            }

            return redirect()->back()->with('error', $pesan);
        }

        if (! $diizinkan) {
            abort(403, 'Peserta yang memiliki sertifikat terbit hanya dapat dihapus oleh super-admin.');
        }

        // Baris sudah terhapus: buang file pas foto-nya supaya tidak menumpuk di storage.
        $this->hapusFoto($pesertum->foto);

        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['success' => 'Peserta berhasil dihapus']);
        }

        return redirect()->route('admin.peserta.index')
            ->with('success', 'Peserta berhasil dihapus');
    }

    /**
     * Hapus file pas foto peserta (disimpan di storage/app/public/fotos). Path berasal dari kolom foto,
     * jadi dicek aman dulu: harus di dalam folder fotos/ dan tanpa ".." atau byte NUL (tanpa path traversal).
     */
    private function hapusFoto(?string $foto): void
    {
        if (! $foto || ! str_starts_with($foto, 'fotos/') || str_contains($foto, '..') || str_contains($foto, "\0")) {
            return;
        }

        if (\Storage::exists('public/'.$foto)) {
            \Storage::delete('public/'.$foto);
        }
    }

    /**
     * Deadlock (SQLSTATE 40001 / MySQL 1213) atau lock wait timeout (MySQL 1205).
     */
    private function karenaKunciDatabase(QueryException $e): bool
    {
        $info = $e->errorInfo ?? [];

        return ($info[0] ?? null) === '40001' || in_array($info[1] ?? null, [1213, 1205], true);
    }
}
