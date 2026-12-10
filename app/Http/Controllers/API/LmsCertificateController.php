<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\SertifikatService;
use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * API Controller for LMS Certificate Integration
 * 
 * This controller handles certificate creation requests from LMS
 * when a user completes a course.
 */
class LmsCertificateController extends Controller
{
    protected SertifikatService $sertifikatService;

    public function __construct(SertifikatService $sertifikatService)
    {
        $this->sertifikatService = $sertifikatService;
    }

    /** Lama (detik) retry menunggu request pertama untuk peserta + kursus yang sama selesai. */
    private const LOCK_WAIT_SECONDS = 2;

    /** Nilai jenis_kelamin dari LMS dipetakan ke enum kolom pesertas.jenis_kelamin (L/P). */
    private const JENIS_KELAMIN = [
        'Laki-Laki' => 'L',
        'Perempuan' => 'P',
        'L' => 'L',
        'P' => 'P',
    ];

    /**
     * Create a new certificate from LMS course completion
     *
     * POST /api/lms/certificates
     *
     * Idempoten per peserta + program: bila sertifikat terbit untuk keduanya sudah ada (mis. LMS
     * mengulang request karena timeout), sertifikat itu dikembalikan dengan 200 dan tidak ada nomor
     * baru yang terpakai. Program dicari lewat course_id (programs.lms_course_id) bila dikirim.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'email' => 'required|email',
            'course_title' => 'required|string',
            'course_id' => 'nullable|integer|min:1|max:2147483647',
            'nik' => 'nullable|string',
            'telepon' => 'nullable|string',
            'tanggal_lahir' => 'nullable|date',
            'tempat_lahir' => 'nullable|string',
            'jenis_kelamin' => 'nullable|in:Laki-Laki,Perempuan,L,P',
            'predikat' => 'nullable|string',
            'predikat_en' => 'nullable|string',
            'schema_id' => 'nullable|exists:schemas,id',
            // Kode skema bersama dengan LSP (schemas.nomor); didahulukan daripada schema_id.
            'kode_skema' => ['nullable', 'string', 'max:255', Rule::exists('schemas', 'nomor')->whereNull('deleted_at')],
        ]);

        // Retry LMS bisa datang saat request pertama masih berjalan. Kunci per email + kursus membuatnya
        // menunggu, lalu menemukan sertifikat yang sudah terbit alih-alih membuat yang kedua.
        $kunci = Cache::lock('lms-sertifikat:'.sha1(Str::lower($validated['email']).'|'.($validated['course_id'] ?? Str::lower($validated['course_title']))), 30);

        try {
            $kunci->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return response()->json([
                'success' => false,
                'message' => 'Permintaan untuk peserta dan kursus ini sedang diproses. Silakan coba lagi sebentar lagi.',
            ], 503);
        }

        try {
            // Satu transaksi: bila terbit gagal, peserta/program/draft yang baru dibuat ikut batal,
            // sehingga retry mulai dari bersih dan tidak meninggalkan draft yatim.
            [$sertifikat, $peserta, $program, $baru] = DB::transaction(function () use ($validated) {
                $program = $this->cariAtauBuatProgram($validated['course_title'], $validated['course_id'] ?? null);

                // Find Peserta based on email
                $peserta = Peserta::where('email', $validated['email'])->first();

                // S1: sertifikat terbit untuk peserta + program yang sama dikembalikan, bukan dibuat lagi.
                $ada = $peserta
                    ? ESertif::where('peserta_id', $peserta->id)
                        ->where('program_id', $program->id)
                        ->where('status', 'published')
                        ->orderBy('id')
                        ->first()
                    : null;

                if ($ada) {
                    return [$ada, $peserta, $program, false];
                }

                // Program yang dihapus admin tidak dihidupkan lagi dan tidak dipakai untuk sertifikat baru.
                // Diperiksa sebelum peserta dibuat supaya permintaan yang ditolak tidak meninggalkan data.
                if ($program->trashed()) {
                    return [null, null, $program, false];
                }

                // Create Peserta if not exists
                $peserta ??= Peserta::create([
                    'email' => $validated['email'],
                    'nama' => $validated['nama'],
                    'nik' => $validated['nik'] ?? null,
                    'telepon' => $validated['telepon'] ?? null,
                    'tanggal_lahir' => $validated['tanggal_lahir'] ?? null,
                    'tempat_lahir' => $validated['tempat_lahir'] ?? null,
                    'jenis_kelamin' => self::JENIS_KELAMIN[$validated['jenis_kelamin'] ?? ''] ?? null,
                    'alamat' => '-', // Required field, default placeholder
                    'status' => 'active',
                ]);

                // Use default schema or specified one
                $schemaId = isset($validated['kode_skema'])
                    ? Schema::where('nomor', $validated['kode_skema'])->orderBy('id')->value('id')
                    : ($validated['schema_id'] ?? $this->getDefaultLmsSchema());

                // Create certificate as draft first
                $sertifikat = $this->sertifikatService->createSertifikat([
                    'peserta_id' => $peserta->id,
                    'program_id' => $program->id,
                    'schema_id' => $schemaId,
                    'predikat' => $validated['predikat'] ?? 'LULUS',
                    'predikat_en' => $validated['predikat_en'] ?? 'PASSED',
                ]);

                // Auto-publish the certificate
                $this->sertifikatService->publishSertifikat($sertifikat->id);

                // Refresh to get updated data
                $sertifikat->refresh();

                return [$sertifikat, $peserta, $program, true];
            });
        } catch (\Exception $e) {
            \Log::error('LMS Certificate API Error: ' . $e->getMessage(), [
                'request' => $request->all(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat sertifikat. Silakan coba lagi atau hubungi admin.',
            ], 500);
        } finally {
            $kunci->release();
        }

        if ($sertifikat === null) {
            \Log::warning('LMS Certificate API: program kursus sudah dihapus admin, sertifikat tidak diterbitkan', [
                'program_id' => $program->id,
                'lms_course_id' => $validated['course_id'] ?? null,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Program untuk kursus ini sudah dihapus admin sehingga sertifikat tidak dapat diterbitkan. Silakan hubungi admin.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $baru
                ? 'Certificate created and published successfully.'
                : 'Sertifikat untuk peserta dan program ini sudah pernah diterbitkan; sertifikat yang ada dikembalikan.',
            'data' => [
                'id' => $sertifikat->id,
                'no_sertifikat' => $sertifikat->no_sertifikat,
                'uuid' => $sertifikat->uuid,
                'tanggal_terbit' => $sertifikat->tanggal_terbit->format('Y-m-d'),
                'status' => $sertifikat->status,
                'validation_url' => url("/sertifikat/validasi/{$sertifikat->uuid}"),
                'peserta' => [
                    'id' => $peserta->id,
                    'nama' => $peserta->nama,
                    'email' => $peserta->email,
                ],
                'program' => [
                    'id' => $program->id,
                    'title' => $program->title,
                ],
            ],
        ], $baru ? 201 : 200);
    }

    /**
     * Program untuk kursus LMS. Dicari lewat lms_course_id bila course_id dikirim (judul bisa diganti
     * admin), lalu lewat judul untuk program lama/LMS yang belum mengirim course_id. Program yang sudah
     * di-soft-delete admin ikut dicari (yang aktif didahulukan) supaya tidak dibuat ulang dan bentrok di
     * kolom link yang unik; pemanggil yang memutuskan nasibnya. Dibuat baru hanya bila belum ada sama sekali.
     */
    private function cariAtauBuatProgram(string $judul, ?int $courseId): Program
    {
        $pencarian = [];

        if ($courseId !== null) {
            $pencarian[] = Program::withTrashed()->where('lms_course_id', $courseId);
        }

        $berdasarkanJudul = Program::withTrashed()->where('title', $judul);
        if ($courseId !== null) {
            // Program yang sudah terhubung ke kursus LMS lain bukan program ini.
            $berdasarkanJudul->whereNull('lms_course_id');
        }
        $pencarian[] = $berdasarkanJudul;

        foreach ($pencarian as $query) {
            $program = $query->orderByRaw('deleted_at IS NOT NULL')->orderBy('id')->first();

            if ($program) {
                return $program;
            }
        }

        // Slug diisi eksplisit dari link unik: Sluggable mengabaikan program terhapus sehingga slug
        // dari judul bisa sama dengan slug program yang di-soft-delete dan melanggar kolom unik.
        $link = $this->linkUnik($judul);

        return Program::create([
            'title' => $judul,
            'link' => $link,
            'slug' => $link,
            'content' => 'Course from LMS: ' . $judul,
            'status' => 'publish',
            'lms_course_id' => $courseId,
        ]);
    }

    /**
     * Link/slug yang belum dipakai program mana pun (termasuk yang di-soft-delete): tambahkan -2, -3, dst.
     */
    private function linkUnik(string $judul): string
    {
        $dasar = Str::slug($judul);
        if ($dasar === '') {
            $dasar = 'kursus-lms';
        }

        $kandidat = $dasar;
        $akhiran = 2;

        while (Program::withTrashed()->where(fn ($q) => $q->where('link', $kandidat)->orWhere('slug', $kandidat))->exists()) {
            $kandidat = $dasar . '-' . $akhiran++;
        }

        return $kandidat;
    }

    /**
     * Get or create default LMS schema
     */
    private function getDefaultLmsSchema(): int
    {
        // jenis dan nomor wajib terisi (kolom NOT NULL), status hanya boleh active/inactive.
        $schema = Schema::firstOrCreate(
            ['judul' => 'LMS Course Completion'],
            [
                'jenis' => 'LMS',
                'nomor' => 'LMS-001',
                'status' => 'active',
            ]
        );

        return $schema->id;
    }

    /**
     * Validate certificate by UUID (PUBLIC endpoint)
     * 
     * GET /api/lms/certificates/validate/{uuid}
     */
    public function validateCertificate(string $uuid): JsonResponse
    {
        $sertifikat = $this->sertifikatService->validateSertifikat($uuid);

        if (!$sertifikat) {
            return response()->json([
                'valid' => false,
                'message' => 'Certificate not found or invalid.',
            ], 404);
        }

        return response()->json([
            'valid' => true,
            'message' => 'Certificate is valid.',
            'data' => [
                'no_sertifikat' => $sertifikat->no_sertifikat,
                'tanggal_terbit' => $sertifikat->tanggal_terbit->format('d F Y'),
                'peserta' => [
                    'nama' => $sertifikat->peserta->nama,
                ],
                'program' => [
                    'title' => $sertifikat->program->title,
                ],
            ],
        ]);
    }

    /**
     * Get certificates by email
     * 
     * GET /api/lms/certificates/by-email?email=xxx
     */
    public function byEmail(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $peserta = Peserta::where('email', $request->email)->first();

        if (!$peserta) {
            return response()->json([
                'success' => true,
                'data' => [],
                'message' => 'No certificates found for this email.',
            ]);
        }

        $sertifikats = \App\Models\ESertif::where('peserta_id', $peserta->id)
            ->where('status', 'published')
            ->with(['program', 'schema'])
            ->orderBy('tanggal_terbit', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $sertifikats->map(function ($s) {
                return [
                    'id' => $s->id,
                    'no_sertifikat' => $s->no_sertifikat,
                    'uuid' => $s->uuid,
                    'tanggal_terbit' => $s->tanggal_terbit->format('Y-m-d'),
                    'validation_url' => url("/sertifikat/validasi/{$s->uuid}"),
                    'program' => [
                        'title' => $s->program->title ?? 'N/A',
                    ],
                ];
            }),
        ]);
    }
}
