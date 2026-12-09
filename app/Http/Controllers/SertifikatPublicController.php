<?php

namespace App\Http\Controllers;

use App\Services\SertifikatService;
use Illuminate\Http\Request;

class SertifikatPublicController extends Controller
{
    protected $sertifikatService;

    public function __construct(SertifikatService $sertifikatService)
    {
        $this->sertifikatService = $sertifikatService;
    }

    /**
     * Halaman pencarian sertifikat publik
     */
    public function search(Request $request)
    {
        $sertifikats = null;
        $kriteriaKosong = false;

        if ($request->has('search')) {
            // Hanya nomor sertifikat (exact) atau NIK (exact); pencarian nama tidak didukung lagi.
            $params = [
                'no_sertifikat' => $request->input('no_sertifikat'),
                'nik' => $request->input('nik'),
            ];

            $kriteriaKosong = ! $this->adaKriteria($params['no_sertifikat'])
                && ! $this->adaKriteria($params['nik']);

            $sertifikats = $this->sertifikatService->searchSertifikat($params);
        }

        return view('certificates.search', compact('sertifikats', 'kriteriaKosong'));
    }

    private function adaKriteria($nilai): bool
    {
        return is_string($nilai) && trim($nilai) !== '';
    }

    /**
     * Validasi sertifikat menggunakan UUID (dari QR code)
     */
    public function validasi($uuid)
    {
        $sertifikat = $this->sertifikatService->validateAnySertifikat($uuid);

        if (!$sertifikat) {
            return view('certificates.validasi', [
                'valid' => false,
                'message' => 'Sertifikat tidak ditemukan atau tidak valid.'
            ]);
        }

        // Ambil data lengkap
        $data = $this->sertifikatService->getSertifikatDataByModel($sertifikat);

        return view('certificates.validasi', array_merge($data, [
            'valid' => true,
            'message' => 'Sertifikat valid dan terdaftar.'
        ]));
    }

    /**
     * Halaman scanner QR code (menggunakan kamera)
     */
    public function scanner()
    {
        return view('certificates.scanner');
    }

    /**
     * API endpoint untuk validasi (untuk scanner)
     */
    public function validateApi($uuid)
    {
        $sertifikat = $this->sertifikatService->validateAnySertifikat($uuid);

        if (!$sertifikat) {
            return response()->json([
                'valid' => false,
                'message' => 'Sertifikat tidak ditemukan.'
            ], 404);
        }

        return response()->json([
            'valid' => true,
            'message' => 'Sertifikat valid.',
            'data' => [
                'no_sertifikat' => $sertifikat->no_sertifikat,
                'nama_peserta' => $sertifikat->peserta->nama,
                'program' => $sertifikat->program?->title,
                'schema' => $sertifikat->schema?->judul,
                'tanggal_terbit' => $sertifikat->tanggal_terbit->format('d F Y'),
            ]
        ]);
    }
}
