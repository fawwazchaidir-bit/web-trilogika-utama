<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\Schema;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Test karakterisasi S1-d: manajemen program di admin (daftar DataTables, form,
 * simpan, ubah, hapus, katalog kursus LMS, jadwal belajar mandiri). Ditulis terhadap
 * ProgramController sebelum dipecah dan dijalankan ulang tanpa diubah.
 *
 * public_path() diarahkan ke direktori sementara supaya unggahan gambar tidak
 * mengotori public/image/program.
 */
class ProgramAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicDir = sys_get_temp_dir().'/program-admin-test-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->publicDir, 0755, true);
        $this->app->usePublicPath($this->publicDir);

        Storage::fake('public');

        config(['services.lms.url' => null, 'services.lms.api_key' => null]);

        foreach (['super-admin', 'admin'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->publicDir);

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Pembantu
    // ------------------------------------------------------------------

    private function program(array $atribut = []): Program
    {
        return Program::create(array_merge([
            'title' => 'Program Uji', 'harga' => 1000000, 'harga_dp' => 250000,
            'content' => '<p>x</p>', 'status' => 'active',
        ], $atribut));
    }

    private function jadwal(Program $program, string $mulai, string $status = 'open', int $kuota = 10): ProgramSchedule
    {
        return ProgramSchedule::create([
            'program_id' => $program->id,
            'start_time' => $mulai,
            'end_time' => Carbon::parse($mulai)->addDay(),
            'quota' => $kuota,
            'status' => $status,
        ]);
    }

    private function ajax(string $url)
    {
        // Di production tiap request memboot ulang aplikasi; di test, singleton request
        // DataTables harus dibuang agar tiap pemanggilan membaca parameter barunya.
        $this->app->forgetInstance('datatables.request');
        $this->app->forgetInstance('datatables');

        return $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($url);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'title' => 'Pelatihan K3 Umum',
            'harga' => 1500000,
            'harga_dp' => 500000,
            'content' => '<p>Deskripsi</p>',
            'status' => 'active',
            'image' => UploadedFile::fake()->image('sampul.jpg'),
        ], $override);
    }

    private function simpan(array $override = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.program.store'), $this->payload($override));
    }

    private function ubah(Program $program, array $data)
    {
        return $this->actingAs($this->admin)->put(route('admin.program.update', $program->id), $data);
    }

    /** Data minimum yang lolos validasi update. */
    private function dataUbah(array $override = []): array
    {
        return array_merge([
            'title' => 'Judul Baru', 'harga' => 2000000, 'harga_dp' => 600000,
            'content' => '<p>Baru</p>', 'status' => 'inactive',
        ], $override);
    }

    private function berkasProgram(string $nama): string
    {
        return public_path('image/program/'.$nama);
    }

    /** Kategori "Webinar" selalu ada karena dibuat oleh migrasi. */
    private function kategoriWebinar(): Category
    {
        return Category::where('slug', 'webinar')->whereNull('parent_id')->firstOrFail();
    }

    /** Isi satu kolom pada baris pertama respons DataTables. */
    private function bagian(array $data, string $kolom)
    {
        return $data['data'][0][$kolom];
    }

    // ------------------------------------------------------------------
    // Akses
    // ------------------------------------------------------------------

    public function test_tamu_dialihkan_ke_login_dan_pengguna_tanpa_role_ditolak(): void
    {
        $this->get(route('admin.program.index'))->assertRedirect(route('login'));
        $this->post(route('admin.program.store'), [])->assertRedirect(route('login'));

        $biasa = User::factory()->create();
        $this->actingAs($biasa)->get(route('admin.program.index'))->assertForbidden();
        $this->actingAs($biasa)->get(route('admin.program.create'))->assertForbidden();
    }

    public function test_show_tidak_dipakai_dan_mengembalikan_respons_kosong(): void
    {
        $program = $this->program();

        $this->actingAs($this->admin)->get(route('admin.program.show', $program->id))
            ->assertOk()
            ->assertContent('');
    }

    // ------------------------------------------------------------------
    // Daftar program (index)
    // ------------------------------------------------------------------

    public function test_index_html_membawa_kategori_induk_beserta_anaknya(): void
    {
        $webinar = $this->kategoriWebinar();
        $induk = Category::create(['name' => 'Induk', 'slug' => 'induk']);
        $anak = Category::create(['name' => 'Anak', 'slug' => 'anak', 'parent_id' => $induk->id]);

        $this->actingAs($this->admin)->get(route('admin.program.index'))
            ->assertOk()
            ->assertViewIs('programs.index')
            ->assertViewHas('categories', function ($categories) use ($webinar, $induk, $anak) {
                // Anak tidak muncul di level atas; hanya sebagai children induknya
                return $categories->pluck('id')->all() === [$webinar->id, $induk->id]
                    && $categories->every(fn ($c) => $c->relationLoaded('children'))
                    && $categories->last()->children->pluck('id')->all() === [$anak->id];
            });
    }

    public function test_ajax_merender_kolom_html_dan_tanggal(): void
    {
        $aktif = $this->program(['title' => 'Program Aktif', 'image' => 'a.jpg']);
        $aktif->forceFill(['created_at' => '2026-03-05 10:00:00'])->save();

        // 3 jadwal terhitung: dua open (terdekat 10 Apr 2026) dan satu done.
        // Jadwal yang sudah di-soft-delete tidak ikut dihitung.
        $this->jadwal($aktif, '2026-05-20 09:00:00', 'open');
        $this->jadwal($aktif, '2026-04-10 09:00:00', 'open');
        $this->jadwal($aktif, '2026-01-01 09:00:00', 'done');
        $this->jadwal($aktif, '2026-02-01 09:00:00', 'open')->delete();

        $nonaktif = $this->program(['title' => 'Program Mati', 'status' => 'inactive']);
        $nonaktif->forceFill(['created_at' => '2026-01-02 10:00:00'])->save();

        $json = $this->ajax(route('admin.program.index'))->assertOk()->json();

        $this->assertSame(2, $json['recordsTotal']);
        $this->assertSame(2, $json['recordsFiltered']);

        // Terbaru di atas
        $this->assertSame(['Program Aktif', 'Program Mati'], array_column($json['data'], 'title'));

        [$barisAktif, $barisMati] = $json['data'];

        // Nomor urut dihitung dari halaman (No. kolom); hanya dikecualikan dari pencarian
        $this->assertSame([1, 2], array_column($json['data'], 'DT_RowIndex'));
        $this->assertSame('05-03-2026', $barisAktif['created_at']);
        $this->assertSame('<span class="badge bg-success">Active</span>', $barisAktif['status']);
        $this->assertSame('<span class="badge bg-info">3 Jadwal</span><br><small>10 Apr 2026</small>', $barisAktif['jadwal_info']);
        $this->assertSame('a.jpg', $barisAktif['image']);

        $this->assertSame('02-01-2026', $barisMati['created_at']);
        $this->assertSame('<span class="badge bg-secondary">Inactive</span>', $barisMati['status']);
        $this->assertSame('<span class="badge bg-info">0 Jadwal</span><br><small>Belum ada</small>', $barisMati['jadwal_info']);

        $edit = route('admin.program.edit', $aktif->id);
        $this->assertSame(
            '<a class="btn btn-sm btn-warning" href="'.$edit.'"><i class="bi bi-pencil"></i></a> '
            .'<a class="btn btn-sm btn-danger" href="#" onclick="deleteProgram('.$aktif->id.')"><i class="bi bi-trash"></i></a>',
            preg_replace('/\s+/', ' ', trim($barisAktif['action'])),
        );
    }

    public function test_ajax_jadwal_info_mengabaikan_jadwal_yang_tidak_open(): void
    {
        $program = $this->program();
        $this->jadwal($program, '2026-01-01 09:00:00', 'closed');
        $this->jadwal($program, '2026-02-01 09:00:00', 'draft');

        $json = $this->ajax(route('admin.program.index'))->json();

        $this->assertSame('<span class="badge bg-info">2 Jadwal</span><br><small>Belum ada</small>', $this->bagian($json, 'jadwal_info'));
    }

    public function test_ajax_kolom_biasa_di_escape_tetapi_kolom_status_dan_jadwal_mentah(): void
    {
        $this->program(['title' => '<b>Tebal</b>']);

        $json = $this->ajax(route('admin.program.index'))->json();

        $this->assertSame('&lt;b&gt;Tebal&lt;/b&gt;', $this->bagian($json, 'title'));
        $this->assertStringStartsWith('<span', $this->bagian($json, 'status'));
        $this->assertStringStartsWith('<span', $this->bagian($json, 'jadwal_info'));
    }

    public function test_ajax_urutan_bawaan_terbaru_dulu_dan_id_sebagai_pemecah_seri(): void
    {
        $a = $this->program(['title' => 'A']);
        $b = $this->program(['title' => 'B']);
        $c = $this->program(['title' => 'C']);
        $a->forceFill(['created_at' => '2026-01-01 00:00:00'])->save();
        $b->forceFill(['created_at' => '2026-02-01 00:00:00'])->save();
        $c->forceFill(['created_at' => '2026-02-01 00:00:00'])->save();

        $json = $this->ajax(route('admin.program.index'))->json();

        // B dan C sama-sama Feb: id lebih besar (C) lebih dulu
        $this->assertSame(['C', 'B', 'A'], array_column($json['data'], 'title'));
    }

    public function test_ajax_mengurutkan_menurut_kolom_pilihan_user(): void
    {
        $this->program(['title' => 'Beta', 'status' => 'inactive']);
        $this->program(['title' => 'Alfa']);
        $this->program(['title' => 'Gamma']);

        $kolom = [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'title', 'name' => 'title', 'orderable' => 'true', 'searchable' => 'true'],
            ['data' => 'status', 'name' => 'status', 'orderable' => 'true', 'searchable' => 'true'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];

        $menurutJudul = $this->ajax(route('admin.program.index', ['columns' => $kolom, 'order' => [['column' => 1, 'dir' => 'asc']]]))->json();
        $this->assertSame(['Alfa', 'Beta', 'Gamma'], array_column($menurutJudul['data'], 'title'));

        $menurutJudulDesc = $this->ajax(route('admin.program.index', ['columns' => $kolom, 'order' => [['column' => 1, 'dir' => 'desc']]]))->json();
        $this->assertSame(['Gamma', 'Beta', 'Alfa'], array_column($menurutJudulDesc['data'], 'title'));

        // status asc: active < inactive; judul tidak ikut, jadi urutan dalam status mengikuti terbaru (id desc)
        $menurutStatus = $this->ajax(route('admin.program.index', ['columns' => $kolom, 'order' => [['column' => 2, 'dir' => 'asc']]]))->json();
        $this->assertSame(['Gamma', 'Alfa', 'Beta'], array_column($menurutStatus['data'], 'title'));

        // kolom turunan (action) diabaikan; urutan bawaan dipakai (id desc karena created_at sama)
        $diabaikan = $this->ajax(route('admin.program.index', ['columns' => $kolom, 'order' => [['column' => 3, 'dir' => 'asc']]]))->json();
        $this->assertSame(['Gamma', 'Alfa', 'Beta'], array_column($diabaikan['data'], 'title'));
    }

    public function test_ajax_filter_status_dan_kategori_serta_pencarian(): void
    {
        $kategori = Category::create(['name' => 'Kat', 'slug' => 'kat']);
        $lain = Category::create(['name' => 'Lain', 'slug' => 'lain']);

        $this->program(['title' => 'Aktif Kat', 'category_id' => $kategori->id]);
        $this->program(['title' => 'Mati Kat', 'status' => 'inactive', 'category_id' => $kategori->id]);
        $this->program(['title' => 'Aktif Lain', 'category_id' => $lain->id]);

        $judul = fn (array $params) => array_column($this->ajax(route('admin.program.index', $params))->json('data'), 'title');

        $this->assertCount(3, $judul([]));
        $this->assertEqualsCanonicalizing(['Aktif Kat', 'Aktif Lain'], $judul(['status' => 'active']));
        $this->assertSame(['Mati Kat'], $judul(['status' => 'inactive']));
        $this->assertEqualsCanonicalizing(['Aktif Kat', 'Mati Kat'], $judul(['category_id' => $kategori->id]));
        $this->assertSame(['Mati Kat'], $judul(['category_id' => $kategori->id, 'status' => 'inactive']));
        // Nilai kosong berarti tidak difilter
        $this->assertCount(3, $judul(['status' => '', 'category_id' => '']));

        $kolom = [
            ['data' => 'title', 'name' => 'title', 'orderable' => 'true', 'searchable' => 'true'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
        $cari = $this->ajax(route('admin.program.index', ['columns' => $kolom, 'search' => ['value' => 'Mati']]))->json();
        $this->assertSame(['Mati Kat'], array_column($cari['data'], 'title'));
        $this->assertSame(3, $cari['recordsTotal']);
        $this->assertSame(1, $cari['recordsFiltered']);
    }

    public function test_ajax_paging_dikerjakan_di_sql(): void
    {
        foreach (range(1, 5) as $i) {
            $this->program(['title' => "P$i"]);
        }

        $json = $this->ajax(route('admin.program.index', ['start' => 2, 'length' => 2]))->json();

        $this->assertSame(5, $json['recordsTotal']);
        $this->assertSame(['P3', 'P2'], array_column($json['data'], 'title'));
    }

    // ------------------------------------------------------------------
    // Form create / edit
    // ------------------------------------------------------------------

    public function test_create_menyiapkan_kategori_induk_skema_aktif_berurut_dan_kursus_lms(): void
    {
        $webinar = $this->kategoriWebinar();
        $induk = Category::create(['name' => 'Induk', 'slug' => 'induk']);
        $anak = Category::create(['name' => 'Anak', 'slug' => 'anak', 'parent_id' => $induk->id]);

        Schema::create(['jenis' => 'KKNI', 'nomor' => '1', 'judul' => 'Zeta', 'status' => 'active']);
        Schema::create(['jenis' => 'KKNI', 'nomor' => '2', 'judul' => 'Alfa', 'status' => 'active']);
        Schema::create(['jenis' => 'KKNI', 'nomor' => '3', 'judul' => 'Mati', 'status' => 'inactive']);
        Schema::create(['jenis' => 'KKNI', 'nomor' => '4', 'judul' => 'Hapus', 'status' => 'active'])->delete();

        $this->actingAs($this->admin)->get(route('admin.program.create'))
            ->assertOk()
            ->assertViewIs('programs.add_program')
            ->assertViewHas('categories', fn ($c) => $c->pluck('id')->all() === [$webinar->id, $induk->id]
                && $c->last()->children->pluck('id')->all() === [$anak->id])
            ->assertViewHas('schemas', fn ($s) => $s->pluck('judul')->all() === ['Alfa', 'Zeta'])
            ->assertViewHas('lmsCourses', []);
    }

    public function test_edit_menyiapkan_program_dan_data_pilihan(): void
    {
        $program = $this->program();
        $webinar = $this->kategoriWebinar();
        $induk = Category::create(['name' => 'Induk', 'slug' => 'induk']);
        Schema::create(['jenis' => 'KKNI', 'nomor' => '2', 'judul' => 'Alfa', 'status' => 'active']);
        Schema::create(['jenis' => 'KKNI', 'nomor' => '3', 'judul' => 'Mati', 'status' => 'inactive']);

        $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))
            ->assertOk()
            ->assertViewIs('programs.edit_program')
            ->assertViewHas('program', fn ($p) => $p->is($program))
            ->assertViewHas('categories', fn ($c) => $c->pluck('id')->all() === [$webinar->id, $induk->id])
            ->assertViewHas('schemas', fn ($s) => $s->pluck('judul')->all() === ['Alfa'])
            ->assertViewHas('lmsCourses', []);
    }

    public function test_edit_program_tidak_ada_atau_sudah_dihapus_404(): void
    {
        $program = $this->program();
        $program->delete();

        $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))->assertNotFound();
        $this->actingAs($this->admin)->get(route('admin.program.edit', 9999))->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Katalog kursus LMS
    // ------------------------------------------------------------------

    private function konfigLms(string $url = 'https://lms.example.test/api/', string $key = 'kunci-uji'): void
    {
        config(['services.lms.url' => $url, 'services.lms.api_key' => $key]);
    }

    public function test_kursus_lms_kosong_tanpa_permintaan_bila_konfigurasi_tidak_lengkap(): void
    {
        Http::fake();

        foreach ([[null, null], ['https://lms.example.test/api', ''], ['', 'kunci'], ['/', 'kunci']] as [$url, $key]) {
            config(['services.lms.url' => $url, 'services.lms.api_key' => $key]);

            $this->actingAs($this->admin)->get(route('admin.program.create'))
                ->assertOk()
                ->assertViewHas('lmsCourses', []);
        }

        Http::assertNothingSent();
    }

    public function test_kursus_lms_diambil_dengan_kunci_api_dan_url_tanpa_garis_miring_ganda(): void
    {
        $this->konfigLms();
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 11, 'title' => 'Kursus Satu'],
            ['id' => 12, 'title' => 'Kursus Dua'],
        ]])]);

        $this->actingAs($this->admin)->get(route('admin.program.create'))
            ->assertOk()
            ->assertViewHas('lmsCourses', [
                ['id' => 11, 'title' => 'Kursus Satu'],
                ['id' => 12, 'title' => 'Kursus Dua'],
            ])
            ->assertSee('Kursus Satu (ID:', false);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === 'https://lms.example.test/api/courses'
            && $r->header('X-API-KEY') === ['kunci-uji']);
    }

    public function test_kursus_lms_juga_dipakai_halaman_edit(): void
    {
        $this->konfigLms();
        Http::fake(['*' => Http::response(['data' => [['id' => 7, 'title' => 'Kursus Tujuh']]])]);
        $program = $this->program(['lms_course_id' => 7]);

        $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))
            ->assertOk()
            ->assertViewHas('lmsCourses', [['id' => 7, 'title' => 'Kursus Tujuh']])
            ->assertSee('Kursus Tujuh');
    }

    public function test_kursus_lms_respons_berupa_daftar_langsung_dipakai_apa_adanya(): void
    {
        $this->konfigLms();
        Http::fake(['*' => Http::response([['id' => 1, 'title' => 'Langsung']])]);

        $this->actingAs($this->admin)->get(route('admin.program.create'))
            ->assertViewHas('lmsCourses', [['id' => 1, 'title' => 'Langsung']]);
    }

    public function test_kursus_lms_data_kosong_atau_badan_kosong_menjadi_daftar_kosong(): void
    {
        $this->konfigLms();

        Http::fake(['*' => Http::response(['data' => []])]);
        $this->actingAs($this->admin)->get(route('admin.program.create'))->assertViewHas('lmsCourses', []);

        Http::fake(['*' => Http::response('', 200)]);
        $this->actingAs($this->admin)->get(route('admin.program.create'))->assertViewHas('lmsCourses', []);
    }

    public function test_kursus_lms_status_gagal_menjadi_daftar_kosong_dan_halaman_tetap_tampil(): void
    {
        $this->konfigLms();
        Log::spy();
        Http::fake(['*' => Http::response(['message' => 'error'], 500)]);

        $this->actingAs($this->admin)->get(route('admin.program.create'))
            ->assertOk()
            ->assertViewHas('lmsCourses', [])
            ->assertSee('Tidak dapat mengambil data dari LMS');

        // Respons gagal bukan pengecualian: tidak ada peringatan di log
        Log::shouldNotHaveReceived('warning');
    }

    public function test_kursus_lms_timeout_dicatat_sebagai_peringatan_dan_menjadi_daftar_kosong(): void
    {
        $this->konfigLms();
        Log::spy();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->actingAs($this->admin)->get(route('admin.program.create'))
            ->assertOk()
            ->assertViewHas('lmsCourses', []);

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Failed to fetch LMS courses: cURL error 28: Operation timed out');
    }

    public function test_edit_dengan_lms_tak_tersedia_menampilkan_pilihan_cadangan(): void
    {
        $this->konfigLms();
        Http::fake(['*' => Http::response([], 503)]);
        $program = $this->program(['lms_course_id' => 42]);

        $this->actingAs($this->admin)->get(route('admin.program.edit', $program->id))
            ->assertOk()
            ->assertSee('Course ID:', false)
            ->assertSee('(LMS tidak tersedia)', false);
    }

    // ------------------------------------------------------------------
    // Simpan program (store)
    // ------------------------------------------------------------------

    public function test_store_data_minimum_memakai_nilai_bawaan(): void
    {
        $this->simpan()
            ->assertRedirect(route('admin.program.index'))
            ->assertSessionHas('success', 'Program berhasil ditambahkan');

        $program = Program::where('title', 'Pelatihan K3 Umum')->firstOrFail();

        $this->assertSame('pelatihan-k3-umum', $program->slug);
        $this->assertSame(1500000, (int) $program->harga);
        $this->assertSame(500000, (int) $program->harga_dp);
        $this->assertSame('<p>Deskripsi</p>', $program->content);
        $this->assertSame('active', $program->status);
        $this->assertSame('online', $program->tipe_pelaksanaan);
        $this->assertSame([], $program->content_images);
        $this->assertNull($program->rundown);
        $this->assertNull($program->link);
        $this->assertNull($program->category_id);
        $this->assertNull($program->schema_id);
        $this->assertNull($program->kurikulum);
        $this->assertNull($program->start_date);
        $this->assertNull($program->end_date);
        $this->assertNull($program->meta_title);
        $this->assertNull($program->meta_description);
        $this->assertNull($program->meta_keywords);
        $this->assertNull($program->meta_pixel_id);
        $this->assertNull($program->lms_course_id);
        $this->assertSame(0, $program->schedules()->count());
    }

    public function test_store_menyimpan_gambar_dengan_nama_buatan_server(): void
    {
        $this->simpan(['rundown' => UploadedFile::fake()->image('rundown asli.png')]);

        $program = Program::firstOrFail();

        // image: <tanggal-jam>_<hash>.<ext>; rundown: <tanggal-jam>_RD_<hash>.<ext>
        // (tanggal-jam memakai time() asli sehingga hanya bentuknya yang dikunci)
        $this->assertMatchesRegularExpression('/^\d{14}_[A-Za-z0-9]{40}\.jpg$/', $program->image);
        $this->assertMatchesRegularExpression('/^\d{14}_RD_[A-Za-z0-9]{40}\.png$/', $program->rundown);
        $this->assertFileExists($this->berkasProgram($program->image));
        $this->assertFileExists($this->berkasProgram($program->rundown));
        $this->assertStringNotContainsString('sampul', $program->image);
        $this->assertStringNotContainsString('asli', $program->rundown);
    }

    public function test_store_semua_field_tersimpan(): void
    {
        $kategori = Category::create(['name' => 'Kat', 'slug' => 'kat']);
        $skema = Schema::create(['jenis' => 'KKNI', 'nomor' => '1', 'judul' => 'Skema', 'status' => 'active']);
        $kurikulum = json_encode([['judul' => 'Modul Pengantar Satu', 'materi' => ['A', 'B']]]);

        $this->simpan([
            'link' => 'daftar-k3',
            'tipe_pelaksanaan' => 'hybrid',
            'category_id' => $kategori->id,
            'schema_id' => $skema->id,
            'curriculum' => $kurikulum,
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-05',
            'meta_title' => 'Judul Meta',
            'meta_description' => 'Deskripsi meta',
            'meta_keywords' => 'k3, kerja',
            'meta_pixel_id' => '1234567890',
            'content_images' => ['program-content/a.png', 'program-content/b.png'],
        ])->assertSessionHasNoErrors();

        $program = Program::firstOrFail();

        $this->assertSame('daftar-k3', $program->link);
        $this->assertSame('hybrid', $program->tipe_pelaksanaan);
        $this->assertSame($kategori->id, (int) $program->category_id);
        $this->assertSame($skema->id, (int) $program->schema_id);
        $this->assertSame('2026-06-01', $program->start_date);
        $this->assertSame('2026-06-05', $program->end_date);
        $this->assertSame('Judul Meta', $program->meta_title);
        $this->assertSame('Deskripsi meta', $program->meta_description);
        $this->assertSame('k3, kerja', $program->meta_keywords);
        $this->assertSame('1234567890', $program->meta_pixel_id);
        $this->assertSame(['program-content/a.png', 'program-content/b.png'], $program->content_images);

        // Hanya isi kurikulum yang dikunci di sini (bentuk penyimpanannya tidak).
        $mentah = \DB::table('programs')->where('id', $program->id)->value('kurikulum');
        $this->assertStringContainsString('Modul Pengantar Satu', $mentah);
    }

    public function test_store_tanggal_selesai_boleh_sama_dengan_tanggal_mulai(): void
    {
        $this->simpan(['start_date' => '2026-06-01', 'end_date' => '2026-06-01'])->assertSessionHasNoErrors();

        $this->assertSame(1, Program::count());
    }

    public function test_store_slug_dibuat_unik_dari_judul_dengan_akhiran_mulai_dari_2(): void
    {
        $this->simpan(['title' => 'Kelas Sama']);
        $this->simpan(['title' => 'Kelas Sama', 'image' => UploadedFile::fake()->image('b.jpg')]);

        $this->assertSame(['kelas-sama', 'kelas-sama-2'], Program::orderBy('id')->pluck('slug')->all());
    }

    public function test_store_sanitasi_konten_editor_lewat_model(): void
    {
        $this->simpan(['content' => '<p>Aman</p><script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script', Program::firstOrFail()->content);
        $this->assertStringContainsString('Aman', Program::firstOrFail()->content);
    }

    public function test_store_dengan_kursus_lms_membuat_jadwal_belajar_mandiri(): void
    {
        Carbon::setTestNow('2026-05-01 08:30:00');

        $this->simpan(['lms_course_id' => 55])->assertSessionHas('success');

        $program = Program::firstOrFail();
        $this->assertSame(55, (int) $program->lms_course_id);

        $jadwal = $program->schedules()->get();
        $this->assertCount(1, $jadwal);
        $this->assertSame('2026-05-01 08:30:00', $jadwal[0]->start_time->format('Y-m-d H:i:s'));
        $this->assertSame('2036-05-01 08:30:00', $jadwal[0]->end_time->format('Y-m-d H:i:s'));
        $this->assertSame(99999, (int) $jadwal[0]->quota);
        $this->assertSame('open', $jadwal[0]->status);
        $this->assertSame('Online Self-Paced Learning - Belajar Mandiri', $jadwal[0]->notes);
    }

    public function test_store_tanpa_kursus_lms_atau_kursus_nol_tidak_membuat_jadwal(): void
    {
        $this->simpan();
        $this->simpan(['title' => 'Nol', 'lms_course_id' => 0, 'image' => UploadedFile::fake()->image('n.jpg')]);

        $this->assertSame(0, ProgramSchedule::count());
    }

    /**
     * @dataProvider payloadTidakValid
     */
    public function test_store_menolak_data_tidak_valid(array $override, array $hapus, string $kolom): void
    {
        $data = $this->payload($override);
        foreach ($hapus as $key) {
            unset($data[$key]);
        }

        $this->actingAs($this->admin)->from(route('admin.program.create'))
            ->post(route('admin.program.store'), $data)
            ->assertRedirect(route('admin.program.create'))
            ->assertSessionHasErrors($kolom);

        $this->assertSame(0, Program::count());
        $this->assertSame([], File::glob($this->publicDir.'/image/program/*'));
    }

    public static function payloadTidakValid(): array
    {
        return [
            'judul wajib' => [[], ['title'], 'title'],
            'harga wajib' => [[], ['harga'], 'harga'],
            'isi wajib' => [[], ['content'], 'content'],
            'status wajib' => [[], ['status'], 'status'],
            'harga dp wajib' => [[], ['harga_dp'], 'harga_dp'],
            'gambar wajib' => [[], ['image'], 'image'],
            'gambar harus gambar' => [['image' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], [], 'image'],
            'gambar maks 2 MB' => [['image' => UploadedFile::fake()->image('besar.jpg')->size(2049)], [], 'image'],
            'gambar webp ditolak' => [['image' => UploadedFile::fake()->create('a.webp', 10, 'image/webp')], [], 'image'],
            'rundown harus gambar' => [['rundown' => UploadedFile::fake()->create('r.pdf', 10, 'application/pdf')], [], 'rundown'],
            'rundown maks 2 MB' => [['rundown' => UploadedFile::fake()->image('r.png')->size(2049)], [], 'rundown'],
            'tautan maks 255' => [['link' => str_repeat('a', 256)], [], 'link'],
            'tipe pelaksanaan terbatas' => [['tipe_pelaksanaan' => 'campuran'], [], 'tipe_pelaksanaan'],
            'kategori harus ada' => [['category_id' => 9999], [], 'category_id'],
            'skema harus ada' => [['schema_id' => 9999], [], 'schema_id'],
            'kurikulum harus json' => [['curriculum' => '{bukan json'], [], 'curriculum'],
            'tanggal mulai harus tanggal' => [['start_date' => 'bukan-tanggal'], [], 'start_date'],
            'tanggal selesai tidak boleh sebelum mulai' => [['start_date' => '2026-06-05', 'end_date' => '2026-06-01'], [], 'end_date'],
            'meta judul maks 255' => [['meta_title' => str_repeat('a', 256)], [], 'meta_title'],
            'pixel maks 50' => [['meta_pixel_id' => str_repeat('1', 51)], [], 'meta_pixel_id'],
            'kursus lms harus bilangan bulat' => [['lms_course_id' => 'abc'], [], 'lms_course_id'],
            'gambar konten harus larik' => [['content_images' => 'tunggal'], [], 'content_images'],
        ];
    }

    public function test_store_pesan_kesalahan_memakai_terjemahan_bawaan_laravel(): void
    {
        $this->actingAs($this->admin)->from(route('admin.program.create'))
            ->post(route('admin.program.store'), [])
            ->assertSessionHasErrors(['title', 'harga', 'content', 'image', 'status', 'harga_dp']);

        $errors = session('errors')->getBag('default');
        $this->assertSame(trans('validation.required', ['attribute' => 'title']), $errors->first('title'));
        $this->assertSame(trans('validation.required', ['attribute' => 'harga dp']), $errors->first('harga_dp'));
        $this->assertSame(
            ['title', 'harga', 'content', 'image', 'status', 'harga_dp'],
            array_values(array_intersect(array_keys($errors->toArray()), ['title', 'harga', 'content', 'image', 'status', 'harga_dp'])),
        );
        $this->assertCount(6, $errors->keys());
    }

    public function test_store_masukan_lama_dikembalikan_saat_validasi_gagal(): void
    {
        $this->actingAs($this->admin)->from(route('admin.program.create'))
            ->post(route('admin.program.store'), ['title' => 'Tersisa', 'harga' => 100])
            ->assertRedirect(route('admin.program.create'))
            ->assertSessionHasInput('title', 'Tersisa')
            ->assertSessionHasInput('harga', 100);
    }

    // ------------------------------------------------------------------
    // Ubah program (update)
    // ------------------------------------------------------------------

    public function test_update_mengganti_data_dan_mempertahankan_slug_serta_gambar_lama(): void
    {
        $program = $this->program([
            'title' => 'Judul Lama', 'image' => 'lama.jpg', 'rundown' => 'lama_rd.jpg',
            'link' => 'tautan-lama', 'tipe_pelaksanaan' => 'offline',
        ]);
        $slug = $program->slug;
        $kategori = Category::create(['name' => 'Kat', 'slug' => 'kat']);

        $this->ubah($program, $this->dataUbah([
            'link' => 'tautan-baru',
            'tipe_pelaksanaan' => 'hybrid',
            'category_id' => $kategori->id,
            'meta_title' => 'Meta Baru',
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-03',
        ]))
            ->assertRedirect(route('admin.program.index'))
            ->assertSessionHas('success', 'Program berhasil diperbarui');

        $program->refresh();

        $this->assertSame('Judul Baru', $program->title);
        $this->assertSame($slug, $program->slug);
        $this->assertSame(2000000, (int) $program->harga);
        $this->assertSame(600000, (int) $program->harga_dp);
        $this->assertSame('<p>Baru</p>', $program->content);
        $this->assertSame('inactive', $program->status);
        $this->assertSame('tautan-baru', $program->link);
        $this->assertSame('hybrid', $program->tipe_pelaksanaan);
        $this->assertSame($kategori->id, (int) $program->category_id);
        $this->assertSame('Meta Baru', $program->meta_title);
        $this->assertSame('2026-07-01', $program->start_date);
        $this->assertSame('2026-07-03', $program->end_date);
        $this->assertSame('lama.jpg', $program->image);
        $this->assertSame('lama_rd.jpg', $program->rundown);
    }

    public function test_update_tanpa_field_opsional_mengosongkan_nilainya_tetapi_tipe_dipertahankan(): void
    {
        $kategori = Category::create(['name' => 'Kat', 'slug' => 'kat']);
        $program = $this->program([
            'tipe_pelaksanaan' => 'offline',
            'category_id' => $kategori->id,
            'link' => 'ada',
            'content_images' => ['program-content/a.png'],
            'meta_title' => 'Ada',
            'meta_pixel_id' => '99',
            'lms_course_id' => 5,
            'start_date' => '2026-01-01',
        ]);
        $program->kurikulum = ['x'];
        $program->save();

        $this->ubah($program, $this->dataUbah())->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame('offline', $program->tipe_pelaksanaan);
        $this->assertNull($program->category_id);
        $this->assertNull($program->link);
        $this->assertSame([], $program->content_images);
        $this->assertNull($program->meta_pixel_id);
        $this->assertNull($program->lms_course_id);
        $this->assertNull($program->start_date);
        // Kurikulum dan meta SEO tidak punya input di form admin: tidak dikirim berarti
        // "jangan diubah", bukan "kosongkan" (lihat test_update_tidak_menghapus_...).
        $this->assertSame('Ada', $program->meta_title);
        $this->assertSame(['x'], $program->kurikulum);
    }

    public function test_update_tidak_menghapus_kurikulum_dan_meta_seo_yang_tidak_ada_di_form(): void
    {
        $program = $this->program([
            'meta_title' => 'Judul SEO',
            'meta_description' => 'Deskripsi SEO',
            'meta_keywords' => 'k3, k3 umum',
        ]);
        $kurikulum = [['judul' => 'Modul Satu', 'materi' => ['A', 'B']]];
        $program->kurikulum = $kurikulum;
        $program->save();

        // Persis seperti form admin: tanpa curriculum, meta_title, meta_description, meta_keywords
        $this->ubah($program, $this->dataUbah(['title' => 'Judul Baru']))->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame('Judul Baru', $program->title);
        $this->assertSame($kurikulum, $program->kurikulum);
        $this->assertSame('Judul SEO', $program->meta_title);
        $this->assertSame('Deskripsi SEO', $program->meta_description);
        $this->assertSame('k3, k3 umum', $program->meta_keywords);
    }

    public function test_update_yang_mengirim_kurikulum_dan_meta_tetap_mengubahnya(): void
    {
        $program = $this->program(['meta_title' => 'Lama']);
        $program->kurikulum = [['judul' => 'Lama']];
        $program->save();
        $baru = [['judul' => 'Modul Baru', 'materi' => ['X']]];

        $this->ubah($program, $this->dataUbah([
            'curriculum' => json_encode($baru),
            'meta_title' => 'Baru',
            'meta_description' => 'Desk Baru',
            'meta_keywords' => 'kata',
        ]))->assertSessionHasNoErrors();

        $program->refresh();
        // Hanya isi yang dikunci (bentuk encode ditangani PR perbaikan kurikulum terpisah)
        $this->assertStringContainsString('Modul Baru', (string) \DB::table('programs')->where('id', $program->id)->value('kurikulum'));
        $this->assertStringNotContainsString('Lama', (string) \DB::table('programs')->where('id', $program->id)->value('kurikulum'));
        $this->assertSame('Baru', $program->meta_title);
        $this->assertSame('Desk Baru', $program->meta_description);
        $this->assertSame('kata', $program->meta_keywords);
    }

    public function test_update_yang_mengirim_kurikulum_dan_meta_kosong_menghapusnya(): void
    {
        $program = $this->program(['meta_title' => 'Lama', 'meta_description' => 'D', 'meta_keywords' => 'K']);
        $program->kurikulum = [['judul' => 'Lama']];
        $program->save();

        $this->ubah($program, $this->dataUbah([
            'curriculum' => '',
            'meta_title' => '',
            'meta_description' => '',
            'meta_keywords' => '',
        ]))->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertNull($program->kurikulum);
        $this->assertNull($program->meta_title);
        $this->assertNull($program->meta_description);
        $this->assertNull($program->meta_keywords);
    }

    public function test_update_mengganti_gambar_dan_menghapus_berkas_lama(): void
    {
        File::makeDirectory($this->publicDir.'/image/program', 0755, true);
        File::put($this->berkasProgram('lama.jpg'), 'x');
        File::put($this->berkasProgram('lama_rd.jpg'), 'x');
        $program = $this->program(['image' => 'lama.jpg', 'rundown' => 'lama_rd.jpg']);

        $this->ubah($program, $this->dataUbah([
            'image' => UploadedFile::fake()->image('baru.png'),
            'rundown' => UploadedFile::fake()->image('rd-baru.png'),
        ]))->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertMatchesRegularExpression('/^\d{14}_[A-Za-z0-9]{40}\.png$/', $program->image);
        $this->assertMatchesRegularExpression('/^\d{14}_RD_[A-Za-z0-9]{40}\.png$/', $program->rundown);
        $this->assertFileExists($this->berkasProgram($program->image));
        $this->assertFileExists($this->berkasProgram($program->rundown));
        $this->assertFileDoesNotExist($this->berkasProgram('lama.jpg'));
        $this->assertFileDoesNotExist($this->berkasProgram('lama_rd.jpg'));
    }

    public function test_update_mengganti_gambar_saat_berkas_lama_tidak_ada_di_disk(): void
    {
        $program = $this->program(['image' => 'hilang.jpg']);

        $this->ubah($program, $this->dataUbah(['image' => UploadedFile::fake()->image('baru.jpg')]))
            ->assertSessionHasNoErrors();

        $this->assertNotSame('hilang.jpg', $program->refresh()->image);
        $this->assertFileExists($this->berkasProgram($program->image));
    }

    public function test_update_hanya_rundown_baru_gambar_utama_tetap(): void
    {
        File::makeDirectory($this->publicDir.'/image/program', 0755, true);
        File::put($this->berkasProgram('utama.jpg'), 'x');
        $program = $this->program(['image' => 'utama.jpg']);

        $this->ubah($program, $this->dataUbah(['rundown' => UploadedFile::fake()->image('rd.jpg')]));

        $program->refresh();
        $this->assertSame('utama.jpg', $program->image);
        $this->assertFileExists($this->berkasProgram('utama.jpg'));
        $this->assertStringContainsString('_RD_', $program->rundown);
    }

    public function test_update_gambar_dan_rundown_opsional(): void
    {
        $program = $this->program();

        $this->ubah($program, $this->dataUbah())->assertSessionHasNoErrors();

        $this->assertNull($program->refresh()->image);
        $this->assertNull($program->rundown);
    }

    /**
     * @dataProvider dataUbahTidakValid
     */
    public function test_update_menolak_data_tidak_valid(array $override, array $hapus, string $kolom): void
    {
        $program = $this->program(['title' => 'Asli']);
        $data = $this->dataUbah($override);
        foreach ($hapus as $key) {
            unset($data[$key]);
        }

        $this->actingAs($this->admin)->from(route('admin.program.edit', $program->id))
            ->put(route('admin.program.update', $program->id), $data)
            ->assertRedirect(route('admin.program.edit', $program->id))
            ->assertSessionHasErrors($kolom);

        $this->assertSame('Asli', $program->refresh()->title);
    }

    public static function dataUbahTidakValid(): array
    {
        return [
            'judul wajib' => [[], ['title'], 'title'],
            'harga wajib' => [[], ['harga'], 'harga'],
            'isi wajib' => [[], ['content'], 'content'],
            'status wajib' => [[], ['status'], 'status'],
            'harga dp wajib' => [[], ['harga_dp'], 'harga_dp'],
            'gambar harus gambar' => [['image' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], [], 'image'],
            'gambar maks 2 MB' => [['image' => UploadedFile::fake()->image('b.jpg')->size(2049)], [], 'image'],
            'rundown harus gambar' => [['rundown' => UploadedFile::fake()->create('r.pdf', 10, 'application/pdf')], [], 'rundown'],
            'tipe pelaksanaan terbatas' => [['tipe_pelaksanaan' => 'campuran'], [], 'tipe_pelaksanaan'],
            'kategori harus ada' => [['category_id' => 9999], [], 'category_id'],
            'skema harus ada' => [['schema_id' => 9999], [], 'schema_id'],
            'kurikulum harus json' => [['curriculum' => 'bukan json'], [], 'curriculum'],
            'tanggal selesai tidak boleh sebelum mulai' => [['start_date' => '2026-06-05', 'end_date' => '2026-06-01'], [], 'end_date'],
            'pixel maks 50' => [['meta_pixel_id' => str_repeat('1', 51)], [], 'meta_pixel_id'],
            'kursus lms harus bilangan bulat' => [['lms_course_id' => 'abc'], [], 'lms_course_id'],
            'status jadwal terbatas' => [['schedule_status' => ['draft', 'tidak-dikenal']], [], 'schedule_status.1'],
            'kuota jadwal bilangan bulat' => [['schedule_quota' => [5, 'banyak']], [], 'schedule_quota.1'],
            'kuota jadwal minimal 1' => [['schedule_quota' => [0]], [], 'schedule_quota.0'],
        ];
    }

    public function test_update_tidak_menyentuh_jadwal_meski_ada_field_jadwal(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2026-09-01 09:00:00', 'open', 10);

        $this->ubah($program, $this->dataUbah([
            'schedule_quota' => [99],
            'schedule_status' => ['closed'],
            'schedule_start_time' => [null],
            'schedule_end_time' => [null],
        ]))->assertSessionHasNoErrors();

        $jadwal->refresh();
        $this->assertSame(10, (int) $jadwal->quota);
        $this->assertSame('open', $jadwal->status);
        $this->assertSame(1, $program->schedules()->count());
    }

    public function test_update_dengan_waktu_jadwal_valid_berhasil_dan_jadwal_tidak_berubah(): void
    {
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2026-09-01 09:00:00', 'open', 10);

        // Format datetime-local ("Y-m-dTH:i") dan format biasa ("Y-m-d H:i:s")
        $this->ubah($program, $this->dataUbah([
            'schedule_start_time' => ['2026-10-01T09:00', '2026-11-01 09:00:00'],
            'schedule_end_time' => ['2026-10-02T17:00', '2026-11-02 17:00:00'],
        ]))->assertRedirect(route('admin.program.index'))->assertSessionHasNoErrors();

        $this->assertSame('Judul Baru', $program->refresh()->title);
        $jadwal->refresh();
        $this->assertSame('2026-09-01 09:00:00', $jadwal->start_time->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-02 09:00:00', $jadwal->end_time->format('Y-m-d H:i:s'));
        $this->assertSame(1, $program->schedules()->count());
    }

    public function test_update_dengan_waktu_jadwal_kosong_tetap_diterima(): void
    {
        $program = $this->program();

        $this->ubah($program, $this->dataUbah([
            'schedule_start_time' => ['', null],
            'schedule_end_time' => ['', null],
        ]))->assertRedirect(route('admin.program.index'))->assertSessionHasNoErrors();

        $this->assertSame('Judul Baru', $program->refresh()->title);
    }

    /**
     * @dataProvider dataWaktuJadwalTidakValid
     */
    public function test_update_dengan_waktu_jadwal_tidak_valid_ditolak_bukan_500(array $override, string $kolom): void
    {
        $program = $this->program(['title' => 'Asli']);

        $this->actingAs($this->admin)->from(route('admin.program.edit', $program->id))
            ->put(route('admin.program.update', $program->id), $this->dataUbah($override))
            ->assertRedirect(route('admin.program.edit', $program->id))
            ->assertSessionHasErrors($kolom);

        $this->assertSame('Asli', $program->refresh()->title);
    }

    public static function dataWaktuJadwalTidakValid(): array
    {
        return [
            'waktu mulai bukan tanggal' => [['schedule_start_time' => ['2026-10-01T09:00', 'bukan tanggal']], 'schedule_start_time.1'],
            'waktu selesai bukan tanggal' => [['schedule_end_time' => ['bukan tanggal']], 'schedule_end_time.0'],
        ];
    }

    public function test_update_dengan_kursus_lms_membuat_jadwal_hanya_bila_belum_ada(): void
    {
        Carbon::setTestNow('2026-05-01 08:30:00');
        $program = $this->program();

        $this->ubah($program, $this->dataUbah(['lms_course_id' => 8]))->assertSessionHasNoErrors();
        $this->assertSame(8, (int) $program->refresh()->lms_course_id);
        $this->assertSame(1, $program->schedules()->count());

        $jadwal = $program->schedules()->first();
        $this->assertSame('2026-05-01 08:30:00', $jadwal->start_time->format('Y-m-d H:i:s'));
        $this->assertSame('2036-05-01 08:30:00', $jadwal->end_time->format('Y-m-d H:i:s'));
        $this->assertSame(99999, (int) $jadwal->quota);
        $this->assertSame('open', $jadwal->status);
        $this->assertSame('Online Self-Paced Learning - Belajar Mandiri', $jadwal->notes);

        // Simpan ulang: tidak digandakan
        $this->ubah($program, $this->dataUbah(['lms_course_id' => 8]));
        $this->assertSame(1, $program->schedules()->count());
    }

    public function test_update_dengan_kursus_lms_tidak_menambah_jadwal_bila_sudah_ada_jadwal_lain(): void
    {
        $program = $this->program();
        $this->jadwal($program, '2026-09-01 09:00:00', 'closed');

        $this->ubah($program, $this->dataUbah(['lms_course_id' => 8]));

        $this->assertSame(1, $program->schedules()->count());
        $this->assertSame('closed', $program->schedules()->first()->status);
    }

    public function test_update_dengan_kursus_lms_membuat_jadwal_bila_yang_ada_hanya_yang_sudah_dihapus(): void
    {
        $program = $this->program();
        $this->jadwal($program, '2026-09-01 09:00:00')->delete();

        $this->ubah($program, $this->dataUbah(['lms_course_id' => 8]));

        $this->assertSame(1, $program->schedules()->count());
        $this->assertSame(2, $program->schedules()->withTrashed()->count());
    }

    public function test_update_program_tidak_ada_404(): void
    {
        $this->actingAs($this->admin)->put(route('admin.program.update', 9999), $this->dataUbah())->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Hapus program (destroy)
    // ------------------------------------------------------------------

    public function test_destroy_menghapus_program_jadwal_dan_semua_berkas(): void
    {
        File::makeDirectory($this->publicDir.'/image/program', 0755, true);
        File::put($this->berkasProgram('sampul.jpg'), 'x');
        File::put($this->berkasProgram('rd.jpg'), 'x');
        Storage::disk('public')->put('program-content/a.png', 'x');
        Storage::disk('public')->put('program-content/b.png', 'x');
        Storage::disk('public')->put('program-content/lain.png', 'x');

        $program = $this->program([
            'image' => 'sampul.jpg', 'rundown' => 'rd.jpg',
            'content_images' => ['program-content/a.png', 'program-content/b.png', 'program-content/tidak-ada.png'],
        ]);
        $jadwal1 = $this->jadwal($program, '2026-09-01 09:00:00');
        $jadwal2 = $this->jadwal($program, '2026-10-01 09:00:00', 'closed');
        $lain = $this->program(['title' => 'Program Lain']);
        $jadwalLain = $this->jadwal($lain, '2026-09-01 09:00:00');

        $this->actingAs($this->admin)->from(route('admin.program.index'))
            ->delete(route('admin.program.destroy', $program->id))
            ->assertRedirect(route('admin.program.index'))
            ->assertSessionHas('success', 'Program berhasil dihapus');

        $this->assertSoftDeleted('programs', ['id' => $program->id]);
        $this->assertSoftDeleted('program_schedules', ['id' => $jadwal1->id]);
        $this->assertSoftDeleted('program_schedules', ['id' => $jadwal2->id]);
        $this->assertNotSoftDeleted('programs', ['id' => $lain->id]);
        $this->assertNotSoftDeleted('program_schedules', ['id' => $jadwalLain->id]);

        $this->assertFileDoesNotExist($this->berkasProgram('sampul.jpg'));
        $this->assertFileDoesNotExist($this->berkasProgram('rd.jpg'));
        Storage::disk('public')->assertMissing('program-content/a.png');
        Storage::disk('public')->assertMissing('program-content/b.png');
        Storage::disk('public')->assertExists('program-content/lain.png');
    }

    public function test_destroy_program_tanpa_berkas_tetap_berhasil(): void
    {
        $program = $this->program(['image' => 'hilang.jpg', 'rundown' => 'hilang_rd.jpg']);

        $this->actingAs($this->admin)->from(route('admin.program.index'))
            ->delete(route('admin.program.destroy', $program->id))
            ->assertSessionHas('success', 'Program berhasil dihapus');

        $this->assertSoftDeleted('programs', ['id' => $program->id]);
    }

    public function test_destroy_gagal_membatalkan_transaksi_dan_menampilkan_pesan_bahaya(): void
    {
        Log::spy();
        $program = $this->program();
        $jadwal = $this->jadwal($program, '2026-09-01 09:00:00');

        Program::deleting(function () {
            throw new \RuntimeException('simulasi gagal');
        });

        $this->actingAs($this->admin)->from(route('admin.program.index'))
            ->delete(route('admin.program.destroy', $program->id))
            ->assertRedirect(route('admin.program.index'))
            ->assertSessionHas('danger', 'Gagal menghapus program. Silakan coba lagi.')
            ->assertSessionMissing('success');

        $this->assertNotSoftDeleted('programs', ['id' => $program->id]);
        $this->assertNotSoftDeleted('program_schedules', ['id' => $jadwal->id]);
        Log::shouldHaveReceived('error')->once()->with('Failed to delete program', ['id' => $program->id, 'error' => 'simulasi gagal']);
    }

    public function test_destroy_program_tidak_ada_404(): void
    {
        $this->actingAs($this->admin)->delete(route('admin.program.destroy', 9999))->assertNotFound();
    }
}
