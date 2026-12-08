<?php

namespace App\Http\Controllers\API;

use App\Actions\Program\CreateDefaultSchedule;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Program;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LmsWebhookController extends Controller
{
    /**
     * Handle course update webhook from LMS
     * 
     * Events: course.created, course.updated, course.deleted
     */
    public function handleCourseUpdate(Request $request)
    {
        if (! $this->hasValidSignature($request)) {
            // Jangan log signature/secret yang diterima.
            Log::warning('LMS webhook ditolak: signature tidak valid', ['ip' => $request->ip()]);

            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Signature sudah ditandai "terpakai" (anti-replay). Jika pemrosesan gagal,
        // tandai itu dilepas supaya retry LMS dengan payload/signature yang sama
        // tidak ditolak sebagai replay dan update course tidak hilang.
        try {
            $response = $this->process($request);
        } catch (\Throwable $e) {
            $this->releaseSignature($request);

            throw $e;
        }

        if ($response->getStatusCode() >= 400) {
            $this->releaseSignature($request);
        }

        return $response;
    }

    protected function process(Request $request)
    {
        $event = $request->input('event');
        $course = $request->input('course');

        if (!$event || !$course) {
            return response()->json(['error' => 'Invalid payload'], 400);
        }

        // Payload minimal harus valid sebelum dibaca: tanpa ini kunci yang hilang (title/status/id)
        // memicu "undefined array key" dan respons 500. Detail kekurangan hanya masuk log server.
        $problem = $this->payloadProblem($event, $course);

        if ($problem !== null) {
            Log::warning('LMS webhook ditolak: payload tidak valid', ['problem' => $problem, 'ip' => $request->ip()]);

            return response()->json(['error' => 'Invalid payload'], 422);
        }

        Log::info("LMS Webhook received: {$event}", ['course_id' => $course['id'] ?? 'unknown']);

        switch ($event) {
            case 'course.created':
                return $this->createProgram($course);

            case 'course.updated':
                return $this->updateProgram($course);

            case 'course.deleted':
                return $this->handleCourseDeleted($course);

            default:
                return response()->json(['message' => 'Event ignored'], 200);
        }
    }

    /**
     * Alasan (untuk log, bukan untuk respons) payload tidak bisa diproses, atau NULL bila valid.
     *
     * Hanya kunci yang benar-benar dibaca yang diwajibkan, supaya payload yang valid hari ini tetap
     * valid: course.deleted butuh id; created/updated butuh id dan status, ditambah title bila
     * program belum ada (updateProgram untuk program yang belum ada membuatnya, dan sebaliknya).
     * Event yang tidak dikenal tidak membaca course, jadi hanya tipenya yang diperiksa.
     */
    protected function payloadProblem(mixed $event, mixed $course): ?string
    {
        if (! is_string($event)) {
            return 'event bukan string';
        }

        if (! is_array($course)) {
            return 'course bukan objek';
        }

        if (! in_array($event, ['course.created', 'course.updated', 'course.deleted'], true)) {
            return null;
        }

        $id = $course['id'] ?? null;

        // lms_course_id adalah kolom integer: id yang bukan angka akan gagal saat insert (500 di MySQL strict).
        if (! (is_int($id) || (is_string($id) && ctype_digit($id)))) {
            return 'course.id tidak ada atau bukan angka';
        }

        if ($event === 'course.deleted') {
            return null;
        }

        // Field opsional dibaca sebagai teks; array/objek akan meledak saat dibuat/diubah.
        foreach (['description', 'category_name', 'thumbnail'] as $field) {
            if (isset($course[$field]) && ! is_scalar($course[$field])) {
                return "course.{$field} bukan teks";
            }
        }

        if (! array_key_exists('status', $course)) {
            return 'course.status tidak ada';
        }

        if (! Program::withTrashed()->where('lms_course_id', $id)->exists()
            && ! (isset($course['title']) && is_string($course['title']))) {
            return 'course.title tidak ada atau bukan string';
        }

        return null;
    }

    /**
     * Lepas tanda anti-replay milik request ini (dipanggil saat pemrosesan gagal).
     */
    protected function releaseSignature(Request $request): void
    {
        if ($key = $request->attributes->get('lms_replay_key')) {
            Cache::forget($key);
        }
    }

    /**
     * Verifikasi HMAC-SHA256 dari LMS.
     *
     * Pengirim wajib mengirim:
     *  - X-LMS-Timestamp : unix time (detik) saat request dibuat
     *  - X-LMS-Signature : hex(hmac_sha256("{timestamp}.{raw_body}", LMS_WEBHOOK_SECRET))
     *
     * Timestamp ikut ditandatangani sehingga tidak bisa diganti, dan request
     * yang lebih tua dari toleransi (default 300 detik) ditolak (anti-replay).
     * Selain itu, signature yang sama hanya diterima SEKALI selama jendela
     * toleransi (Cache::add atomik), jadi request yang disadap tidak bisa
     * dikirim ulang. Tanda "terpakai" dilepas lagi bila pemrosesan gagal
     * (exception atau respons >= 400), sehingga retry LMS atas request yang
     * gagal diterima; request yang sudah SUKSES diproses tidak bisa diulang.
     */
    protected function hasValidSignature(Request $request): bool
    {
        $secret = (string) config('services.lms.webhook_secret');
        $timestamp = (string) $request->header('X-LMS-Timestamp');
        $signature = (string) $request->header('X-LMS-Signature');
        $tolerance = (int) config('services.lms.webhook_tolerance', 300);

        if ($secret === '') {
            Log::warning('LMS webhook ditolak: LMS_WEBHOOK_SECRET belum dikonfigurasi', ['ip' => $request->ip()]);

            return false;
        }

        if ($signature === '' || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        if (! hash_equals($expected, strtolower($signature))) {
            return false;
        }

        // Tolak replay: signature valid yang sudah pernah dipakai. TTL dua kali
        // toleransi supaya tetap tercatat selama timestamp-nya masih diterima
        // (timestamp boleh di masa lalu maupun masa depan sejauh $tolerance).
        $replayKey = 'lms-sig:'.strtolower($signature);

        if (! Cache::add($replayKey, 1, 2 * max($tolerance, 1))) {
            Log::warning('LMS webhook ditolak: signature sudah pernah dipakai (replay)', ['ip' => $request->ip()]);

            return false;
        }

        $request->attributes->set('lms_replay_key', $replayKey);

        return true;
    }

    /**
     * Get or create the LMS category hierarchy
     * Returns the child category ID to assign to the program
     */
    protected function getOrCreateLmsCategory(?string $categoryName): ?int
    {
        // Get or create the "LMS" parent category
        $lmsParent = Category::firstOrCreate(
            ['slug' => 'lms'],
            ['name' => 'LMS', 'parent_id' => null]
        );

        if (!$categoryName) {
            // If no category from LMS, assign directly to the LMS parent
            return $lmsParent->id;
        }

        // Get or create the sub-category under LMS
        $subCategory = Category::firstOrCreate(
            ['slug' => Str::slug($categoryName), 'parent_id' => $lmsParent->id],
            ['name' => $categoryName, 'parent_id' => $lmsParent->id]
        );

        return $subCategory->id;
    }

    /**
     * Create new program from LMS course (full sync)
     */
    protected function createProgram(array $course)
    {
        // Check if already exists (idempotency). withTrashed: program yang dihapus admin tetap dianggap ada
        // (S3), supaya tidak dibuat ulang dan langsung bisa dibeli lagi; updateProgram yang mengabaikannya.
        $existing = $this->cariProgram($course['id']);
        if ($existing) {
            return $this->updateProgram($course);
        }

        // Pembuatan program LMS jarang terjadi, jadi satu kunci global cukup: menutup (1) dua webhook untuk
        // kursus yang sama yang lolos pemeriksaan "sudah ada" bersamaan (kolom lms_course_id tidak unik, dan
        // slug unik tidak lagi menggagalkan duplikat), dan (2) dua kursus berjudul sama yang memilih slug yang sama.
        $kunci = Cache::lock('lms-program-create', 30);
        try {
            $kunci->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            Log::warning('LMS Webhook: pembuatan program menunggu kunci terlalu lama', ['lms_course_id' => $course['id']]);

            // Respons >= 400 melepas signature (anti-replay), jadi retry LMS diterima.
            return response()->json(['error' => 'Busy, please retry'], 503);
        }

        try {
            // Pemeriksaan ulang di dalam kunci: webhook lain mungkin baru saja membuat program ini.
            $sudahAda = Program::withTrashed()->where('lms_course_id', $course['id'])->exists();

            if (! $sudahAda) {
                return $this->buatProgram($course);
            }
        } finally {
            $kunci->release();
        }

        return $this->updateProgram($course);
    }

    private const LOCK_WAIT_SECONDS = 2;

    /**
     * Buat program + jadwal bawaan. Dipanggil hanya dari createProgram() di dalam kunci pembuatan.
     */
    private function buatProgram(array $course)
    {
        $categoryId = $this->getOrCreateLmsCategory($course['category_name'] ?? null);

        // Program + jadwal default atomik: jika jadwal gagal dibuat, program ikut batal,
        // sehingga retry LMS membuat ulang keduanya (bukan jatuh ke updateProgram
        // tanpa jadwal).
        $program = DB::transaction(function () use ($course, $categoryId) {
            // Slug dan link dipakai di URL pendaftaran: harus unik walau dua kursus LMS berjudul sama.
            $slug = $this->uniqueSlug($course['title']);

            $program = Program::create([
                'title' => $course['title'],
                'content' => $course['description'] ?? 'Kursus online dari LMS',
                // Harga TIDAK PERNAH di-default ke 0: Rp0 berarti gratis (langsung lunas tanpa bayar).
                // Tanpa harga valid dari LMS, simpan NULL; pendaftaran ditolak sampai admin menetapkan harga.
                'harga' => $this->extractPrice($course),
                'harga_dp' => 0,
                'image' => $course['thumbnail'] ?? null,
                'status' => $course['status'] === 'published' ? 'active' : 'inactive',
                'tipe_pelaksanaan' => 'online',
                'lms_course_id' => $course['id'],
                'slug' => $slug,
                'category_id' => $categoryId,
                'link' => $slug, // Required for registration URL
            ]);

            // Jadwal "Self-Paced" bawaan untuk kursus online
            app(CreateDefaultSchedule::class)->handle($program);

            return $program;
        });

        Log::info("LMS Webhook: Created program with schedule", ['program_id' => $program->id]);
        return response()->json(['message' => 'Program created', 'program_id' => $program->id], 201);
    }

    /**
     * Harga dari payload LMS, atau NULL bila kunci tidak ada, null, string kosong,
     * bukan angka, negatif, positif yang dibulatkan jadi 0.00, atau >= 1e12
     * (di luar decimal(14,2)). Angka 0 / "0" yang dikirim eksplisit tetap 0 (gratis).
     * Jangan memakai empty()/?:/cast (int): semuanya mengubah "tidak ada" menjadi 0.
     */
    protected function extractPrice(array $course): int|float|null
    {
        if (! array_key_exists('price', $course)) {
            return null;
        }

        $price = $course['price'];

        if (is_string($price)) {
            $price = trim($price);
        }

        if (! (is_int($price) || is_float($price) || (is_string($price) && $price !== '' && is_numeric($price)))) {
            return null;
        }

        $price = $price + 0; // string numerik -> int/float

        if (is_float($price) && ! is_finite($price)) {
            return null;
        }

        if ($price < 0) {
            return null;
        }

        // Kolom programs.harga adalah decimal(14,2): bulatkan ke 2 desimal. Harga positif yang
        // jadi 0.00 (mis. "0.001") dianggap tidak valid, bukan gratis; nilai >= 1e12 tidak muat.
        $rounded = round($price, 2);

        if ($price > 0 && $rounded <= 0) {
            return null;
        }

        if ($rounded >= 1.0e12) {
            return null;
        }

        return is_int($price) ? $price : $rounded;
    }

    /**
     * Slug/link unik dari judul: bila sudah dipakai (termasuk program yang di-soft-delete,
     * dan program buatan admin yang memakai nilai itu sebagai link), tambahkan akhiran -2, -3, dst.
     * Hanya dipakai saat program dibuat; update dari LMS tidak pernah mengubah slug/link.
     */
    protected function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'kursus-lms';
        }

        $candidate = $base;
        $suffix = 2;

        while (Program::withTrashed()->where(fn ($q) => $q->where('slug', $candidate)->orWhere('link', $candidate))->exists()) {
            $candidate = $base.'-'.$suffix++;
        }

        return $candidate;
    }

    /**
     * Program untuk kursus LMS, termasuk yang sudah di-soft-delete admin (S3). Bila ada lebih dari satu
     * (mis. program yang dulu dibuat ulang oleh webhook setelah dihapus), yang aktif didahulukan supaya
     * update tetap sampai ke program yang sedang dijual.
     */
    protected function cariProgram(mixed $lmsCourseId): ?Program
    {
        return Program::withTrashed()
            ->where('lms_course_id', $lmsCourseId)
            ->orderByRaw('deleted_at IS NOT NULL')
            ->orderBy('id')
            ->first();
    }

    /**
     * Update existing program (Create-Only: preserve title, content, image)
     */
    protected function updateProgram(array $course)
    {
        $program = $this->cariProgram($course['id']);

        if (!$program) {
            // Program doesn't exist, create it instead
            return $this->createProgram($course);
        }

        // S3: program yang sudah dihapus admin tidak dihidupkan lagi dan datanya tidak diubah. Respons 200
        // supaya LMS tidak mengulang kirim; tanda anti-replay tetap terpakai.
        if ($program->trashed()) {
            Log::info('LMS Webhook: program sudah dihapus admin, event diabaikan', [
                'program_id' => $program->id,
                'lms_course_id' => $course['id'],
            ]);

            return response()->json(['message' => 'Program deleted, event ignored', 'program_id' => $program->id]);
        }

        // Create-Only Logic: Only update price and status
        // Title, Content, Image are preserved for selling purposes
        $attributes = [
            'status' => $course['status'] === 'published' ? 'active' : 'inactive',
        ];

        // Harga hanya diubah bila LMS mengirim harga yang valid (termasuk 0 eksplisit);
        // harga yang sudah ada tidak pernah ditimpa dengan 0/NULL karena payload kosong.
        $price = $this->extractPrice($course);
        if ($price !== null) {
            $attributes['harga'] = $price;
        }

        $program->update($attributes);
        
        Log::info("LMS Webhook: Updated program (price/status only)", ['program_id' => $program->id]);
        return response()->json(['message' => 'Program updated', 'program_id' => $program->id]);
    }

    /**
     * Handle course deletion (soft-deactivate program)
     */
    protected function handleCourseDeleted(array $course)
    {
        $program = Program::where('lms_course_id', $course['id'])->first();

        if ($program) {
            $program->update(['status' => 'inactive']);
            Log::info("LMS Webhook: Deactivated program", ['program_id' => $program->id]);
            return response()->json(['message' => 'Program deactivated']);
        }

        return response()->json(['message' => 'Program not found, nothing to do']);
    }
}
