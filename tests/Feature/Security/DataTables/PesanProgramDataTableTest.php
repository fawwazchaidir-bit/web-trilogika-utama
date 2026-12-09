<?php

namespace Tests\Feature\Security\DataTables;

use App\Models\PesanProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TUGAS 2.6 (W6): DataTables pendaftaran PBK & Webinar harus server-side
 * (LIMIT/OFFSET, pencarian & sorting di SQL) dengan isi kolom tetap sama.
 */
class PesanProgramDataTableTest extends TestCase
{
    use DataTableFixtures;
    use RefreshDatabase;

    private User $admin;

    /** @var array<string,mixed> */
    private array $data;

    /** Kolom persis seperti yang dikonfigurasi di resources/views/pesan_program/index.blade.php */
    private function kolom(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'orderable' => false, 'searchable' => false],
            ['data' => 'nama'],
            ['data' => 'created_at'],
            ['data' => 'program.title'],
            ['data' => 'status'],
            ['data' => 'action', 'orderable' => false, 'searchable' => false],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->bekukanWaktu();
        $this->admin = $this->buatSuperAdmin();
        $this->data = $this->buatDataPendaftaran();
    }

    private function nama(array $rows): array
    {
        return array_column($rows, 'nama');
    }

    // ------------------------------------------------------------------
    // Server-side nyata
    // ------------------------------------------------------------------

    public function test_hanya_baris_halaman_yang_dimuat_dari_database(): void
    {
        // 22 pendaftar PBK; satu halaman hanya 5 -> hanya 5 model yang boleh dihidrasi
        $res = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 5), null, [PesanProgram::class]);

        $this->assertStrukturDt($res, 22, 22, 5);
        $this->assertSame(5, $this->hidrasi[PesanProgram::class] ?? 0, 'Semua baris dimuat ke PHP (belum server-side)');
        $this->assertTrue(
            collect($this->sqlLog)->contains(fn ($q) => str_contains($q, 'limit 5 offset 0')),
            'Query halaman harus memakai LIMIT/OFFSET'
        );
    }

    public function test_paging_halaman_kedua_dan_nomor_urut_berlanjut(): void
    {
        $hal1 = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 10));
        $hal2 = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 10, 10));
        $hal3 = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 20, 10));

        $r1 = $this->assertStrukturDt($hal1, 22, 22, 10);
        $r2 = $this->assertStrukturDt($hal2, 22, 22, 10);
        $r3 = $this->assertStrukturDt($hal3, 22, 22, 2);

        $this->assertSame(range(1, 10), array_column($r1, 'DT_RowIndex'));
        $this->assertSame(range(11, 20), array_column($r2, 'DT_RowIndex'));
        $this->assertSame([21, 22], array_column($r3, 'DT_RowIndex'));

        // Tidak ada baris yang muncul di dua halaman
        $id = array_merge(array_column($r1, 'id'), array_column($r2, 'id'), array_column($r3, 'id'));
        $this->assertCount(22, array_unique($id));
    }

    public function test_urutan_bawaan_terbaru_di_atas(): void
    {
        $rows = $this->assertStrukturDt($this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 5)), 22, 22, 5);

        // created_at: Yatim (3 Des 09:00) > Program Dihapus (2 Des) > Peserta-26 (27 Nov) > 25 > 24
        $this->assertSame(
            ['Peserta Yatim', 'Peserta Program Dihapus', 'Peserta-26', 'Peserta-25', 'Peserta-24'],
            $this->nama($rows)
        );
    }

    public function test_sql_tidak_memuat_kolom_turunan(): void
    {
        foreach ([
            $this->paramDt($this->kolom(), 0, 10, 'Peserta'),
            $this->paramDt($this->kolom(), 0, 10, '', 0, 'desc'),          // klik kolom No.
            $this->paramDt($this->kolom(), 0, 10, '', 5, 'asc'),           // klik kolom aksi
            $this->paramDt([
                ['data' => 'DT_RowIndex'], ['data' => 'nama'], ['data' => 'created_at'],
                ['data' => 'program.title'], ['data' => 'status'], ['data' => 'action'],
            ], 0, 10, 'Peserta', 0, 'asc'),                                 // semua kolom dianggap searchable & orderable
        ] as $param) {
            $res = $this->ambilDt('/admin/pesan-program', $param);
            $res->assertOk();
            $this->assertSqlTanpaKolomTurunan();
        }
    }

    // ------------------------------------------------------------------
    // Pencarian
    // ------------------------------------------------------------------

    public function test_cari_berdasarkan_nama(): void
    {
        $res = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 10, 'Peserta-17'));

        $rows = $this->assertStrukturDt($res, 22, 1, 1);
        $this->assertSame(['Peserta-17'], $this->nama($rows));
    }

    public function test_cari_berdasarkan_judul_program_lewat_relasi(): void
    {
        $res = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, 'Excel'));

        // Program "Pelatihan Excel LMS" dipilih peserta ke-1,5,9,13,17,21,25
        $rows = $this->assertStrukturDt($res, 22, 7, 7);
        $this->assertEqualsCanonicalizing(
            ['Peserta-01', 'Peserta-05', 'Peserta-09', 'Peserta-13', 'Peserta-17', 'Peserta-21', 'Peserta-25'],
            $this->nama($rows)
        );
    }

    public function test_cari_judul_program_yang_sudah_dihapus_tetap_ditemukan(): void
    {
        $res = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 10, 'Dihapus'));

        $rows = $this->assertStrukturDt($res, 22, 1, 1);
        $this->assertSame(['Peserta Program Dihapus'], $this->nama($rows));
        $this->assertSame('Program Dihapus', $rows[0]['program']['title']);
    }

    public function test_cari_status_mentah(): void
    {
        $res = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, 'canceled'));

        $rows = $this->assertStrukturDt($res, 22, 3, 3);
        foreach ($rows as $row) {
            $this->assertStringContainsString('canceled', $row['status']);
        }
    }

    public function test_cari_tanpa_hasil(): void
    {
        $res = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 10, 'tidak-ada-yang-cocok'));

        $this->assertStrukturDt($res, 22, 0, 0);
    }

    public function test_pencarian_tidak_error_untuk_karakter_khusus(): void
    {
        foreach (["'", '"; drop table pesan_programs; --', '%', '_', '\\'] as $kata) {
            $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 10, $kata))->assertOk();
        }
        $this->assertSame(28, PesanProgram::count());
    }

    // ------------------------------------------------------------------
    // Sorting
    // ------------------------------------------------------------------

    public function test_urut_berdasarkan_nama(): void
    {
        $asc = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, '', 1, 'asc'))->json('data');
        $desc = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, '', 1, 'desc'))->json('data');

        $this->assertSame($this->nama($asc), array_reverse($this->nama($desc)));
        $this->assertSame('Peserta Program Dihapus', $this->nama($asc)[0]); // spasi < '-' pada urutan SQL
        $this->assertSame('Peserta-26', $this->nama($asc)[21]);
    }

    public function test_urut_berdasarkan_tanggal_daftar(): void
    {
        $asc = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 3, '', 2, 'asc'))->json('data');

        $this->assertSame(['Peserta-01', 'Peserta-02', 'Peserta-04'], $this->nama($asc));
        $this->assertSame('02-11-2026', $asc[0]['created_at']);
    }

    public function test_urut_berdasarkan_judul_program_termasuk_program_terhapus_dan_yatim(): void
    {
        $asc = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, '', 3, 'asc'));

        $rows = $this->assertStrukturDt($asc, 22, 22, 22);
        // Yatim tidak punya program (judul NULL) -> paling awal pada ASC. Setelah itu urut judul.
        $this->assertSame('Peserta Yatim', $rows[0]['nama']);
        $judul = array_map(fn ($r) => $r['program']['title'], array_slice($rows, 1));
        $urut = $judul;
        sort($urut, SORT_STRING);
        $this->assertSame($urut, $judul);
    }

    public function test_urut_berdasarkan_status(): void
    {
        $rows = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, '', 4, 'asc'))->json('data');

        $this->assertCount(22, $rows);
        // Kolom status berisi badge HTML; urutan SQL memakai nilai mentah: canceled < dp < full < paid_* < pending < process_*
        $mentah = collect($rows)->map(fn ($r) => PesanProgram::find($r['id'])->status)->all();
        $urut = $mentah;
        sort($urut, SORT_STRING);
        $this->assertSame($urut, $mentah);
    }

    public function test_klik_kolom_nomor_atau_aksi_tidak_mengubah_urutan_bawaan(): void
    {
        $bawaan = $this->nama($this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50))->json('data'));
        $klikNomor = $this->nama($this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, '', 0, 'desc'))->json('data'));
        $klikAksi = $this->nama($this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 50, '', 5, 'asc'))->json('data'));

        $this->assertSame($bawaan, $klikNomor);
        $this->assertSame($bawaan, $klikAksi);
    }

    public function test_urutan_pilihan_user_menjadi_urutan_utama(): void
    {
        // Regresi: urutan bawaan di query dasar tidak boleh mengalahkan kolom yang diklik user
        $rows = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 3, '', 1, 'asc'))->json('data');

        $this->assertSame('Peserta Program Dihapus', $rows[0]['nama']);
    }

    // ------------------------------------------------------------------
    // Cakupan PBK vs Webinar & filter LMS
    // ------------------------------------------------------------------

    public function test_pbk_mencakup_kategori_lain_tanpa_kategori_dan_program_yatim_tetapi_bukan_webinar(): void
    {
        $rows = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 100))->json('data');
        $nama = $this->nama($rows);

        $this->assertContains('Peserta Yatim', $nama);               // program tidak ada
        $this->assertContains('Peserta Program Dihapus', $nama);     // program soft-deleted
        $this->assertContains('Peserta-26', $nama);                  // tanpa kategori
        foreach ([3, 7, 11, 15, 19, 23] as $i) {                     // program webinar
            $this->assertNotContains(sprintf('Peserta-%02d', $i), $nama);
        }
    }

    public function test_webinar_hanya_berisi_pendaftar_kategori_webinar(): void
    {
        $res = $this->ambilDt('/admin/pesan-webinar', $this->paramDt($this->kolom(), 0, 100));

        $rows = $this->assertStrukturDt($res, 6, 6, 6);
        $this->assertEqualsCanonicalizing(
            ['Peserta-03', 'Peserta-07', 'Peserta-11', 'Peserta-15', 'Peserta-19', 'Peserta-23'],
            $this->nama($rows)
        );
        $this->assertSame(range(1, 6), array_column($rows, 'DT_RowIndex'));
    }

    public function test_pencarian_di_halaman_webinar(): void
    {
        $res = $this->ambilDt('/admin/pesan-webinar', $this->paramDt($this->kolom(), 0, 10, 'Peserta-23'));

        $rows = $this->assertStrukturDt($res, 6, 1, 1);
        $this->assertSame(['Peserta-23'], $this->nama($rows));
    }

    public function test_filter_lms_dan_non_lms(): void
    {
        $lms = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 100, '', null, 'asc', ['lms_type' => 'lms']));
        $rows = $this->assertStrukturDt($lms, 7, 7, 7);
        foreach ($rows as $row) {
            $this->assertStringContainsString('>LMS<', $row['tipe_lms']);
        }

        $non = $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 100, '', null, 'asc', ['lms_type' => 'non_lms']));
        // Filter non-LMS hanya mencakup pendaftar yang programnya MASIH ADA (termasuk soft delete);
        // pendaftar yatim (program hilang) tidak ikut, sama seperti perilaku sebelumnya.
        $rows = $this->assertStrukturDt($non, 14, 14, 14);
        foreach ($rows as $row) {
            $this->assertStringContainsString('Non-LMS', $row['tipe_lms']);
        }
        $this->assertNotContains('Peserta Yatim', $this->nama($rows));
        $this->assertContains('Peserta Program Dihapus', $this->nama($rows));
    }

    // ------------------------------------------------------------------
    // Isi kolom sama seperti implementasi lama
    // ------------------------------------------------------------------

    public function test_isi_kolom_tetap_sama(): void
    {
        $rows = collect($this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 100))->json('data'))->keyBy('nama');

        // Peserta-24: program K3 (ada jadwal), status index 24%8=0 -> process_dp, dibuat 25 Nov (>1 hari) -> need action
        $r = $rows['Peserta-24'];
        $this->assertSame('25-11-2026', $r['created_at']);
        $this->assertSame('Pelatihan K3 Umum', $r['program']['title']);
        $this->assertSame('<span class="badge text-bg-warning">need action</span>', $r['status']);
        $this->assertSame('<span class="badge bg-secondary">Non-LMS</span>', $r['tipe_lms']);
        $this->assertSame('<span class="badge bg-info text-dark">10 Des 2026 - 12 Des 2026</span>', $r['jadwal']);

        // Peserta-26: status 26%8=2 -> paid_dp
        $this->assertSame('<span class="badge bg-primary">paid dp</span>', $rows['Peserta-26']['status']);
        // Peserta-25: status 25%8=1 -> process_full, > 1 hari -> need action; program LMS tanpa jadwal
        $this->assertSame('<span class="badge text-bg-warning">need action</span>', $rows['Peserta-25']['status']);
        $this->assertSame('<span class="badge bg-primary">LMS</span>', $rows['Peserta-25']['tipe_lms']);
        $this->assertSame('<span class="text-muted">-</span>', $rows['Peserta-25']['jadwal']);
        // Peserta-20: status 20%8=4 -> canceled
        $this->assertSame('<span class="badge bg-danger">canceled</span>', $rows['Peserta-20']['status']);
        // Peserta-22: 22%8=6 -> dp (nilai lama) ; Peserta-21: 21%8=5 -> pending
        $this->assertSame('<span class="badge bg-primary">paid dp</span>', $rows['Peserta-22']['status']);
        $this->assertSame('<span class="badge text-bg-warning">pending</span>', $rows['Peserta-21']['status']);
        // Peserta Program Dihapus: paid_full
        $this->assertSame('<span class="badge bg-success">paid full</span>', $rows['Peserta Program Dihapus']['status']);

        // Program yang sudah tidak ada / dihapus
        $this->assertSame('<span class="text-muted">(Program terhapus)</span>', $rows['Peserta Yatim']['program']['title']);
        $this->assertSame('Program Dihapus', $rows['Peserta Program Dihapus']['program']['title']);
        // Pendaftar baru (1 jam lalu) berstatus process_full belum "need action"
        $this->assertSame('<span class="badge text-bg-warning">pending</span>', $rows['Peserta Yatim']['status']);
        $this->assertSame('<span class="text-muted">-</span>', $rows['Peserta Yatim']['jadwal']);
    }

    public function test_tombol_aksi_sama_dan_hapus_hanya_untuk_super_admin(): void
    {
        $param = $this->paramDt($this->kolom(), 0, 100);

        $superAdmin = collect($this->ambilDt('/admin/pesan-program', $param)->json('data'))->keyBy('nama');
        $id = PesanProgram::where('nama', 'Peserta-26')->value('id');
        $aksi = $superAdmin['Peserta-26']['action'];
        $this->assertStringContainsString('href="'.url("/admin/pesan-program/{$id}").'"', $aksi);
        $this->assertStringContainsString('href="'.url("/admin/pesan-program/{$id}/edit").'"', $aksi);
        $this->assertStringContainsString("deletePost({$id})", $aksi);
        $this->assertStringContainsString('export-to-peserta', $aksi);
        $this->assertStringContainsString('promote-to-alumni', $aksi); // paid_dp & belum alumni

        // Admin biasa: tidak ada tombol hapus
        $this->buatRole();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $rows = collect($this->ambilDt('/admin/pesan-program', $param, $admin)->json('data'))->keyBy('nama');
        $this->assertStringNotContainsString('deletePost', $rows['Peserta-26']['action']);

        // Alumni: tombol "Sudah Alumni"
        $this->assertStringContainsString('Sudah Alumni', $superAdmin['Peserta-09']['action']);
        $this->assertStringNotContainsString('promote-to-alumni', $superAdmin['Peserta-09']['action']);
    }

    public function test_tidak_n_plus_satu_pada_relasi_program_dan_jadwal(): void
    {
        $this->ambilDt('/admin/pesan-program', $this->paramDt($this->kolom(), 0, 10));

        // Tanda kutip pengenal dibuang: SQLite menulis "programs", MySQL/MariaDB `programs`; tanpa ini tes hanya bermakna di SQLite
        $log = collect($this->sqlLog)->map(fn ($q) => str_replace(['"', '`'], '', $q));
        $queryProgram = $log->filter(fn ($q) => str_starts_with($q, 'select * from programs'))->count();
        // program.schedules (aksesor start_date/end_date Program) + schedule pendaftaran = 2 query, bukan satu per baris
        $queryJadwal = $log->filter(fn ($q) => str_starts_with($q, 'select * from program_schedules'))->count();

        $this->assertSame(1, $queryProgram, 'Relasi program tidak di-eager load');
        $this->assertSame(2, $queryJadwal, 'Relasi jadwal tidak di-eager load (N+1)');
    }

    public function test_non_ajax_menampilkan_view(): void
    {
        $this->actingAs($this->admin)->get('/admin/pesan-program')->assertOk()->assertViewIs('pesan_program.index');
        $this->actingAs($this->admin)->get('/admin/pesan-webinar')->assertOk()->assertViewIs('pesan_program.webinar_index');
    }

    public function test_view_mengaktifkan_server_side(): void
    {
        // Tanpa serverSide:true di browser, DataTables tidak mengirim start/length sehingga
        // server mengirim semua baris sekaligus.
        foreach (['index', 'webinar_index'] as $view) {
            $this->assertStringContainsString('serverSide: true', file_get_contents(resource_path("views/pesan_program/{$view}.blade.php")));
        }
    }
}
