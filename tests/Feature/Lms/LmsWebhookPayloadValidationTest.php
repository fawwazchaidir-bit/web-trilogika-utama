<?php

namespace Tests\Feature\Lms;

use App\Models\Program;
use App\Models\ProgramSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PR #20: payload webhook LMS yang tidak lengkap (tanpa title/status/id, tipe salah) tidak boleh
 * memicu "undefined array key" -> 500. Payload tidak valid dijawab 422 dengan pesan umum dan
 * dicatat di log; tanda tangan tetap diperiksa lebih dulu; payload valid berperilaku seperti biasa.
 */
class LmsWebhookPayloadValidationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'lms-webhook-secret-uji';

    private const URL = '/api/webhooks/lms/course-update';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.lms.webhook_secret' => self::SECRET]);
    }

    private function kirim(string $body, bool $signed = true)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($signed) {
            $timestamp = (string) time();
            $server['HTTP_X_LMS_TIMESTAMP'] = $timestamp;
            $server['HTTP_X_LMS_SIGNATURE'] = hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET);
        }

        return $this->call('POST', self::URL, [], [], [], $server, $body);
    }

    private function webhook(mixed $event, mixed $course, bool $signed = true)
    {
        return $this->kirim(json_encode(['event' => $event, 'course' => $course]), $signed);
    }

    private function course(array $ubah = [], array $hapus = []): array
    {
        $course = array_merge(['id' => 901, 'title' => 'Kursus Uji Webhook', 'status' => 'published', 'price' => 150000], $ubah);

        return array_diff_key($course, array_flip($hapus));
    }

    private function assertPayloadTidakValid($response): void
    {
        $response->assertStatus(422)->assertExactJson(['error' => 'Invalid payload']);
    }

    // ---- payload tidak valid -> 422 (bukan 500) ---------------------------------

    public static function payloadTidakLengkap(): array
    {
        return [
            'created tanpa title' => ['course.created', [], ['title']],
            'created tanpa status' => ['course.created', [], ['status']],
            'created tanpa id' => ['course.created', [], ['id']],
            'created title bukan string' => ['course.created', ['title' => ['a']], []],
            'created id null' => ['course.created', ['id' => null], []],
            'created id array' => ['course.created', ['id' => [1]], []],
            'created id bukan angka' => ['course.created', ['id' => 'abc'], []],
            'deleted id bukan angka' => ['course.deleted', ['id' => 'abc'], []],
            'created description array' => ['course.created', ['description' => ['x']], []],
            'created category_name array' => ['course.created', ['category_name' => ['x']], []],
            'created thumbnail array' => ['course.created', ['thumbnail' => ['x']], []],
            'updated description array' => ['course.updated', ['description' => ['x']], []],
            'updated tanpa status' => ['course.updated', [], ['status']],
            'updated tanpa id' => ['course.updated', [], ['id']],
            'updated program belum ada tanpa title' => ['course.updated', [], ['title']],
            'deleted tanpa id' => ['course.deleted', [], ['id']],
            'deleted id null' => ['course.deleted', ['id' => null], []],
        ];
    }

    #[DataProvider('payloadTidakLengkap')]
    public function test_payload_tidak_lengkap_dijawab_422_bukan_500(string $event, array $ubah, array $hapus): void
    {
        $this->assertPayloadTidakValid($this->webhook($event, $this->course($ubah, $hapus)));

        $this->assertDatabaseCount('programs', 0);
    }

    public function test_course_bukan_array_dijawab_422(): void
    {
        $this->assertPayloadTidakValid($this->webhook('course.created', 'bukan-array'));
        $this->assertPayloadTidakValid($this->webhook('course.deleted', 123));
    }

    public function test_event_bukan_string_dijawab_422(): void
    {
        $this->assertPayloadTidakValid($this->webhook(['course.created'], $this->course()));
    }

    public function test_payload_kosong_atau_tanpa_course_tetap_400_dan_bukan_500(): void
    {
        $this->kirim('{}')->assertStatus(400);
        $this->kirim('[]')->assertStatus(400);
        $this->kirim('"teks"')->assertStatus(400);
        $this->kirim(json_encode(['event' => 'course.updated']))->assertStatus(400);
    }

    public function test_payload_tidak_valid_tidak_membocorkan_detail_dan_dicatat_di_log(): void
    {
        Log::spy();

        $res = $this->webhook('course.created', $this->course(hapus: ['title']));

        $this->assertPayloadTidakValid($res);
        $this->assertStringNotContainsString('title', $res->getContent());
        $this->assertStringNotContainsString('Undefined', $res->getContent());
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'payload tidak valid'))->once();
    }

    public function test_payload_tidak_valid_melepas_signature_agar_retry_diterima(): void
    {
        $body = json_encode(['event' => 'course.created', 'course' => $this->course(hapus: ['title'])]);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET);

        $this->assertPayloadTidakValid($this->kirim($body));
        $this->assertFalse(Cache::has('lms-sig:'.$signature), 'Signature harus dilepas saat payload ditolak');
    }

    // ---- tanda tangan tetap diperiksa lebih dulu --------------------------------

    public function test_payload_tidak_valid_tanpa_tanda_tangan_tetap_401(): void
    {
        $this->webhook('course.created', $this->course(hapus: ['title']), signed: false)->assertStatus(401);
        $this->webhook('course.deleted', [], signed: false)->assertStatus(401);
        $this->kirim('"teks"', signed: false)->assertStatus(401);
    }

    // ---- payload valid berperilaku seperti sebelumnya ---------------------------

    public function test_created_valid_tetap_201_dan_membuat_program_dan_jadwal(): void
    {
        $res = $this->webhook('course.created', $this->course());

        $program = Program::where('lms_course_id', 901)->firstOrFail();
        $res->assertStatus(201)->assertExactJson(['message' => 'Program created', 'program_id' => $program->id]);
        $this->assertSame('active', $program->status);
        $this->assertSame(1, $program->schedules()->count());
    }

    public function test_created_untuk_course_yang_sudah_ada_tanpa_title_tetap_diproses_sebagai_update(): void
    {
        $this->webhook('course.created', $this->course())->assertStatus(201);

        // Course sudah ada: title tidak dibaca, jadi payload tanpa title tetap valid seperti sebelumnya.
        $this->webhook('course.created', $this->course(['status' => 'draft'], ['title']))
            ->assertOk()->assertJsonFragment(['message' => 'Program updated']);

        $this->assertSame('inactive', Program::where('lms_course_id', 901)->firstOrFail()->status);
    }

    public function test_updated_program_ada_cukup_dengan_id_dan_status(): void
    {
        $this->webhook('course.created', $this->course())->assertStatus(201);

        $this->webhook('course.updated', ['id' => 901, 'status' => 'draft', 'price' => 99000])
            ->assertOk()->assertJsonFragment(['message' => 'Program updated']);

        $program = Program::where('lms_course_id', 901)->firstOrFail();
        $this->assertSame('inactive', $program->status);
        $this->assertEquals(99000, $program->harga);
    }

    public function test_updated_program_belum_ada_dengan_data_lengkap_membuatnya(): void
    {
        $this->webhook('course.updated', $this->course())->assertStatus(201);

        $this->assertDatabaseHas('programs', ['lms_course_id' => 901]);
    }

    public function test_deleted_valid_tetap_seperti_sebelumnya(): void
    {
        $this->webhook('course.created', $this->course())->assertStatus(201);

        $this->webhook('course.deleted', ['id' => 901])->assertOk()->assertExactJson(['message' => 'Program deactivated']);
        $this->assertSame('inactive', Program::where('lms_course_id', 901)->firstOrFail()->status);

        $this->webhook('course.deleted', ['id' => 55555])->assertOk()->assertExactJson(['message' => 'Program not found, nothing to do']);
    }

    public function test_event_tidak_dikenal_tetap_diabaikan_200(): void
    {
        $this->webhook('course.archived', ['id' => 1])->assertOk()->assertExactJson(['message' => 'Event ignored']);
    }

    // ---- BL-3: judul kembar menghasilkan slug/link unik -------------------------

    public function test_dua_course_berjudul_sama_menjadi_dua_program_dengan_slug_dan_link_berbeda(): void
    {
        $this->webhook('course.created', $this->course(['id' => 1001, 'title' => 'Judul Kembar']))->assertStatus(201);
        $this->webhook('course.created', $this->course(['id' => 1002, 'title' => 'Judul Kembar']))->assertStatus(201);
        $this->webhook('course.created', $this->course(['id' => 1003, 'title' => 'Judul Kembar']))->assertStatus(201);

        $this->assertSame(3, Program::count());
        $this->assertSame(
            ['judul-kembar', 'judul-kembar-2', 'judul-kembar-3'],
            Program::orderBy('lms_course_id')->pluck('slug')->all()
        );
        $this->assertSame(
            ['judul-kembar', 'judul-kembar-2', 'judul-kembar-3'],
            Program::orderBy('lms_course_id')->pluck('link')->all()
        );
        $this->assertSame(3, ProgramSchedule::count(), 'tiap program tetap mendapat jadwal bawaan');
    }

    public function test_slug_yang_dipakai_program_soft_delete_tidak_dipakai_ulang(): void
    {
        $this->webhook('course.created', $this->course(['id' => 1101, 'title' => 'Kelas Lama']))->assertStatus(201);
        Program::where('lms_course_id', 1101)->firstOrFail()->delete();

        $this->webhook('course.created', $this->course(['id' => 1102, 'title' => 'Kelas Lama']))->assertStatus(201);

        $baru = Program::where('lms_course_id', 1102)->firstOrFail();
        $this->assertSame('kelas-lama-2', $baru->slug);
        $this->assertSame('kelas-lama-2', $baru->link);
    }

    public function test_slug_yang_dipakai_link_program_buatan_admin_tidak_bentrok(): void
    {
        Program::forceCreate([
            'title' => 'Program Manual', 'slug' => 'program-manual-x', 'link' => 'kelas-bentrok',
            'harga' => 1000, 'harga_dp' => 0, 'content' => 'c', 'image' => 'i.jpg', 'status' => 'active',
        ]);

        $this->webhook('course.created', $this->course(['id' => 1201, 'title' => 'Kelas Bentrok']))->assertStatus(201);

        $baru = Program::where('lms_course_id', 1201)->firstOrFail();
        $this->assertSame('kelas-bentrok-2', $baru->slug);
        $this->assertSame('kelas-bentrok-2', $baru->link);
    }

    public function test_update_dari_lms_tidak_mengubah_slug_dan_link_yang_sudah_ada(): void
    {
        $this->webhook('course.created', $this->course(['id' => 1301, 'title' => 'Kelas Tetap']))->assertStatus(201);
        $this->webhook('course.created', $this->course(['id' => 1302, 'title' => 'Kelas Tetap']))->assertStatus(201);

        $this->webhook('course.updated', $this->course(['id' => 1302, 'title' => 'Judul Baru Dari LMS', 'price' => 250000]))->assertOk();
        $this->webhook('course.created', $this->course(['id' => 1302, 'title' => 'Kelas Tetap Dikirim Ulang']))->assertOk();

        $p = Program::where('lms_course_id', 1302)->firstOrFail();
        $this->assertSame('kelas-tetap-2', $p->slug);
        $this->assertSame('kelas-tetap-2', $p->link);
        $this->assertSame(2, Program::count());
    }

    public function test_judul_tanpa_huruf_latin_tetap_mendapat_slug_tidak_kosong_dan_unik(): void
    {
        $this->webhook('course.created', $this->course(['id' => 1401, 'title' => '!!!']))->assertStatus(201);
        $this->webhook('course.created', $this->course(['id' => 1402, 'title' => '???']))->assertStatus(201);

        $slugs = Program::orderBy('lms_course_id')->pluck('slug')->all();
        $this->assertNotContains('', $slugs);
        $this->assertCount(2, array_unique($slugs));
    }

    public function test_pembuatan_program_menunggu_kunci_dan_menjawab_503_bila_kunci_tidak_dilepas(): void
    {
        $kunci = Cache::lock('lms-program-create', 30);
        $this->assertTrue($kunci->get());

        $this->webhook('course.created', $this->course(['id' => 1501, 'title' => 'Kelas Sibuk']))
            ->assertStatus(503);
        $this->assertSame(0, Program::count());

        // Kunci dilepas: LMS me-retry (signature dilepas pada respons >= 400) dan program terbentuk sekali.
        $kunci->release();
        $this->webhook('course.created', $this->course(['id' => 1501, 'title' => 'Kelas Sibuk']))->assertStatus(201);
        $this->assertSame(1, Program::where('lms_course_id', 1501)->count());
    }

    public function test_kunci_pembuatan_dilepas_setelah_program_dibuat(): void
    {
        $this->webhook('course.created', $this->course(['id' => 1601, 'title' => 'Kelas Satu']))->assertStatus(201);

        $kunci = Cache::lock('lms-program-create', 5);
        $this->assertTrue($kunci->get(), 'kunci harus sudah dilepas');
        $kunci->release();
    }
}
