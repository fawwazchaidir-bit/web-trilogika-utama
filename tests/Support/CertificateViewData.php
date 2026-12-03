<?php

namespace Tests\Support;

/**
 * Data uji in-memory (tanpa database) untuk merender view sertifikat.
 */
class CertificateViewData
{
    /** Seluruh view sertifikat HTML yang dulu mendeklarasikan imgPath() di dalam Blade. */
    public const VIEWS = [
        'certificates.sertif-dummy',
        'certificates.sertif-preview',
        'certificates.sertif-kompetensi-preview',
        'certificates.sertif-template',
    ];

    public static function make(bool $isPdf = false): array
    {
        $units = collect([
            (object) ['kode' => 'J.620100.001.01', 'judul' => 'Menerapkan Dasar Pemrograman', 'judul_en' => 'Applying Basic Programming', 'jpl' => 8],
            (object) ['kode' => 'J.620100.002.01', 'judul' => 'Mengelola Basis Data', 'judul_en' => 'Managing Databases', 'jpl' => 16],
        ]);

        $esertif = (object) [
            'status' => 'draft',
            'no_sertifikat' => '001/TRI/2026',
            'tanggal_terbit' => '2026-03-15',
            // Kosong: view yang punya cabang QR menampilkan "DRAFT". sertif-template tidak punya
            // cabang itu dan memanggil path('storage/'); aman karena is_file() menolak direktori.
            'qr_code_path' => null,
            'peserta' => (object) ['nama' => 'Budi Santoso', 'foto' => null],
            'program' => (object) [
                'title' => 'Junior Web Developer',
                'start_date' => '2026-03-01',
                'end_date' => '2026-03-05',
            ],
            'schema' => (object) ['judul' => 'Junior Web Developer', 'use_jpl' => true],
        ];

        return [
            'esertif' => $esertif,
            'sertifikat' => $esertif,
            'unit_kompetensis' => $units,
            'schedule' => (object) ['start_time' => '2026-03-01', 'end_time' => '2026-03-05'],
            'lembaga' => 'TRILOGIKA EDUTAMA',
            'direktur_nama' => 'Fawwaz Chaidir, S.Psi.',
            'pejabat_nama' => 'Nama Pejabat',
            'pejabat_instansi' => 'Instansi Pejabat',
            'hasil' => 'KOMPETEN',
            'hasil_en' => 'COMPETENT',
            'gelar_non_akademik' => 'Junior Web Developer (JWD)',
            'acuan_skkni' => 'SKKNI Nomor 126 Tahun 2023',
            'total_jpl' => 24,
            'is_pdf' => $isPdf,
        ];
    }
}
