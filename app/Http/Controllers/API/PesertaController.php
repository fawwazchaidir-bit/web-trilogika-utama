<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Peserta;
use App\Models\Program;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PesertaController extends Controller
{
    /**
     * Receive peserta data from APL (revive-apl branch)
     * POST /api/peserta/from-apl
     * 
     * This endpoint accepts data from the APL system and creates/updates peserta records.
     */
    public function storeFromApl(Request $request)
    {
        try {
            // Validate incoming data
            $validator = Validator::make($request->all(), [
                'user_id' => 'required|integer',
                'nama' => 'required|string|max:255',
                'nik' => 'nullable|string|max:20',
                'email' => 'nullable|email',
                'telepon' => 'nullable|string|max:20',
                'tanggal_lahir' => 'nullable|date',
                'tempat_lahir' => 'nullable|string|max:255',
                'jenis_kelamin' => 'nullable|in:L,P',
                'warga_negara' => 'nullable|string|max:255',
                'pendidikan' => 'nullable|string|max:255',
                'alamat' => 'required|string',
                'kode_pos' => 'nullable|string|max:10',
                'nama_sekolah' => 'nullable|string|max:255',
                'program_id' => 'nullable|exists:programs,id',
                'schema_id' => 'nullable|integer',
            ]);

            // T3: peserta dicari hanya dari kunci yang terisi, jadi salah satunya wajib ada.
            // Tanpa ini kunci kosong ikut dicocokkan dan mengambil peserta lain yang kuncinya juga kosong.
            $validator->after(function ($validator) use ($request) {
                if (! $request->filled('email') && ! $request->filled('nik')) {
                    $validator->errors()->add('email', 'Email atau NIK wajib diisi salah satu.');
                }
            });

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Check if peserta already exists (by email or NIK), hanya dari kunci yang terisi.
            $cocokEmail = $request->filled('email') ? Peserta::where('email', $request->email)->first() : null;
            $cocokNik = $request->filled('nik') ? Peserta::where('nik', $request->nik)->first() : null;

            // Pengganti aturan unique:pesertas,nik (yang menolak kiriman ulang NIK yang sama): NIK yang
            // sudah ada berarti peserta itu sendiri. Yang tetap ditolak hanya bila email dan NIK
            // menunjuk dua peserta berbeda, supaya NIK tidak berganda dan salah satu tidak tertimpa.
            if ($cocokEmail && $cocokNik && $cocokEmail->id !== $cocokNik->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => ['nik' => ['NIK sudah terdaftar pada peserta lain dengan email berbeda.']],
                ], 422);
            }

            $peserta = $cocokNik ?? $cocokEmail;

            if ($peserta) {
                // Update existing peserta
                $peserta->update([
                    'nama' => $request->nama,
                    'nik' => $request->nik ?? $peserta->nik,
                    'email' => $request->email ?? $peserta->email,
                    'telepon' => $request->telepon,
                    'tanggal_lahir' => $request->tanggal_lahir,
                    'tempat_lahir' => $request->tempat_lahir,
                    'jenis_kelamin' => $request->jenis_kelamin,
                    'warga_negara' => $request->warga_negara,
                    'pendidikan' => $request->pendidikan,
                    'alamat' => $request->alamat,
                    'kode_pos' => $request->kode_pos,
                    'nama_sekolah' => $request->nama_sekolah,
                    'program_id' => $request->program_id,
                    'status' => 'active',
                ]);

                Log::info('Peserta updated from APL', [
                    'peserta_id' => $peserta->id,
                    'user_id' => $request->user_id
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Peserta berhasil diupdate',
                    'peserta_id' => $peserta->id,
                    'data' => $peserta
                ], 200);
            }

            // Create new peserta
            $peserta = Peserta::create([
                'nama' => $request->nama,
                'nik' => $request->nik,
                'email' => $request->email,
                'telepon' => $request->telepon,
                'tanggal_lahir' => $request->tanggal_lahir,
                'tempat_lahir' => $request->tempat_lahir,
                'jenis_kelamin' => $request->jenis_kelamin,
                'warga_negara' => $request->warga_negara,
                'pendidikan' => $request->pendidikan,
                'alamat' => $request->alamat,
                'kode_pos' => $request->kode_pos,
                'nama_sekolah' => $request->nama_sekolah,
                'program_id' => $request->program_id,
                'status' => 'active',
            ]);

            Log::info('Peserta created from APL', [
                'peserta_id' => $peserta->id,
                'user_id' => $request->user_id
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Peserta berhasil dibuat',
                'peserta_id' => $peserta->id,
                'data' => $peserta
            ], 201);

        } catch (\Exception $e) {
            Log::error('Error storing peserta from APL', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan pada server. Silakan coba lagi.'
            ], 500);
        }
    }

    /**
     * Get peserta data by email (for verification)
     * GET /api/peserta/check-email
     */
    public function checkByEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email'
        ]);

        $peserta = Peserta::where('email', $request->email)->first();

        if (!$peserta) {
            return response()->json([
                'success' => false,
                'message' => 'Peserta tidak ditemukan',
                'exists' => false
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Peserta ditemukan',
            'exists' => true,
            'peserta_id' => $peserta->id,
            'data' => $peserta
        ], 200);
    }

    /**
     * Get peserta data by NIK (for verification)
     * GET /api/peserta/check-nik
     */
    public function checkByNik(Request $request)
    {
        $request->validate([
            'nik' => 'required|string'
        ]);

        $peserta = Peserta::where('nik', $request->nik)->first();

        if (!$peserta) {
            return response()->json([
                'success' => false,
                'message' => 'Peserta tidak ditemukan',
                'exists' => false
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Peserta ditemukan',
            'exists' => true,
            'peserta_id' => $peserta->id,
            'data' => $peserta
        ], 200);
    }
}
