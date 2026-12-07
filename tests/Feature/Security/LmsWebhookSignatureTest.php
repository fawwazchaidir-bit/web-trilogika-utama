<?php

namespace Tests\Feature\Security;

use App\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * TUGAS 1.2 (HMAC webhook LMS) & TUGAS 1.4 (namespace controller).
 */
class LmsWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'lms-webhook-secret-uji';

    private const URL = '/api/webhooks/lms/course-update';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.lms.webhook_secret' => self::SECRET]);
    }

    private function body(): string
    {
        return json_encode([
            'event' => 'course.deleted',
            'course' => ['id' => 987654],
        ]);
    }

    private function send(string $body, array $headers)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', self::URL, [], [], [], $server, $body);
    }

    private function signedHeaders(string $body, ?int $timestamp = null, string $secret = self::SECRET): array
    {
        $timestamp ??= time();

        return [
            'X-LMS-Timestamp' => (string) $timestamp,
            'X-LMS-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $secret),
        ];
    }

    public function test_route_webhook_terdaftar_dan_controller_bisa_di_resolve(): void
    {
        // Sebelum fix: namespace "Api" vs folder "API" -> class not found di Linux.
        $this->assertTrue(class_exists(\App\Http\Controllers\API\LmsWebhookController::class));
        $this->artisan('route:list', ['--path' => 'api/webhooks'])->assertSuccessful();
    }

    public function test_tanpa_signature_ditolak(): void
    {
        $this->send($this->body(), [])->assertStatus(401);
    }

    public function test_signature_dari_secret_lain_ditolak(): void
    {
        $body = $this->body();

        $this->send($body, $this->signedHeaders($body, secret: 'secret-lain'))->assertStatus(401);
    }

    public function test_secret_mentah_di_header_seperti_skema_lama_ditolak(): void
    {
        $this->send($this->body(), [
            'X-LMS-Timestamp' => (string) time(),
            'X-LMS-Signature' => self::SECRET,
        ])->assertStatus(401);
    }

    public function test_body_diubah_setelah_ditandatangani_ditolak(): void
    {
        $headers = $this->signedHeaders($this->body());
        $tampered = json_encode(['event' => 'course.created', 'course' => ['id' => 1, 'title' => 'Palsu', 'status' => 'published']]);

        $this->send($tampered, $headers)->assertStatus(401);
        $this->assertDatabaseCount('programs', 0);
    }

    public function test_timestamp_kadaluarsa_ditolak_replay(): void
    {
        $body = $this->body();

        $this->send($body, $this->signedHeaders($body, time() - 301))->assertStatus(401);
    }

    public function test_tanpa_secret_di_config_semua_ditolak_dengan_warning_log(): void
    {
        config(['services.lms.webhook_secret' => null]);
        $body = $this->body();

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'LMS_WEBHOOK_SECRET belum dikonfigurasi'));
        // Log::warning kedua (signature tidak valid) dari controller
        Log::shouldReceive('warning')->withArgs(fn ($message) => str_contains($message, 'signature tidak valid'));

        $this->send($body, $this->signedHeaders($body, secret: ''))->assertStatus(401);
    }

    public function test_request_identik_yang_dikirim_ulang_ditolak_replay(): void
    {
        $body = $this->body();
        $headers = $this->signedHeaders($body);

        $this->send($body, $headers)->assertOk();
        // Penyerang memutar ulang request yang sama persis (timestamp masih di jendela toleransi)
        $this->send($body, $headers)->assertStatus(401);
    }

    public function test_retry_dengan_timestamp_dan_signature_baru_diterima(): void
    {
        $body = $this->body();

        $this->send($body, $this->signedHeaders($body, time() - 10))->assertOk();
        $this->send($body, $this->signedHeaders($body, time()))->assertOk();
    }

    public function test_signature_tidak_valid_tidak_memakai_slot_replay(): void
    {
        $body = $this->body();
        $headers = $this->signedHeaders($body);

        // Percobaan dengan signature salah tidak boleh "membakar" signature valid
        $this->send($body, [...$headers, 'X-LMS-Signature' => str_repeat('a', 64)])->assertStatus(401);
        $this->send($body, $headers)->assertOk();
    }

    public function test_signature_replay_dicatat_di_cache_selama_jendela_toleransi(): void
    {
        $body = $this->body();
        $headers = $this->signedHeaders($body);

        $this->send($body, $headers)->assertOk();

        $this->assertTrue(Cache::has('lms-sig:'.$headers['X-LMS-Signature']));
    }

    public function test_signature_valid_diproses(): void
    {
        $program = Program::create([
            'title' => 'Kursus LMS',
            'content' => 'Konten',
            'harga' => 100000,
            'harga_dp' => 0,
            'status' => 'active',
            'lms_course_id' => 987654,
            'link' => 'kursus-lms',
        ]);
        $body = $this->body();

        $this->send($body, $this->signedHeaders($body))
            ->assertOk()
            ->assertJson(['message' => 'Program deactivated']);

        $this->assertSame('inactive', $program->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Review PR #2: signature dilepas lagi bila pemrosesan gagal
    // ------------------------------------------------------------------

    private function bodyCourseCreated(): string
    {
        return json_encode([
            'event' => 'course.created',
            'course' => ['id' => 4242, 'title' => 'Kursus Baru', 'description' => 'Deskripsi', 'price' => 150000, 'status' => 'published'],
        ]);
    }

    public function test_pemrosesan_gagal_melepas_signature_sehingga_retry_diterima(): void
    {
        $body = $this->bodyCourseCreated();
        $headers = $this->signedHeaders($body);

        // Percobaan pertama gagal di tengah proses (mis. DB timeout)
        $gagal = true;
        Program::creating(function () use (&$gagal) {
            if ($gagal) {
                throw new \RuntimeException('DB timeout (simulasi)');
            }
        });

        $this->send($body, $headers)->assertStatus(500);
        $this->assertFalse(Cache::has('lms-sig:'.$headers['X-LMS-Signature']), 'Signature harus dilepas saat pemrosesan gagal');
        $this->assertDatabaseCount('programs', 0);

        // LMS mengirim ulang payload & signature yang SAMA: harus diproses, bukan 401 replay
        $gagal = false;
        $this->send($body, $headers)->assertStatus(201);
        $this->assertDatabaseHas('programs', ['lms_course_id' => 4242]);

        // Setelah sukses, pengiriman ulang yang sama persis tetap ditolak sebagai replay
        $this->send($body, $headers)->assertStatus(401);
        $this->assertDatabaseCount('programs', 1);
    }

    public function test_payload_tidak_valid_melepas_signature(): void
    {
        $body = json_encode(['event' => 'course.updated']); // tanpa course
        $headers = $this->signedHeaders($body);

        $this->send($body, $headers)->assertStatus(400);

        $this->assertFalse(Cache::has('lms-sig:'.$headers['X-LMS-Signature']));
    }

    public function test_replay_yang_ditolak_tidak_melepas_signature_milik_request_sukses(): void
    {
        $body = $this->body();
        $headers = $this->signedHeaders($body);

        $this->send($body, $headers)->assertOk();
        $this->send($body, $headers)->assertStatus(401);

        // Request replay yang ditolak tidak boleh menghapus tanda request pertama
        $this->assertTrue(Cache::has('lms-sig:'.$headers['X-LMS-Signature']));
        $this->send($body, $headers)->assertStatus(401);
    }

    public function test_jadwal_gagal_dibuat_membatalkan_program_dan_retry_membuat_keduanya(): void
    {
        $body = $this->bodyCourseCreated();
        $headers = $this->signedHeaders($body);

        $gagal = true;
        \App\Models\ProgramSchedule::creating(function () use (&$gagal) {
            if ($gagal) {
                throw new \RuntimeException('Jadwal gagal (simulasi)');
            }
        });

        $this->send($body, $headers)->assertStatus(500);
        // Program ikut dibatalkan (transaksi), bukan menggantung tanpa jadwal
        $this->assertDatabaseCount('programs', 0);

        $gagal = false;
        $this->send($body, $headers)->assertStatus(201);

        $program = Program::where('lms_course_id', 4242)->firstOrFail();
        $this->assertSame(1, $program->schedules()->count());
    }
}
