<?php

namespace App\Http\Controllers;

use App\Models\Certificate;
use Illuminate\Http\Request;
// use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Barryvdh\DomPDF\Facade\Pdf;

class CertificateController extends Controller
{
    /**
     * Preview HTML sertifikat 1 file (depan + belakang)
     */
    public function preview($id)
    {
        $cert = Certificate::with(['participant', 'schema', 'units'])
            ->findOrFail($id);

        // Generate QR inline (base64)
        // $qr = base64_encode(
        //     QrCode::format('png')
        //         ->size(200)
        //         ->generate(route('certificate.verify', $cert->id))
        // );

        // return view('certificates.sertif-dummy', compact('cert', 'qr'));
        return view('certificates.sertif-dummy', compact('cert'));
    }

    /**
     * Generate PDF sertifikat (depan + belakang dalam 1 file)
     */
    public function pdf($id)
    {
        $cert = Certificate::with(['participant', 'schema', 'units'])
            ->findOrFail($id);

        // QR inline base64
        // $qr = base64_encode(
        //     QrCode::format('png')
        //         ->size(200)
        //         ->generate(route('certificate.verify', $cert->id))
        // );

        $pdf = Pdf::loadView('certificates.sertif-dummy', [
            'cert' => $cert,
            // 'qr'   => $qr
        ]);

        $pdf->setPaper('A4', 'portrait');

        return $pdf->stream("sertifikat-{$cert->certificate_number}.pdf");
    }

    /**
     * Halaman verifikasi QR
     */
    public function verify($id)
    {
        $cert = Certificate::with(['participant', 'schema'])->findOrFail($id);

        return view('certificates.verify', compact('cert'));
    }
}
