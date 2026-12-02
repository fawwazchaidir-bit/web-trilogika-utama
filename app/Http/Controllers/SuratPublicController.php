<?php

namespace App\Http\Controllers;

use App\Services\SuratService;
use Illuminate\Http\Request;

class SuratPublicController extends Controller
{
    protected $suratService;

    public function __construct(SuratService $suratService)
    {
        $this->suratService = $suratService;
    }

    /**
     * Halaman verifikasi surat (dari QR Code)
     */
    public function verify($uuid)
    {
        $surat = $this->suratService->validateSurat($uuid);

        if (!$surat) {
            return view('surat.verify', [
                'valid' => false,
                'message' => 'Surat tidak ditemukan atau tidak valid.',
                'surat' => null,
            ]);
        }

        // Get full data for display (similar to PDF generation)
        $data = $this->suratService->getSuratData($surat->id);
        
        return view('surat.verify', array_merge([
            'valid' => true,
            'message' => 'Surat ini VALID dan dapat dipertanggungjawabkan.',
        ], $data));
    }

    /**
     * Render surat sebagai PDF (untuk PDF.js)
     */
    public function renderPDF($uuid)
    {
        $surat = $this->suratService->validateSurat($uuid);

        if (!$surat) {
            abort(404);
        }

        $pdfContent = $this->suratService->getPDFContent($surat->id);

        return response($pdfContent)
            ->header('Content-Type', 'application/pdf')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * API endpoint untuk validasi (bisa dipakai untuk scanner)
     */
    public function verifyApi($uuid)
    {
        $surat = $this->suratService->validateSurat($uuid);

        if (!$surat) {
            return response()->json([
                'valid' => false,
                'message' => 'Surat tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'valid' => true,
            'message' => 'Surat valid.',
            'data' => [
                'nomor_surat' => $surat->nomor_surat,
                'perihal' => $surat->perihal,
                'tanggal_surat' => $surat->tanggal_surat->format('d F Y'),
                'tujuan' => $surat->tujuan_nama,
                'penandatangan' => $surat->penandatangan_nama,
            ]
        ]);
    }
}
