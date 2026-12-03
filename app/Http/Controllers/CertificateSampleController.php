<?php

namespace App\Http\Controllers;

/**
 * Halaman contoh sertifikat (/sertif-dummy) dengan data contoh in-memory.
 */
class CertificateSampleController extends Controller
{
    public function dummy()
    {
        // View ini membutuhkan data sertifikat; sebelumnya tidak ada data yang dikirim
        // sehingga selalu "Undefined variable $esertif" (500). Pakai data contoh in-memory
        // (tanpa database) berstatus draft.
        $esertif = (object) [
            'status' => 'draft',
            'no_sertifikat' => '000/TRI/CONTOH',
            'tanggal_terbit' => now(),
            'qr_code_path' => null,
            'peserta' => (object) ['nama' => 'Nama Peserta Contoh'],
            'program' => (object) ['title' => 'Nama Program Contoh'],
        ];

        return view('certificates.sertif-dummy', [
            'esertif' => $esertif,
            'schedule' => (object) ['start_time' => now(), 'end_time' => now()],
            'unit_kompetensis' => collect([
                (object) ['kode' => 'X.000000.001.01', 'judul' => 'Unit Kompetensi Contoh'],
            ]),
            'lembaga' => 'TRILOGIKA EDUTAMA',
            'hasil' => 'KOMPETEN',
            'hasil_en' => 'COMPETENT',
            'gelar_non_akademik' => null,
            'acuan_skkni' => 'SKKNI Contoh',
            'total_jpl' => 8,
        ]);
    }
}
