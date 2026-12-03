<?php

namespace Tests\Feature\Security\DataTables;

use App\Http\Controllers\PesanProgramController;
use App\Models\Article;
use App\Models\Category;
use App\Models\DataSertifikasi;
use App\Models\FbAds;
use App\Models\FbMessage;
use App\Models\PesanProgram;
use App\Models\Portofolio;
use App\Models\Program;
use App\Models\ProgramSchedule;
use App\Models\Schema;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;

/**
 * Data uji + helper request untuk endpoint DataTables admin (TUGAS 2.6).
 *
 * Waktu dibekukan supaya kolom turunan (umur pesanan, "need action") deterministik.
 */
trait DataTableFixtures
{
    protected function bekukanWaktu(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
    }

    /** Urutan role penting: getUsers() memakai Role::findById('2') = admin. */
    protected function buatRole(): void
    {
        foreach (['super-admin', 'admin', 'alumni', 'guest'] as $nama) {
            Role::findOrCreate($nama);
        }
    }

    protected function buatSuperAdmin(): User
    {
        $this->buatRole();
        $user = User::factory()->create(['name' => 'Admin Utama', 'email' => 'utama@example.com']);
        $user->assignRole('super-admin');

        return $user;
    }

    /** @return array<string,mixed> */
    protected function buatDataPendaftaran(): array
    {
        // Migrasi sudah membuat kategori "webinar"; controller memakai ID tetap 13
        // (PesanProgramController::WEBINAR_CATEGORY_ID), jadi samakan ID-nya.
        DB::table('categories')->where('slug', 'webinar')->update(['id' => PesanProgramController::WEBINAR_CATEGORY_ID]);
        $kategoriPbk = Category::create(['name' => 'Pelatihan', 'slug' => 'pelatihan']);

        $buatProgram = fn (string $judul, ?int $kategori, ?string $lms = null) => Program::create([
            'title' => $judul,
            'content' => 'Isi '.$judul,
            'slug' => str($judul)->slug()->toString(),
            'status' => 'active',
            'category_id' => $kategori,
            'lms_course_id' => $lms,
        ]);

        $programPbk = $buatProgram('Pelatihan K3 Umum', $kategoriPbk->id);
        $programLms = $buatProgram('Pelatihan Excel LMS', $kategoriPbk->id, '77');
        $programTanpaKategori = $buatProgram('Program Tanpa Kategori', null);
        $programWebinar = $buatProgram('Webinar Kepemimpinan', PesanProgramController::WEBINAR_CATEGORY_ID);
        $programTerhapus = $buatProgram('Program Dihapus', $kategoriPbk->id);

        $jadwal = ProgramSchedule::create([
            'program_id' => $programPbk->id,
            'start_time' => '2026-12-10 08:00:00',
            'end_time' => '2026-12-12 16:00:00',
            'quota' => 20,
            'status' => 'open',
        ]);

        $programTerhapusId = $programTerhapus->id;
        $programTerhapus->delete();

        $statusSiklus = ['process_dp', 'process_full', 'paid_dp', 'paid_full', 'canceled', 'pending', 'dp', 'full'];
        $programSiklus = [$programPbk, $programLms, $programTanpaKategori, $programWebinar];

        $baris = [];
        for ($i = 1; $i <= 26; $i++) {
            $program = $programSiklus[$i % 4];
            $order = PesanProgram::unguarded(fn () => PesanProgram::create([
                'id_program' => $program->id,
                'program_schedule_id' => $program === $programPbk ? $jadwal->id : null,
                'nama' => sprintf('Peserta-%02d', $i),
                'email' => "peserta{$i}@example.com",
                'no_hp' => '0812000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'tempat_lahir' => 'Yogyakarta',
                'tgl_lahir' => '1995-01-01',
                'jenis_kelamin' => 'L',
                'alamat_ktp' => 'Jl. Uji',
                'alamat_domisili' => 'Jl. Uji',
                'pendidikan' => 'S1',
                'harga' => 1000000,
            ]));
            $order->forceFill([
                'status' => $statusSiklus[$i % 8],
                'created_at' => Carbon::parse('2026-11-01 08:00:00')->addDays($i),
                'updated_at' => Carbon::parse('2026-11-01 08:00:00')->addDays($i),
                'is_alumni' => $i % 9 === 0,
            ])->save();
            $baris[] = $order;
        }

        // Pendaftar yang programnya sudah dihapus permanen dari tabel (tidak ada barisnya)
        $yatim = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => 9999,
            'nama' => 'Peserta Yatim',
            'email' => 'yatim@example.com',
            'no_hp' => '081299999999',
            'tempat_lahir' => 'Solo',
            'tgl_lahir' => '1990-05-05',
            'jenis_kelamin' => 'P',
            'alamat_ktp' => 'Jl. Yatim',
            'alamat_domisili' => 'Jl. Yatim',
            'pendidikan' => 'SMA',
        ]));
        $yatim->forceFill(['status' => 'process_full', 'created_at' => '2026-12-03 09:00:00'])->save();

        // Pendaftar pada program yang sudah di-soft-delete (relasi pakai withTrashed)
        $diProgramTerhapus = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => $programTerhapusId,
            'nama' => 'Peserta Program Dihapus',
            'email' => 'terhapus@example.com',
            'no_hp' => '081288888888',
            'tempat_lahir' => 'Solo',
            'tgl_lahir' => '1990-05-05',
            'jenis_kelamin' => 'P',
            'alamat_ktp' => 'Jl. X',
            'alamat_domisili' => 'Jl. X',
            'pendidikan' => 'S1',
        ]));
        $diProgramTerhapus->forceFill(['status' => 'paid_full', 'created_at' => '2026-12-02 09:00:00'])->save();

        return [
            'pbk' => $programPbk, 'lms' => $programLms, 'webinar' => $programWebinar,
            'jadwal' => $jadwal, 'baris' => $baris, 'yatim' => $yatim,
        ];
    }

    protected function buatDataFbMessage(int $jumlah = 14): void
    {
        $iklan = FbAds::create([
            'title' => 'Iklan Webinar K3', 'price' => 100000, 'image' => 'a.jpg',
            'pixels' => '123', 'link' => 'https://example.com/iklan-1',
        ]);

        for ($i = 1; $i <= $jumlah; $i++) {
            $pesan = FbMessage::unguarded(fn () => FbMessage::create([
                'fbads_id' => $iklan->id,
                'name' => sprintf('Lead-%02d', $i),
                'no_tlp' => '62812000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'instansi' => 'PT Contoh '.$i,
                'status' => $i % 3 === 0 ? 'check' : 'uncheck',
            ]));
            $pesan->forceFill([
                'created_at' => Carbon::parse('2026-11-01 08:00:00')->addDays($i),
                'updated_at' => Carbon::parse('2026-11-01 08:00:00')->addDays($i)->addMinutes($i * 7),
            ])->save();
        }
    }

    protected function buatDataKonten(int $jumlah = 13): void
    {
        for ($i = 1; $i <= $jumlah; $i++) {
            $waktu = Carbon::parse('2026-11-01 08:00:00')->addDays($i);

            foreach ([Article::class, Portofolio::class] as $model) {
                $row = $model::create([
                    'title' => sprintf('Judul-%02d', $i), 'content' => 'Isi '.$i,
                    'image' => "gambar{$i}.jpg", 'slug' => "judul-{$i}",
                ]);
                $row->forceFill(['created_at' => $waktu, 'updated_at' => $waktu])->save();
            }

            $schema = Schema::create([
                'jenis' => 'Klaster '.$i, 'nomor' => sprintf('SKM/%03d', $i),
                'judul' => sprintf('Skema-%02d', $i), 'status' => $i % 2 ? 'active' : 'inactive',
            ]);
            $schema->forceFill(['created_at' => $waktu])->save();

            $t = Testimonial::create([
                'name' => sprintf('Alumni-%02d', $i), 'testimonial' => 'Bagus sekali '.$i,
                'position' => 'Manajer', 'company' => 'PT '.$i, 'rating' => ($i % 5) + 1,
                'is_active' => $i % 2 === 0,
            ]);
            $t->forceFill(['created_at' => $waktu])->save();
        }
    }

    protected function buatDataPengguna(int $jumlah = 12): void
    {
        $this->buatRole();
        for ($i = 1; $i <= $jumlah; $i++) {
            $user = User::factory()->create([
                'name' => sprintf('Pengguna-%02d', $i),
                'email' => "pengguna{$i}@example.com",
                'created_at' => Carbon::parse('2026-11-01 08:00:00')->addDays($i),
            ]);
            $user->assignRole(['alumni', 'guest', 'admin'][$i % 3]);
        }
    }

    protected function buatDataSertifikasi(int $jumlah = 12): void
    {
        $this->buatRole();
        for ($i = 1; $i <= $jumlah; $i++) {
            $user = User::factory()->create(['name' => sprintf('Asesi-%02d', $i), 'email' => "asesi{$i}@example.com"]);
            $schema = Schema::create([
                'jenis' => 'Klaster', 'nomor' => sprintf('SKM/9%02d', $i),
                'judul' => sprintf('Skema-Asesi-%02d', $i), 'status' => 'active',
            ]);
            $data = DataSertifikasi::unguarded(fn () => DataSertifikasi::create([
                'user_id' => $user->id, 'schema_id' => $schema->id,
                'status' => $i % 2 ? 'active' : 'inactive', 'tujuan' => 'Sertifikasi',
            ]));
            $data->forceFill(['created_at' => Carbon::parse('2026-11-01 08:00:00')->addDays($i)])->save();
        }
    }

    /**
     * Susun parameter DataTables standar persis seperti yang dikirim jQuery DataTables
     * (serverSide: true).
     *
     * @param  array<int,array{data:string,searchable?:bool,orderable?:bool,name?:string}>  $kolom
     * @return array<string,mixed>
     */
    protected function paramDt(array $kolom, int $start = 0, int $length = 10, string $cari = '', ?int $urutKolom = null, string $arah = 'asc', array $tambahan = []): array
    {
        $kolomParam = [];
        foreach ($kolom as $k) {
            $kolomParam[] = [
                'data' => $k['data'],
                'name' => $k['name'] ?? '',
                'searchable' => ($k['searchable'] ?? true) ? 'true' : 'false',
                'orderable' => ($k['orderable'] ?? true) ? 'true' : 'false',
                'search' => ['value' => '', 'regex' => 'false'],
            ];
        }

        return array_merge([
            'draw' => 3,
            'start' => $start,
            'length' => $length,
            'search' => ['value' => $cari, 'regex' => 'false'],
            'columns' => $kolomParam,
            'order' => [['column' => $urutKolom ?? 0, 'dir' => $arah]],
        ], $tambahan);
    }

    /** @var array<int,string> SQL yang dijalankan pada pemanggilan ambilDt() terakhir */
    protected array $sqlLog = [];

    /** Jumlah model yang dihidrasi (retrieved) per kelas pada pemanggilan ambilDt() terakhir. */
    protected array $hidrasi = [];

    /** GET ajax ke endpoint DataTables dan kembalikan response. */
    protected function ambilDt(string $url, array $param, ?User $user = null, array $hitungModel = [])
    {
        // Di production setiap request memboot ulang aplikasi; di test, singleton request
        // DataTables harus dibuang agar tiap pemanggilan membaca parameter barunya.
        $this->app->forgetInstance('datatables.request');
        $this->app->forgetInstance('datatables');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->hidrasi = [];
        foreach ($hitungModel as $kelas) {
            Event::forget('eloquent.retrieved: '.$kelas);
            Event::listen('eloquent.retrieved: '.$kelas, function () use ($kelas) {
                $this->hidrasi[$kelas] = ($this->hidrasi[$kelas] ?? 0) + 1;
            });
        }

        // GET biasa (bukan getJson): jQuery DataTables mengirim query string, bukan body JSON.
        $response = $this->actingAs($user ?? $this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($url.'?'.http_build_query($param));

        $this->sqlLog = array_column(DB::getQueryLog(), 'query');

        return $response;
    }

    /**
     * SQL tidak boleh memuat nama kolom turunan. SQLite diam-diam menganggapnya string
     * sehingga test hijau, padahal MySQL (production) menolaknya dengan "Unknown column".
     */
    protected function assertSqlTanpaKolomTurunan(array $terlarang = ['DT_RowIndex', 'action', 'jadwal', 'tipe_lms', 'jadwal_info', 'judul_schema', 'nomor_schema']): void
    {
        $semua = implode("\n", $this->sqlLog);
        foreach ($terlarang as $nama) {
            // "judul_schema" dll. sah dipakai sebagai alias SELECT; yang dilarang di WHERE/ORDER BY
            $bagian = preg_split('/\bfrom\b/i', $semua, 2);
            $this->assertStringNotContainsString($nama, $bagian[1] ?? '', "SQL memuat kolom turunan '{$nama}': ".$semua);
        }
    }

    /** Struktur JSON DataTables standar. */
    protected function assertStrukturDt($response, int $total, int $filtered, int $baris): array
    {
        $response->assertOk()
            ->assertJsonStructure(['draw', 'recordsTotal', 'recordsFiltered', 'data'])
            ->assertJsonPath('draw', 3)
            ->assertJsonPath('recordsTotal', $total)
            ->assertJsonPath('recordsFiltered', $filtered);
        $this->assertCount($baris, $response->json('data'));

        return $response->json('data');
    }
}
