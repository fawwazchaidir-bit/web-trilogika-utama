<?php

namespace Tests\Feature\Security\DataTables;

use App\Http\Controllers\DataSertifikasiController;
use App\Models\Article;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\Schema;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * TUGAS 2.6 (W6): DataTables server-side untuk User, Program, Artikel, Portofolio,
 * Skema, Testimoni, dan Data Sertifikasi. Isi kolom harus tetap sama seperti sebelumnya.
 */
class AdminDataTablesTest extends TestCase
{
    use DataTableFixtures;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bekukanWaktu();
        $this->admin = $this->buatSuperAdmin();
    }

    // ==================================================================
    // User  (/admin/user dan /admin/get-user)
    // ==================================================================

    private function kolomUser(): array
    {
        return [
            ['data' => 'DT_RowIndex'],
            ['data' => 'name'],
            ['data' => 'email'],
            ['data' => 'role', 'orderable' => false, 'searchable' => false],
            ['data' => 'action'],
        ];
    }

    public function test_user_paging_search_sort_dan_isi_kolom(): void
    {
        $this->buatDataPengguna(12);   // + 1 super admin = 13 user

        $res = $this->ambilDt('/admin/user', $this->paramDt($this->kolomUser(), 0, 5, '', 0, 'desc'), null, [User::class]);
        $rows = $this->assertStrukturDt($res, 13, 13, 5);
        $this->assertSame(5, $this->hidrasi[User::class] ?? 0, 'Semua user dimuat ke PHP');
        $this->assertSame('Admin Utama', $rows[0]['name']);          // terbaru di atas
        $this->assertSame(range(1, 5), array_column($rows, 'DT_RowIndex'));
        $this->assertSame(range(11, 13), array_column(
            $this->ambilDt('/admin/user', $this->paramDt($this->kolomUser(), 10, 5))->json('data'),
            'DT_RowIndex'
        ));
        $this->assertSqlTanpaKolomTurunan();

        $cari = $this->assertStrukturDt($this->ambilDt('/admin/user', $this->paramDt($this->kolomUser(), 0, 10, 'Pengguna-07')), 13, 1, 1);
        $this->assertSame('pengguna7@example.com', $cari[0]['email']);

        // Klik kolom nama sungguh-sungguh mengurutkan (bukan sekadar urutan created_at)
        $asc = $this->ambilDt('/admin/user', $this->paramDt($this->kolomUser(), 0, 3, '', 1, 'asc'))->json('data');
        $this->assertSame(['Admin Utama', 'Pengguna-01', 'Pengguna-02'], array_column($asc, 'name'));

        // Badge role & tombol aksi tetap sama
        $semua = collect($this->ambilDt('/admin/user', $this->paramDt($this->kolomUser(), 0, 50))->json('data'))->keyBy('name');
        $this->assertStringContainsString('bg-danger">Super-admin<', $semua['Admin Utama']['role']);
        $this->assertStringContainsString('bg-primary">Admin<', $semua['Pengguna-02']['role']);   // 2 % 3 = 2 -> admin
        $this->assertStringContainsString('bg-success">Alumni<', $semua['Pengguna-03']['role']);  // 3 % 3 = 0 -> alumni
        $this->assertStringContainsString('btn-edit-role', $semua['Pengguna-02']['action']);
        $this->assertStringContainsString('deleteUser('.$semua['Pengguna-02']['id'].')', $semua['Pengguna-02']['action']);
        $this->assertStringNotContainsString('deleteUser', $semua['Admin Utama']['action']);      // tidak bisa hapus diri sendiri
    }

    public function test_user_hash_password_tidak_bisa_dicari_lewat_datatables(): void
    {
        $this->buatDataPengguna(3);

        $kolom = array_merge($this->kolomUser(), [['data' => 'password'], ['data' => 'remember_token']]);
        $res = $this->ambilDt('/admin/user', $this->paramDt($kolom, 0, 10, '$2y$'));

        // Hash bcrypt diawali "$2y$"; kalau password ikut dicari, semua baris cocok
        $this->assertStrukturDt($res, 4, 0, 0);
        $res = $this->ambilDt('/admin/user', $this->paramDt($kolom, 0, 10, '', 5, 'asc'));
        $res->assertOk();
        $this->assertStringNotContainsString('"password"', implode("\n", $this->sqlLog));
    }

    public static function urlUserProvider(): array
    {
        return [
            'index' => ['/admin/user'],
            'get-user' => ['/admin/get-user'],
        ];
    }

    /**
     * Nama kolom berprefiks tabel (users.password) dulu lolos dari blacklist. Password
     * diset lewat DB::table karena cast "hashed" di model meng-hash ulang nilai dari model.
     *
     * @dataProvider urlUserProvider
     */
    public function test_user_password_tidak_bisa_dicari_lewat_nama_kolom_berprefiks(string $url): void
    {
        $this->buatDataPengguna(6);
        // Pengguna-03 (alumni) dan -02 (admin) -> role id 2 ikut terjangkau di /admin/get-user
        \Illuminate\Support\Facades\DB::table('users')->where('email', 'pengguna3@example.com')
            ->update(['password' => 'ZZQ-UNIQUE-HASH-123', 'remember_token' => 'ZZQ-UNIQUE-TOKEN-456']);

        foreach (['password', 'users.password', '`users`.`password`', 'remember_token', 'users.remember_token'] as $nama) {
            $kolom = array_merge($this->kolomUser(), [['data' => $nama]]);
            $res = $this->ambilDt($url, $this->paramDt($kolom, 0, 10, 'ZZQ-UNIQUE'));
            $res->assertOk();
            $this->assertSame(0, $res->json('recordsFiltered'), "kolom {$nama} tidak boleh bisa dicari");
            $this->assertEmpty($res->json('data'));

            // Pencarian per kolom (columns[i][search][value]) juga ditutup
            $param = $this->paramDt($kolom, 0, 10);
            $param['columns'][count($kolom) - 1]['search']['value'] = 'ZZQ-UNIQUE';
            // Kolom terlarang diabaikan: hasil tidak boleh menyempit (menyempit = oracle hash)
            $res = $this->ambilDt($url, $param);
            $this->assertSame($res->json('recordsTotal'), $res->json('recordsFiltered'), "pencarian per kolom {$nama}");
        }
    }

    public function test_get_user_hanya_user_dengan_role_id_2(): void
    {
        $this->buatDataPengguna(12);

        $res = $this->ambilDt('/admin/get-user', $this->paramDt($this->kolomUser(), 0, 3, '', 0, 'asc'), null, [User::class]);
        $rows = $this->assertStrukturDt($res, 4, 4, 3);
        $this->assertSame(3, $this->hidrasi[User::class] ?? 0);
        $this->assertSame(['Pengguna-11', 'Pengguna-08', 'Pengguna-05'], array_column($rows, 'name'));
        $this->assertStringContainsString('unit-kompetensi', $rows[0]['action']);

        $cari = $this->assertStrukturDt($this->ambilDt('/admin/get-user', $this->paramDt($this->kolomUser(), 0, 10, 'Pengguna-08')), 4, 1, 1);
        $this->assertSame('Pengguna-08', $cari[0]['name']);

        // Pengguna-07 punya role guest -> tidak termasuk
        $this->assertStrukturDt($this->ambilDt('/admin/get-user', $this->paramDt($this->kolomUser(), 0, 10, 'Pengguna-07')), 4, 0, 0);
    }

    // ==================================================================
    // Program  (/admin/program)
    // ==================================================================

    private function kolomProgram(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'orderable' => false, 'searchable' => false],
            ['data' => 'title', 'name' => 'title'],
            ['data' => 'created_at', 'name' => 'created_at'],
            ['data' => 'jadwal_info', 'name' => 'jadwal_info', 'orderable' => false, 'searchable' => false],
            ['data' => 'status', 'name' => 'status'],
            ['data' => 'image', 'name' => 'image', 'orderable' => false, 'searchable' => false],
            ['data' => 'action', 'name' => 'action', 'orderable' => false, 'searchable' => false],
        ];
    }

    public function test_program_server_side_filter_dan_isi_kolom(): void
    {
        $this->buatDataPendaftaran();   // 4 program aktif + 1 sudah dihapus (soft delete)

        $res = $this->ambilDt('/admin/program', $this->paramDt($this->kolomProgram(), 0, 2, '', 2, 'desc'), null, [Program::class]);
        $rows = $this->assertStrukturDt($res, 4, 4, 2);
        $this->assertSame(2, $this->hidrasi[Program::class] ?? 0, 'Semua program dimuat ke PHP');
        $this->assertSame([1, 2], array_column($rows, 'DT_RowIndex'));
        $this->assertSqlTanpaKolomTurunan();

        $semua = collect($this->ambilDt('/admin/program', $this->paramDt($this->kolomProgram(), 0, 50, '', 2, 'desc'))->json('data'))->keyBy('title');
        $this->assertCount(4, $semua);
        $this->assertArrayNotHasKey('Program Dihapus', $semua->all());

        $k3 = $semua['Pelatihan K3 Umum'];
        $this->assertSame('03-12-2026', $k3['created_at']);
        $this->assertSame('<span class="badge bg-success">Active</span>', $k3['status']);
        $this->assertSame('<span class="badge bg-info">1 Jadwal</span><br><small>10 Dec 2026</small>', $k3['jadwal_info']);
        $this->assertStringContainsString('deleteProgram('.$k3['id'].')', $k3['action']);
        $this->assertSame('<span class="badge bg-info">0 Jadwal</span><br><small>Belum ada</small>', $semua['Pelatihan Excel LMS']['jadwal_info']);

        // Pencarian, filter status, dan filter kategori
        $this->assertStrukturDt($this->ambilDt('/admin/program', $this->paramDt($this->kolomProgram(), 0, 10, 'Excel', 2, 'desc')), 4, 1, 1);
        $this->assertStrukturDt($this->ambilDt('/admin/program', $this->paramDt($this->kolomProgram(), 0, 10, '', 2, 'desc', ['status' => 'inactive'])), 0, 0, 0);
        $webinar = $this->ambilDt('/admin/program', $this->paramDt($this->kolomProgram(), 0, 10, '', 2, 'desc', ['category_id' => 13]));
        $rows = $this->assertStrukturDt($webinar, 1, 1, 1);
        $this->assertSame('Webinar Kepemimpinan', $rows[0]['title']);

        // Urut berdasarkan judul
        $asc = $this->ambilDt('/admin/program', $this->paramDt($this->kolomProgram(), 0, 10, '', 1, 'asc'))->json('data');
        $this->assertSame(
            ['Pelatihan Excel LMS', 'Pelatihan K3 Umum', 'Program Tanpa Kategori', 'Webinar Kepemimpinan'],
            array_column($asc, 'title')
        );

        // Kolom yang di-set non-searchable/orderable oleh view tidak masuk SQL
        $this->ambilDt('/admin/program', $this->paramDt($this->kolomProgram(), 0, 10, 'Program', 3, 'asc'));
        $this->assertSqlTanpaKolomTurunan();
    }

    // ==================================================================
    // Artikel & Portofolio
    // ==================================================================

    private function kolomKonten(): array
    {
        return [['data' => 'DT_RowIndex'], ['data' => 'title'], ['data' => 'image'], ['data' => 'action']];
    }

    public static function kontenProvider(): array
    {
        return [
            'artikel' => ['/admin/article', Article::class, 'admin.article.edit'],
            'portofolio' => ['/admin/portofolio', Portofolio::class, 'admin.portofolio.edit'],
        ];
    }

    /** @dataProvider kontenProvider */
    public function test_artikel_dan_portofolio_server_side(string $url, string $model, string $routeEdit): void
    {
        $this->buatDataKonten(13);

        $res = $this->ambilDt($url, $this->paramDt($this->kolomKonten(), 0, 5, '', 0, 'desc'), null, [$model]);
        $rows = $this->assertStrukturDt($res, 13, 13, 5);
        $this->assertSame(5, $this->hidrasi[$model] ?? 0, 'Semua baris dimuat ke PHP');
        $this->assertSame(['Judul-13', 'Judul-12', 'Judul-11', 'Judul-10', 'Judul-09'], array_column($rows, 'title'));
        $this->assertSame(range(1, 5), array_column($rows, 'DT_RowIndex'));
        $this->assertSqlTanpaKolomTurunan();

        // Halaman 3: nomor urut berlanjut (11, 12, 13)
        $hal3 = $this->ambilDt($url, $this->paramDt($this->kolomKonten(), 10, 5, '', 0, 'desc'))->json('data');
        $this->assertSame([11, 12, 13], array_column($hal3, 'DT_RowIndex'));
        $this->assertSame(['Judul-03', 'Judul-02', 'Judul-01'], array_column($hal3, 'title'));

        // Isi kolom
        $this->assertSame('<img src="'.asset('image/'.($model === Article::class ? 'article' : 'portofolio').'/gambar13.jpg').'" alt="Image" width="100" height="100">', $rows[0]['image']);
        $this->assertStringContainsString(route($routeEdit, $rows[0]['id']), $rows[0]['action']);
        $this->assertStringContainsString('deletePost('.$rows[0]['id'].')', $rows[0]['action']);

        // Pencarian
        $cari = $this->assertStrukturDt($this->ambilDt($url, $this->paramDt($this->kolomKonten(), 0, 10, 'Judul-11')), 13, 1, 1);
        $this->assertSame('Judul-11', $cari[0]['title']);

        // Klik kolom judul benar-benar mengurutkan (sebelumnya diabaikan karena urutan created_at lebih dulu)
        $asc = $this->ambilDt($url, $this->paramDt($this->kolomKonten(), 0, 3, '', 1, 'asc'))->json('data');
        $this->assertSame(['Judul-01', 'Judul-02', 'Judul-03'], array_column($asc, 'title'));
    }

    // ==================================================================
    // Pengurutan aman (DataTableOrder)
    // ==================================================================

    public function test_parameter_order_berbahaya_atau_tidak_dikenal_diabaikan(): void
    {
        $this->buatDataKonten(13);
        $kolom = $this->kolomKonten();

        // Arah selain asc/desc -> dinormalkan ke desc; kolom di luar daftar -> diabaikan
        $param = $this->paramDt($kolom, 0, 50, '', 1, 'asc; drop table articles; --');
        $rows = $this->ambilDt('/admin/article', $param)->assertOk()->json('data');
        $this->assertSame('Judul-13', $rows[0]['title']);
        $this->assertSame(13, Article::count());

        // Indeks kolom di luar rentang & nama kolom yang tidak ada di tabel
        $this->ambilDt('/admin/article', $this->paramDt($kolom, 0, 50, '', 99, 'asc'))->assertOk();
        $param = $this->paramDt(array_merge($kolom, [['data' => 'kolom_palsu']]), 0, 50, '', 4, 'asc');
        $this->ambilDt('/admin/article', $param)->assertOk();
        $this->assertStringNotContainsString('kolom_palsu', implode("\n", $this->sqlLog));
    }

    // ==================================================================
    // Skema
    // ==================================================================

    public function test_skema_server_side(): void
    {
        $this->buatDataKonten(13);
        $kolom = [['data' => 'DT_RowIndex'], ['data' => 'judul'], ['data' => 'nomor'], ['data' => 'jenis'], ['data' => 'action']];

        $res = $this->ambilDt('/admin/schema/get-schema', $this->paramDt($kolom, 0, 4, '', 0, 'desc'), null, [Schema::class]);
        $rows = $this->assertStrukturDt($res, 13, 13, 4);
        $this->assertSame(4, $this->hidrasi[Schema::class] ?? 0, 'Semua skema dimuat ke PHP');
        $this->assertSame(['Skema-13', 'Skema-12', 'Skema-11', 'Skema-10'], array_column($rows, 'judul'));
        $this->assertSqlTanpaKolomTurunan();

        // Skema-13 aktif (13 ganjil), Skema-12 nonaktif
        $this->assertStringContainsString('btn-primary updateStatusBtn', $rows[0]['action']);
        $this->assertStringContainsString('bi-eye"', $rows[0]['action']);
        $this->assertStringContainsString('btn-secondary updateStatusBtn', $rows[1]['action']);
        $this->assertStringContainsString('bi-eye-slash', $rows[1]['action']);
        $this->assertStringContainsString(route('admin.unit-kompetensi.index', $rows[0]['id']), $rows[0]['action']);

        $this->assertSame([5, 6, 7, 8], array_column($this->ambilDt('/admin/schema/get-schema', $this->paramDt($kolom, 4, 4, '', 0, 'desc'))->json('data'), 'DT_RowIndex'));

        $cari = $this->assertStrukturDt($this->ambilDt('/admin/schema/get-schema', $this->paramDt($kolom, 0, 10, 'Skema-07')), 13, 1, 1);
        $this->assertSame('SKM/007', $cari[0]['nomor']);

        $asc = $this->ambilDt('/admin/schema/get-schema', $this->paramDt($kolom, 0, 3, '', 1, 'asc'))->json('data');
        $this->assertSame(['Skema-01', 'Skema-02', 'Skema-03'], array_column($asc, 'judul'));
    }

    // ==================================================================
    // Testimoni
    // ==================================================================

    private function kolomTestimoni(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex'],
            ['data' => 'name', 'name' => 'name'],
            ['data' => 'position', 'name' => 'position'],
            ['data' => 'company', 'name' => 'company'],
            ['data' => 'rating', 'name' => 'rating'],
            ['data' => 'status', 'name' => 'status'],
            ['data' => 'action', 'name' => 'action', 'orderable' => false, 'searchable' => false],
        ];
    }

    public function test_testimoni_server_side(): void
    {
        $this->buatDataKonten(13);

        $res = $this->ambilDt('/admin/testimonial', $this->paramDt($this->kolomTestimoni(), 0, 5), null, [Testimonial::class]);
        $rows = $this->assertStrukturDt($res, 13, 13, 5);
        $this->assertSame(5, $this->hidrasi[Testimonial::class] ?? 0, 'Semua testimoni dimuat ke PHP');
        $this->assertSame(['Alumni-13', 'Alumni-12', 'Alumni-11', 'Alumni-10', 'Alumni-09'], array_column($rows, 'name'));
        $this->assertSame(range(1, 5), array_column($rows, 'DT_RowIndex'));
        $this->assertSqlTanpaKolomTurunan();

        // Alumni-12 aktif (genap), Alumni-13 nonaktif
        $this->assertSame('<span class="badge bg-secondary">Nonaktif</span>', $rows[0]['status']);
        $this->assertSame('<span class="badge bg-success">Aktif</span>', $rows[1]['status']);
        $this->assertStringContainsString(route('admin.testimonial.edit', $rows[0]['id']), $rows[0]['action']);
        $this->assertStringContainsString('deleteTestimonial('.$rows[0]['id'].')', $rows[0]['action']);

        $this->assertSame([11, 12, 13], array_column($this->ambilDt('/admin/testimonial', $this->paramDt($this->kolomTestimoni(), 10, 5))->json('data'), 'DT_RowIndex'));

        $cari = $this->assertStrukturDt($this->ambilDt('/admin/testimonial', $this->paramDt($this->kolomTestimoni(), 0, 10, 'Alumni-11')), 13, 1, 1);
        $this->assertSame('PT 11', $cari[0]['company']);

        // Kolom jabatan & perusahaan ikut dicari
        $this->assertStrukturDt($this->ambilDt('/admin/testimonial', $this->paramDt($this->kolomTestimoni(), 0, 50, 'Manajer')), 13, 13, 13);
        $this->assertStrukturDt($this->ambilDt('/admin/testimonial', $this->paramDt($this->kolomTestimoni(), 0, 50, 'PT-tidak-ada')), 13, 0, 0);

        $asc = $this->ambilDt('/admin/testimonial', $this->paramDt($this->kolomTestimoni(), 0, 3, '', 1, 'asc'))->json('data');
        $this->assertSame(['Alumni-01', 'Alumni-02', 'Alumni-03'], array_column($asc, 'name'));

        // Urut status: nonaktif (is_active = 0) lebih dulu pada ASC
        $status = $this->ambilDt('/admin/testimonial', $this->paramDt($this->kolomTestimoni(), 0, 50, '', 5, 'asc'))->json('data');
        $this->assertStringContainsString('Nonaktif', $status[0]['status']);
        $this->assertStringContainsString('Aktif', end($status)['status']);
        $this->assertSqlTanpaKolomTurunan();
    }

    public function test_view_testimoni_dan_program_mengaktifkan_server_side(): void
    {
        foreach (['testimonial/index', 'programs/index'] as $view) {
            $this->assertStringContainsString('serverSide: true', file_get_contents(resource_path("views/{$view}.blade.php")), $view);
        }
    }

    // ==================================================================
    // Data sertifikasi (method getDataSertifikasis)
    // ==================================================================

    public function test_data_sertifikasi_server_side_dengan_join(): void
    {
        $this->buatDataSertifikasi(12);
        Route::middleware(['web', 'auth'])->get('/_uji/data-sertifikasi', [DataSertifikasiController::class, 'getDataSertifikasis']);

        $kolom = [
            ['data' => 'DT_RowIndex'], ['data' => 'name'], ['data' => 'judul_schema'], ['data' => 'nomor_schema'],
            ['data' => 'tujuan'], ['data' => 'status'], ['data' => 'action'],
        ];

        $res = $this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 5), null, [User::class]);
        $rows = $this->assertStrukturDt($res, 12, 12, 5);
        $this->assertSame(5, $this->hidrasi[User::class] ?? 0, 'Semua data sertifikasi dimuat ke PHP');
        $this->assertSame(['Asesi-12', 'Asesi-11', 'Asesi-10', 'Asesi-09', 'Asesi-08'], array_column($rows, 'name'));
        $this->assertSame('Skema-Asesi-12', $rows[0]['judul_schema']);
        $this->assertSame('SKM/912', $rows[0]['nomor_schema']);
        $this->assertSame('Sertifikasi', $rows[0]['tujuan']);
        $this->assertStringContainsString('updateStatusBtn', $rows[0]['action']);

        // Cari kolom alias hasil join (tidak boleh error "no such column")
        $this->assertStrukturDt($this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 10, 'Skema-Asesi-07')), 12, 1, 1);
        $this->assertStrukturDt($this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 10, 'SKM/907')), 12, 1, 1);
        $this->assertStrukturDt($this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 50, 'Sertifikasi')), 12, 12, 12);
        $this->assertStrukturDt($this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 10, 'Asesi-03')), 12, 1, 1);

        // Urut kolom alias
        $asc = $this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 3, '', 2, 'asc'))->json('data');
        $this->assertSame(['Skema-Asesi-01', 'Skema-Asesi-02', 'Skema-Asesi-03'], array_column($asc, 'judul_schema'));
        $this->assertSame('inactive', $this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 3, '', 5, 'desc'))->json('data.0.status'));
        $this->assertSame('active', $this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 3, '', 5, 'asc'))->json('data.0.status'));

        // Pengurutan/pencarian tidak mengacu ke kolom turunan
        $this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 10, 'Asesi', 6, 'asc'));
        $this->assertSqlTanpaKolomTurunan(['DT_RowIndex', '"action"']);
    }

    /** Query memakai users.* lewat join: hash password tidak boleh ikut bisa dicari. */
    public function test_data_sertifikasi_password_tidak_bisa_dicari(): void
    {
        $this->buatDataSertifikasi(4);
        \Illuminate\Support\Facades\DB::table('users')->where('email', 'asesi2@example.com')
            ->update(['password' => 'ZZQ-UNIQUE-HASH-123', 'remember_token' => 'ZZQ-UNIQUE-TOKEN-456']);
        Route::middleware(['web', 'auth'])->get('/_uji/data-sertifikasi', [DataSertifikasiController::class, 'getDataSertifikasis']);

        foreach (['password', 'users.password', 'remember_token', 'users.remember_token'] as $nama) {
            $kolom = [['data' => 'DT_RowIndex'], ['data' => 'name'], ['data' => $nama]];
            $res = $this->ambilDt('/_uji/data-sertifikasi', $this->paramDt($kolom, 0, 10, 'ZZQ-UNIQUE'));
            $res->assertOk();
            $this->assertSame(0, $res->json('recordsFiltered'), "kolom {$nama} tidak boleh bisa dicari");

            $param = $this->paramDt($kolom, 0, 10);
            $param['columns'][2]['search']['value'] = 'ZZQ-UNIQUE';
            $res = $this->ambilDt('/_uji/data-sertifikasi', $param);
            $this->assertSame($res->json('recordsTotal'), $res->json('recordsFiltered'), "pencarian per kolom {$nama}");
        }
    }
}
