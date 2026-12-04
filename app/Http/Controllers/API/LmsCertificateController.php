<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\SertifikatService;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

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

    /**
     * Create a new certificate from LMS course completion
     * 
     * POST /api/lms/certificates
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'email' => 'required|email',
            'course_title' => 'required|string',
            'nik' => 'nullable|string',
            'telepon' => 'nullable|string',
            'tanggal_lahir' => 'nullable|date',
            'tempat_lahir' => 'nullable|string',
            'jenis_kelamin' => 'nullable|in:Laki-Laki,Perempuan',
            'predikat' => 'nullable|string',
            'predikat_en' => 'nullable|string',
            'schema_id' => 'nullable|exists:schemas,id',
        ]);

        try {
            // Find or create Peserta based on email
            $peserta = Peserta::firstOrCreate(
                ['email' => $validated['email']],
                [
                    'nama' => $validated['nama'],
                    'nik' => $validated['nik'] ?? null,
                    'telepon' => $validated['telepon'] ?? null,
                    'tanggal_lahir' => $validated['tanggal_lahir'] ?? null,
                    'tempat_lahir' => $validated['tempat_lahir'] ?? null,
                    'jenis_kelamin' => $validated['jenis_kelamin'] ?? null,
                    'alamat' => '-', // Required field, default placeholder
                    'status' => 'active',
                ]
            );

            // Find Program by title or create a simple one for LMS courses
            $program = Program::firstOrCreate(
                ['title' => $validated['course_title']],
                [
                    'link' => \Str::slug($validated['course_title']),
                    'content' => 'Course from LMS: ' . $validated['course_title'],
                    'status' => 'publish',
                ]
            );

            // Use default schema or specified one
            $schemaId = $validated['schema_id'] ?? $this->getDefaultLmsSchema();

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

            return response()->json([
                'success' => true,
                'message' => 'Certificate created and published successfully.',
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
            ], 201);

        } catch (\Exception $e) {
            \Log::error('LMS Certificate API Error: ' . $e->getMessage(), [
                'request' => $request->all(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat sertifikat. Silakan coba lagi atau hubungi admin.',
            ], 500);
        }
    }

    /**
     * Get or create default LMS schema
     */
    private function getDefaultLmsSchema(): int
    {
        $schema = Schema::firstOrCreate(
            ['judul' => 'LMS Course Completion'],
            [
                'kode' => 'LMS-001',
                'status' => 'aktif',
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
