<?php

namespace App\Services;

use App\Models\ESertif;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Carbon\Carbon;
use Spipu\Html2Pdf\Html2Pdf;
use App\Models\ProgramSchedule;

class SertifikatService
{
    public function generateNomorSertifikat($schemaId = null)
    {
        if ($schemaId) {
            return $this->generateNomorSertifikatBySchema($schemaId);
        }

        // Fallback ke format lama
        return $this->generateNomorSertifikatLegacy();
    }

    /**
     * Generate nomor sertifikat berdasarkan konfigurasi Schema
     * Format: No. XXX/[KODE_SCHEMA]/[BULAN_ROMAWI]/[TAHUN]
     * MUST be called within DB::transaction with row lock
     */
    private function generateNomorSertifikatBySchemaLocked($schemaId)
    {
        $schema = Schema::findOrFail($schemaId);

        // Jika schema tidak punya kode, fallback ke format lama
        if (empty($schema->kode_sertifikat)) {
            return $this->generateNomorSertifikatLegacyLocked();
        }

        $month = $this->toRomanMonth(Carbon::now()->month);
        $year = Carbon::now()->year;
        $kodeSertifikat = $schema->kode_sertifikat;

        // Pattern untuk mencari semua sertifikat dengan kode schema yang sama
        $pattern = "%/{$kodeSertifikat}/{$month}/{$year}";

        // Ambil nomor terakhir untuk schema ini dengan LOCK
        // Cari dari SEMUA sertifikat yang punya format sama (bukan hanya by schema_id)
        $lastSertif = ESertif::where('no_sertifikat', 'LIKE', $pattern)
            ->whereNotNull('no_sertifikat')
            ->lockForUpdate()
            ->get();

        $maxNumber = $schema->nomor_sertifikat_start ?? 1;
        $maxNumber = $maxNumber - 1; // Akan di +1 nanti

        // Cari nomor tertinggi dari semua sertifikat yang match
        foreach ($lastSertif as $sertif) {
            if (preg_match('/No\.\s*(\d+)/', $sertif->no_sertifikat, $matches)) {
                $currentNumber = (int) $matches[1];
                if ($currentNumber > $maxNumber) {
                    $maxNumber = $currentNumber;
                }
            }
        }

        // Generate nomor baru
        $newNumber = $maxNumber + 1;
        $paddedNumber = str_pad($newNumber, 3, '0', STR_PAD_LEFT);
        $nomorSertifikat = "No. {$paddedNumber}/{$kodeSertifikat}/{$month}/{$year}";

        // Double-check: pastikan nomor belum ada (collision check)
        $exists = ESertif::where('no_sertifikat', $nomorSertifikat)->exists();
        if ($exists) {
            // Jika sudah ada, cari nomor berikutnya yang available
            $newNumber++;
            $paddedNumber = str_pad($newNumber, 3, '0', STR_PAD_LEFT);
            $nomorSertifikat = "No. {$paddedNumber}/{$kodeSertifikat}/{$month}/{$year}";

            // Retry sampai dapat nomor yang unik (max 10 attempts)
            $attempts = 0;
            while (ESertif::where('no_sertifikat', $nomorSertifikat)->exists() && $attempts < 10) {
                $newNumber++;
                $paddedNumber = str_pad($newNumber, 3, '0', STR_PAD_LEFT);
                $nomorSertifikat = "No. {$paddedNumber}/{$kodeSertifikat}/{$month}/{$year}";
                $attempts++;
            }
        }

        return $nomorSertifikat;
    }

    /**
     * Convert month number to Roman numeral
     */
    private function toRomanMonth($month)
    {
        $romans = [
            'I',
            'II',
            'III',
            'IV',
            'V',
            'VI',
            'VII',
            'VIII',
            'IX',
            'X',
            'XI',
            'XII'
        ];
        return $romans[$month - 1];
    }

    /**
     * Generate nomor sertifikat format lama (legacy)
     * Format: SERTIF-YYYY-XXXXX
     * MUST be called within DB::transaction with row lock
     */
    private function generateNomorSertifikatLegacyLocked()
    {
        $year = Carbon::now()->format('Y');
        $prefix = "SERTIF-{$year}-";

        // Ambil nomor terakhir di tahun ini dengan LOCK
        $lastSertif = ESertif::where('no_sertifikat', 'LIKE', "{$prefix}%")
            ->lockForUpdate()
            ->orderBy('no_sertifikat', 'desc')
            ->first();

        if ($lastSertif) {
            $lastNumber = (int) substr($lastSertif->no_sertifikat, -5);
            $newNumber = $lastNumber + 1;
        } else {
            $newNumber = 1;
        }

        return $prefix . str_pad($newNumber, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Generate UUID unik untuk validasi
     */
    public function generateUUID()
    {
        return (string) Str::uuid();
    }

    /**
     * Generate QR Code dan simpan sebagai file
     */
    public function generateQRCode($uuid)
    {
        $url = url("/sertifikat/validasi/{$uuid}");
        $filename = $uuid . '.png';
        $path = 'qrcodes/' . $filename;

        Storage::disk('public')->makeDirectory('qrcodes');

        // Prefer explicit PNG generation using the QR library (GD writer).
        // This avoids relying on ImageMagick/SVG rasterization and keeps behavior
        // consistent across environments that have GD available.
        $qrBuilder = QrCode::format('png')
            ->size(250)
            ->margin(1)
            ->errorCorrection('M');

        if (method_exists(QrCode::class, 'writer')) {
            try {
                $qrBuilder = $qrBuilder->writer('gd');
            } catch (\Throwable $e) {
                \Log::info('QrCode writer(gd) not available or failed: ' . $e->getMessage());
            }
        }

        $png = $qrBuilder->generate($url);

        Storage::disk('public')->put($path, $png);
        return $path;
    }

    /**
     * Buat sertifikat baru (Draft)
     */
    public function createSertifikat(array $data)
    {
        $peserta = Peserta::findOrFail($data['peserta_id']);
        $program = Program::findOrFail($data['program_id']);
        $schema = Schema::findOrFail($data['schema_id']);

        // Draft: No UUID, No QR, No Number yet (or maybe temporary number?)
        // Requirement: UUID is null.

        $sertifikat = ESertif::create([
            'peserta_id' => $peserta->id,
            'program_id' => $program->id,
            'program_schedule_id' => $data['program_schedule_id'] ?? null,
            'schema_id' => $schema->id,
            'status' => 'draft',
            'predikat' => $data['predikat'] ?? null,
            'predikat_en' => $data['predikat_en'] ?? null,
            // 'tanggal_terbit' is null for draft
        ]);

        return $sertifikat;
    }

    /**
     * Publish sertifikat: Generate Number, UUID, QR Code
     * Uses DB transaction and row locking to prevent duplicate numbers
     */
    public function publishSertifikat($id)
    {
        return \DB::transaction(function () use ($id) {
            // Lock row untuk mencegah race condition (double-click, concurrent publish)
            $sertifikat = ESertif::lockForUpdate()->findOrFail($id);

            // Double-check: jangan proses jika sudah published
            if ($sertifikat->status !== 'draft') {
                return $sertifikat;
            }

            // Generate inside transaction with lock
            $nomorSertifikat = $this->generateNomorSertifikatBySchemaLocked($sertifikat->schema_id);
            $uuid = $this->generateUUID();
            $qrCodePath = $this->generateQRCode($uuid);

            $sertifikat->update([
                'no_sertifikat' => $nomorSertifikat,
                'tanggal_terbit' => Carbon::now(),
                'uuid' => $uuid,
                'qr_code_path' => $qrCodePath,
                'status' => 'published',
            ]);

            return $sertifikat;
        });
    }

    /**
     * Validasi sertifikat berdasarkan UUID
     */
    public function validateSertifikat($uuid)
    {
        return ESertif::where('uuid', $uuid)
            ->with(['peserta', 'program', 'schema'])
            ->first();
    }

    /**
     * Ambil data lengkap sertifikat untuk tampilan
     */
    public function getSertifikatData($id)
    {
        $sertifikat = ESertif::with(['peserta', 'program.schedules', 'programSchedule', 'schema.unitKompetensis'])->findOrFail($id);

        $program = $sertifikat->program;

        // Use Schedule dates if available
        if ($sertifikat->programSchedule) {
            $program->start_date = $sertifikat->programSchedule->start_time;
            $program->end_date = $sertifikat->programSchedule->end_time;
        }

        if ($sertifikat->schema && $sertifikat->schema->judul) {
            $program->title = $sertifikat->schema->judul;
        }

        $gelar_non_akademik = $sertifikat->schema->gelar_non_akademik ?? null;

        return [
            'sertifikat' => $sertifikat,
            'esertif' => $sertifikat,
            'peserta' => $sertifikat->peserta,
            'program' => $program,
            'programSchedule' => $sertifikat->programSchedule,
            'schema' => $sertifikat->schema,
            'unit_kompetensis' => $sertifikat->schema->unitKompetensis,

            'lembaga' => 'TRILOGIKA EDUTAMA',
            'direktur_nama' => 'Susanto, S.Kom',
            'direktur_nip' => '123456789',
            'hasil' => $sertifikat->predikat ?? 'KOMPETEN',
            'hasil_en' => $sertifikat->predikat_en ?? 'COMPETENT',

            'gelar_non_akademik' => $gelar_non_akademik,
            'acuan_skkni' => $sertifikat->schema->acuan_skkni ?? 'SKKNI Nomor 126 Tahun 2023',

            // 'total_jpl' => $sertifikat->schema->unitKompetensis->count() * 8,
            'total_jpl' => $sertifikat->schema->unitKompetensis->sum('jpl'),
            'qr_code_url' => Storage::url($sertifikat->qr_code_path),
            'qr_code_base64' => $this->qrToBase64($sertifikat->qr_code_path),
            'validation_url' => url("/sertifikat/validasi/{$sertifikat->uuid}"),
        ];
    }

    /**
     * Convert storage public file to base64 data URI.
     */
    private function qrToBase64($storagePath)
    {
        if (empty($storagePath))
            return '';

        if (!Storage::disk('public')->exists($storagePath)) {
            // Auto-regenerate QR jika belum ada di disk lokal dan filename berupa UUID
            $uuid = pathinfo($storagePath, PATHINFO_FILENAME);
            if (!empty($uuid) && \Illuminate\Support\Str::isUuid($uuid)) {
                try {
                    $this->generateQRCode($uuid);
                } catch (\Throwable $e) {
                    \Log::warning("Auto-regeneration of QR failed: " . $e->getMessage());
                }
            }
        }

        if (!Storage::disk('public')->exists($storagePath)) {
            \Log::error("QR file not found on disk public: {$storagePath}");
            return '';
        }

        $data = Storage::disk('public')->get($storagePath);
        $ext = strtolower(pathinfo($storagePath, PATHINFO_EXTENSION));

        // Detect SVG content either by extension or by inspecting the file bytes
        $isSvg = in_array($ext, ['svg', 'svgz']);
        if (!$isSvg) {
            $trim = ltrim($data);
            if (stripos($trim, '<svg') === 0 || (stripos($trim, '<?xml') === 0 && stripos($trim, '<svg') !== false)) {
                $isSvg = true;
            }
        }

        if ($isSvg) {
            // Prefer Imagick rasterization if available
            if (extension_loaded('imagick') && class_exists('\\Imagick')) {
                try {
                    $imagick = new \Imagick();
                    $imagick->readImageBlob($data);
                    $imagick->setBackgroundColor(new \ImagickPixel('transparent'));
                    $imagick->setImageFormat('png24');
                    $pngBlob = $imagick->getImageBlob();
                    return 'data:image/png;base64,' . base64_encode($pngBlob);
                } catch (\Throwable $e) {
                    \Log::warning('Imagick failed converting SVG: ' . $e->getMessage());
                }
            }

            // If Imagick is not available, try regenerating the QR as PNG using the QR library (prefer GD writer)
            try {
                $uuid = pathinfo($storagePath, PATHINFO_FILENAME);
                $url = url("/sertifikat/validasi/{$uuid}");

                $qrBuilder = QrCode::format('png')
                    ->size(250)
                    ->margin(1)
                    ->errorCorrection('M');

                if (method_exists(QrCode::class, 'writer')) {
                    try {
                        $qrBuilder = $qrBuilder->writer('gd');
                    } catch (\Throwable $e) {
                        \Log::info('QrCode writer(gd) not available or failed during regen: ' . $e->getMessage());
                    }
                }

                $png = $qrBuilder->generate($url);

                // If GD is available, re-encode via GD to ensure a valid PNG raster
                if (extension_loaded('gd')) {
                    try {
                        $im = @imagecreatefromstring($png);
                        if ($im !== false) {
                            ob_start();
                            // preserve alpha
                            imagesavealpha($im, true);
                            imagepng($im);
                            $pngBlob = ob_get_clean();
                            imagedestroy($im);
                            return 'data:image/png;base64,' . base64_encode($pngBlob);
                        }
                    } catch (\Throwable $e) {
                        \Log::warning('GD re-encoding of regenerated QR failed: ' . $e->getMessage());
                    }
                }

                // Fallback: use raw generated PNG bytes
                return 'data:image/png;base64,' . base64_encode($png);
            } catch (\Throwable $e) {
                \Log::warning('Failed regenerating QR PNG from SVG storage: ' . $e->getMessage());
            }

            // Fallback: return raw SVG data URI
            return 'data:image/svg+xml;base64,' . base64_encode($data);
        }

        $mime = 'image/png';
        if ($ext === 'jpg' || $ext === 'jpeg')
            $mime = 'image/jpeg';

        return 'data:' . $mime . ';base64,' . base64_encode($data);
    }

    /**
     * Convert image file path to base64 (filesystem path)
     */
    private function imageToBase64($path)
    {
        if (!file_exists($path)) {
            \Log::error("Image not found: {$path}");
            return '';
        }

        $type = pathinfo($path, PATHINFO_EXTENSION);
        $data = file_get_contents($path);
        return 'data:image/' . $type . ';base64,' . base64_encode($data);
    }

    /**
     * Generate PDF sertifikat
     */
    public function generatePDF($id)
    {

        $data = $this->getSertifikatData($id);
        $data['is_pdf'] = true;

        $html = view('certificates.sertif-pdf-spipu', $data)->render();

        // Bersihkan karakter invisible / zero-width unicode (Word Joiner, ZWSP, BOM, dll.) yang dapat memicu tanda ? pada font PDF
        $html = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{2060}\p{Cf}]/u', '', $html);

        // ambil nomor sertifikat
        $noSertifikat = $data['sertifikat']->no_sertifikat ?? 'unknown';

        // buat nama file dinamis
        $filename = 'sertifikat-' . $noSertifikat . '.pdf';

        $pdf = new Html2Pdf('P', 'A4', 'en');
        $pdf->setDefaultFont('helvetica');
        $pdf->writeHTML($html);

        // output sebagai string (S)
        $fileContent = $pdf->output($filename, 'S');

        return response($fileContent)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');

    }

    /**
     * Preview sertifikat di browser (HTML)
     */
    public function previewSertifikat($id)
    {
        $data = $this->getSertifikatData($id);
        $data['is_pdf'] = false;
        return view('certificates.sertif-preview', $data);
    }

    /**
     * Bulk create sertifikat untuk multiple peserta
     */
    public function bulkCreateSertifikat(array $pesertaIds, $programId, $schemaId)
    {
        $created = [];
        $errors = [];

        foreach ($pesertaIds as $pesertaId) {
            try {
                $sertifikat = $this->createSertifikat([
                    'peserta_id' => $pesertaId,
                    'program_id' => $programId,
                    'schema_id' => $schemaId,
                    'tanggal_terbit' => Carbon::now(),
                ]);

                $created[] = $sertifikat;
            } catch (\Exception $e) {
                \Log::error('Gagal membuat sertifikat massal', ['peserta_id' => $pesertaId, 'program_id' => $programId, 'error' => $e->getMessage()]);
                $errors[] = ['peserta_id' => $pesertaId, 'error' => 'Gagal membuat sertifikat.'];
            }
        }

        return ['created' => $created, 'errors' => $errors, 'total' => count($created), 'failed' => count($errors)];
    }

    /**
     * Search sertifikat (untuk publik)
     */
    /**
     * Pencarian sertifikat PUBLIK (tanpa login).
     *
     * Aturan keamanan (data pribadi, UU PDP):
     * - wajib minimal satu kriteria spesifik: nomor sertifikat (exact) ATAU NIK (exact);
     *   tanpa itu hasil kosong (mencegah scraping daftar peserta).
     * - hanya sertifikat berstatus 'published' (draft belum di-ACC super-admin).
     * - tidak ada pencarian LIKE pada nama; parameter 'nama_peserta' sengaja diabaikan.
     * - hanya kolom yang dibutuhkan tampilan yang dimuat (NIK tidak ikut dimuat).
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function searchSertifikat(array $params)
    {
        $noSertifikat = $this->normalisasiKriteria($params['no_sertifikat'] ?? null);
        $nik = $this->normalisasiKriteria($params['nik'] ?? null);

        if ($noSertifikat === null && $nik === null) {
            return ESertif::query()->whereRaw('1 = 0')->paginate(10);
        }

        return ESertif::with(['peserta:id,nama', 'program:id,title'])
            ->where('status', 'published')
            ->when($noSertifikat !== null, fn ($q) => $q->where('no_sertifikat', $noSertifikat))
            ->when($nik !== null, fn ($q) => $q->whereHas('peserta', fn ($p) => $p->where('nik', $nik)))
            ->orderBy('tanggal_terbit', 'desc')
            ->paginate(10);
    }

    /**
     * Kriteria pencarian harus string non-kosong (array/objek dari query string diabaikan).
     */
    private function normalisasiKriteria($nilai): ?string
    {
        if (! is_string($nilai)) {
            return null;
        }

        $nilai = trim($nilai);

        if ($nilai === '' || mb_strlen($nilai) > 100) {
            return null;
        }

        return $nilai;
    }

    // =========================================================================
    // SERTIFIKAT KOMPETENSI
    // =========================================================================

    /**
     * Generate Nomor Sertifikat Kompetensi
     * Format: No. XXX/TE-SKOM/002/I/2026
     * Mulai dari 084
     * HARUS dipanggil dalam DB::transaction dengan lock
     */
    private function generateNomorSertifikatKompetensiLocked($schemaId)
    {
        $schema = Schema::findOrFail($schemaId);
        
        $month = $this->toRomanMonth(Carbon::now()->month);
        $year = Carbon::now()->year;
        
        // Default fallback if schema code is empty
        $kodeSertifikat = $schema->kode_sertifikat ?? "TE-SKOM/002";
        
        $suffix = "/{$kodeSertifikat}/{$month}/{$year}";
        $pattern = "%/{$kodeSertifikat}/{$month}/{$year}";

        // Lock semua record yang sesuai pattern untuk mencegah race condition
        $allSertifikats = \App\Models\SertifikatKompetensi::where('no_sertifikat', 'LIKE', $pattern)
            ->whereNotNull('no_sertifikat')
            ->lockForUpdate()
            ->pluck('no_sertifikat');

        // Default start defined by user or schema
        $maxNumber = $schema->nomor_sertifikat_start ?? 1;
        $maxNumber = $maxNumber - 1; // Akan di +1 nanti

        // Cari nomor tertinggi dari SEMUA sertifikat yang sudah ada
        foreach ($allSertifikats as $noSertif) {
            if (preg_match('/No\.\s*(\d+)\//', $noSertif, $matches)) {
                $currentNumber = (int) $matches[1];
                if ($currentNumber > $maxNumber) {
                    $maxNumber = $currentNumber;
                }
            }
        }

        $nextNumber = $maxNumber + 1;
        $paddedNumber = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
        $nomorSertifikat = "No. {$paddedNumber}{$suffix}";
        
        // Double-check collision
        $exists = \App\Models\SertifikatKompetensi::where('no_sertifikat', $nomorSertifikat)->exists();
        if ($exists) {
            $nextNumber++;
            $paddedNumber = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
            $nomorSertifikat = "No. {$paddedNumber}{$suffix}";
            
            $attempts = 0;
            while (\App\Models\SertifikatKompetensi::where('no_sertifikat', $nomorSertifikat)->exists() && $attempts < 10) {
                $nextNumber++;
                $paddedNumber = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
                $nomorSertifikat = "No. {$paddedNumber}{$suffix}";
                $attempts++;
            }
        }

        return $nomorSertifikat;
    }

    public function createSertifikatKompetensi(array $data)
    {
        $peserta = Peserta::findOrFail($data['peserta_id']);
        $program = Program::findOrFail($data['program_id']);
        $schema = Schema::findOrFail($data['schema_id']);

        $sertifikat = \App\Models\SertifikatKompetensi::create([
            'peserta_id' => $peserta->id,
            'program_id' => $program->id,
            'program_schedule_id' => $data['program_schedule_id'] ?? null,
            'schema_id' => $schema->id,
            'status' => 'draft',
            'predikat' => $data['predikat'] ?? null,
            'predikat_en' => $data['predikat_en'] ?? null,
        ]);

        return $sertifikat;
    }

    public function publishSertifikatKompetensi($id)
    {
        return \DB::transaction(function () use ($id) {
            // Lock row untuk mencegah race condition (double-click, dll)
            $sertifikat = \App\Models\SertifikatKompetensi::lockForUpdate()
                ->findOrFail($id);

            // Double-check: jangan proses jika sudah published
            if ($sertifikat->status !== 'draft') {
                return $sertifikat;
            }

            $nomorSertifikat = $this->generateNomorSertifikatKompetensiLocked($sertifikat->schema_id);
            $uuid = $this->generateUUID();
            $qrCodePath = $this->generateQRCode($uuid);

            $sertifikat->update([
                'no_sertifikat' => $nomorSertifikat,
                'tanggal_terbit' => Carbon::now(),
                'uuid' => $uuid,
                'qr_code_path' => $qrCodePath,
                'status' => 'published',
            ]);

            return $sertifikat;
        });
    }

    public function getSertifikatKompetensiData($id)
    {
        $sertifikat = \App\Models\SertifikatKompetensi::with(['peserta', 'program.schedules', 'programSchedule', 'schema.unitKompetensis'])->findOrFail($id);

        $program = $sertifikat->program;
        // Batch yang dipilih saat pengajuan. Tanpa pilihan (atau pilihan milik program lain karena
        // program diubah kemudian), pakai batch pertama program. Bisa null bila program belum punya jadwal.
        $schedule = $sertifikat->programSchedule;
        if (! $schedule || (int) $schedule->program_id !== (int) $sertifikat->program_id) {
            $schedule = ProgramSchedule::where('program_id', $sertifikat->program_id)->orderBy('id')->first();
        }
        if ($sertifikat->schema && $sertifikat->schema->judul) {
            $program->title = $sertifikat->schema->judul;
        }

        $gelar_non_akademik = $sertifikat->schema->gelar_non_akademik ?? null;

        return [
            'sertifikat' => $sertifikat,
            'esertif' => $sertifikat, // Alias for View compatibility if reusing template
            'peserta' => $sertifikat->peserta,
            'program' => $program,
            'schedule' => $schedule,
            'schema' => $sertifikat->schema,
            'unit_kompetensis' => $sertifikat->schema->unitKompetensis,

            'lembaga' => 'TRILOGIKA EDUTAMA',
            'direktur_nama' => 'Susanto, S.Kom',
            'direktur_nip' => '123456789',
            'hasil' => $sertifikat->predikat ?? 'KOMPETEN',
            'hasil_en' => $sertifikat->predikat_en ?? 'COMPETENT',

            'gelar_non_akademik' => $gelar_non_akademik,
            'acuan_skkni' => $sertifikat->schema->acuan_skkni ?? '-',

            'pejabat_nama' => \App\Models\Setting::getValue('sertifikat_pejabat_nama', 'Nur Hasanah R, S.Ag., M.M.'),
            'pejabat_instansi' => \App\Models\Setting::getValue('sertifikat_pejabat_instansi', 'Kepala MAN 2 Bantul'),

            'total_jpl' => $sertifikat->schema->unitKompetensis->sum('jpl'),
            'qr_code_url' => Storage::url($sertifikat->qr_code_path),
            'qr_code_base64' => $this->qrToBase64($sertifikat->qr_code_path),
            'validation_url' => url("/sertifikat/validasi/{$sertifikat->uuid}"),
        ];
    }

    public function validateSertifikatKompetensi($uuid)
    {
        return \App\Models\SertifikatKompetensi::where('uuid', $uuid)
            ->with(['peserta', 'program', 'schema'])
            ->first();
    }

    // Overload or update generic validate to check both tables?
    public function validateAnySertifikat($uuid)
    {
        $esertif = $this->validateSertifikat($uuid);
        if ($esertif)
            return $esertif;

        return $this->validateSertifikatKompetensi($uuid);
    }

    /**
     * Helper to get data based on model instance
     */
    public function getSertifikatDataByModel($sertifikat)
    {
        if ($sertifikat instanceof \App\Models\SertifikatKompetensi) {
            return $this->getSertifikatKompetensiData($sertifikat->id);
        }
        // Default to ESertif
        return $this->getSertifikatData($sertifikat->id);
    }
}
