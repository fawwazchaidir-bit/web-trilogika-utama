<?php

namespace Tests\Feature\Security\DataTables;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\Surat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * PR #9 (lanjutan): hash password tidak boleh bocor lewat pengurutan relasi
 * (join users + select *), dan tabel Kode Promo + Surat tidak boleh jadi oracle hash.
 */
class DataTableOrderLeakTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super-admin', 'admin', 'alumni', 'guest'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create(['name' => 'Admin Utama', 'email' => 'utama@example.com']);
        $this->admin->assignRole('super-admin');
    }

    private function pemilik(string $nama): User
    {
        $user = User::factory()->create(['name' => $nama, 'email' => strtolower($nama).'@example.com']);
        $user->assignRole('alumni');

        return $user;
    }

    private function kode(string $kode, User $pemilik): ReferralCode
    {
        return ReferralCode::create([
            'code' => $kode, 'type' => 'cashback', 'name' => 'Ref '.$kode, 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'used_count' => 0, 'created_by' => $this->admin->id, 'user_id' => $pemilik->id,
        ]);
    }

    private function pesanan(string $nama, ReferralCode $kode, Program $program): PesanProgram
    {
        $order = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => $program->id, 'nama' => $nama, 'email' => $nama.'@example.com', 'no_hp' => '0812',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1',
        ]));
        $order->forceFill([
            'status' => 'paid_full', 'harga' => 1000000, 'cashback_amount' => 50000, 'referral_code_id' => $kode->id,
        ])->save();

        return $order;
    }

    private function program(string $judul): Program
    {
        return Program::create(['title' => $judul, 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    }

    /**
     * @param  list<array<string,mixed>>  $kolom
     * @param  list<array{column:int,dir:string}>  $urut
     * @return array{0: array<string,mixed>, 1: string} [json, isi mentah]
     */
    private function dt(string $url, array $kolom, string $cari = '', array $urut = [], array $sql = []): array
    {
        $kolom = array_map(fn ($c) => $c + ['searchable' => 'true', 'orderable' => 'true'], $kolom);
        $query = [
            'draw' => 1, 'start' => 0, 'length' => 25, 'columns' => $kolom,
            'search' => ['value' => $cari, 'regex' => 'false'], 'order' => $urut,
        ];

        $this->app->forgetInstance('datatables.request');
        $this->app->forgetInstance('datatables');

        $res = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($url.'?'.http_build_query($query));
        $res->assertOk();

        return [$res->json(), $res->getContent()];
    }

    private function kolomReferral(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'code', 'name' => 'code'],
            ['data' => 'name', 'name' => 'name'],
            ['data' => 'value_formatted', 'name' => 'value'],
            ['data' => 'owner_name', 'name' => 'user.name'],
            ['data' => 'used_count', 'name' => 'used_count'],
            ['data' => 'status_badge', 'name' => 'is_active'],
            ['data' => 'creator_name', 'name' => 'creator.name'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
    }

    private function kolomCashback(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'user_info', 'name' => 'nama'],
            ['data' => 'program_name', 'name' => 'program.title'],
            ['data' => 'referral_code', 'name' => 'referralCode.code'],
            ['data' => 'owner_info', 'name' => 'referralCode.user.name'],
            ['data' => 'cashback_formatted', 'name' => 'cashback_amount'],
            ['data' => 'status_badge', 'name' => 'status'],
            ['data' => 'transfer_status', 'name' => 'cashback_transferred', 'orderable' => 'false'],
            ['data' => 'created_date', 'name' => 'created_at'],
        ];
    }

    /** Pastikan tidak ada hash/token yang ikut terkirim, baik sebagai kunci maupun nilai. */
    private function assertTanpaRahasia(string $isi, array $json, array $pengguna): void
    {
        $this->assertStringNotContainsString('"password"', $isi);
        $this->assertStringNotContainsString('remember_token', $isi);
        foreach ($pengguna as $u) {
            $this->assertStringNotContainsString(str_replace('/', '\\/', $u->password), $isi);
        }
        foreach ($json['data'] as $baris) {
            $this->assertArrayNotHasKey('password', $baris);
            $this->assertArrayNotHasKey('remember_token', $baris);
        }
    }

    // ==================================================================
    // Laporan referral: pengurutan kolom pemilik
    // ==================================================================

    public function test_urut_kolom_pemilik_di_daftar_referral_tidak_membocorkan_hash_dan_id_tetap_benar(): void
    {
        $zed = $this->pemilik('Zed');
        $adi = $this->pemilik('Adi');
        $a = $this->kode('KODEA', $zed);   // id lebih kecil, pemilik terurut belakangan
        $b = $this->kode('KODEB', $adi);

        // kolom 4 = user.name
        [$json, $isi] = $this->dt(route('admin.referral-code.index'), $this->kolomReferral(), '', [['column' => 4, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$zed, $adi, $this->admin]);
        $this->assertSame(['KODEB', 'KODEA'], array_column($json['data'], 'code'));

        foreach ($json['data'] as $baris) {
            $asli = ReferralCode::where('code', $baris['code'])->firstOrFail();
            $this->assertSame($asli->id, $baris['id'], 'id baris tertimpa kolom tabel yang di-join');
            $this->assertStringContainsString('deleteReferral('.$asli->id.')', $baris['action']);
            $this->assertStringContainsString(route('admin.referral-code.edit', $asli->id), $baris['action']);
        }

        // arah sebaliknya
        [$json] = $this->dt(route('admin.referral-code.index'), $this->kolomReferral(), '', [['column' => 4, 'dir' => 'desc']]);
        $this->assertSame(['KODEA', 'KODEB'], array_column($json['data'], 'code'));
    }

    public function test_urut_kolom_sah_lain_di_daftar_referral_tetap_berfungsi(): void
    {
        $this->kode('BBB', $this->pemilik('Zed'));
        $this->kode('AAA', $this->pemilik('Adi'));

        [$json] = $this->dt(route('admin.referral-code.index'), $this->kolomReferral(), '', [['column' => 1, 'dir' => 'asc']]);

        $this->assertSame(['AAA', 'BBB'], array_column($json['data'], 'code'));
    }

    public function test_urut_kolom_pembuat_di_daftar_referral_tidak_membocorkan_hash(): void
    {
        $this->kode('KODEA', $this->pemilik('Zed'));

        [$json, $isi] = $this->dt(route('admin.referral-code.index'), $this->kolomReferral(), '', [['column' => 7, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$this->admin]);
        $this->assertSame(ReferralCode::first()->id, $json['data'][0]['id']);
    }

    public function test_query_dasar_referral_hanya_memilih_kolom_tabelnya_sendiri_dan_tanpa_join(): void
    {
        $this->kode('KODEA', $this->pemilik('Zed'));

        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $this->dt(route('admin.referral-code.index'), $this->kolomReferral(), '', [['column' => 4, 'dir' => 'asc']]);

        $utama = collect($sql)->first(fn ($s) => preg_match('/from [`"]referral_codes[`"]/i', $s) && ! str_contains($s, 'count(*)')
            && str_contains($s, 'limit'));
        $this->assertNotNull($utama, implode("\n", $sql));
        // Bukan select * (yang membawa kolom users.* bila ada join) dan pengurutan lewat subquery, bukan join
        $this->assertMatchesRegularExpression('/^select\s+[`"]referral_codes[`"]\.\*\s+from/i', $utama);
        $this->assertStringNotContainsString(' join ', strtolower($utama));
        $this->assertStringContainsString('order by (select', strtolower($utama));
    }

    // ==================================================================
    // Laporan cashback (lama): pengurutan kolom pemilik / program
    // ==================================================================

    public function test_urut_kolom_pemilik_di_laporan_cashback_tidak_membocorkan_hash_dan_id_tetap_benar(): void
    {
        $zed = $this->pemilik('Zed');
        $adi = $this->pemilik('Adi');
        $program = $this->program('Program Uji');
        $p1 = $this->pesanan('Satu', $this->kode('KODEA', $zed), $program);
        $p2 = $this->pesanan('Dua', $this->kode('KODEB', $adi), $program);

        // kolom 4 = referralCode.user.name
        [$json, $isi] = $this->dt(route('admin.referral-code.cashback-report'), $this->kolomCashback(), '', [['column' => 4, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$zed, $adi, $this->admin]);
        $this->assertSame(['KODEB', 'KODEA'], array_column(array_column($json['data'], 'referral_code'), null));

        foreach ($json['data'] as $baris) {
            $asli = PesanProgram::where('nama', strip_tags(explode('<br>', $baris['user_info'])[0]))->firstOrFail();
            $this->assertSame($asli->id, $baris['id']);
            $this->assertStringContainsString('data-id="'.$asli->id.'"', $baris['transfer_status']);
        }
    }

    public function test_urut_kolom_program_di_laporan_cashback_tidak_membocorkan_hash(): void
    {
        $zed = $this->pemilik('Zed');
        $this->pesanan('Satu', $this->kode('KODEA', $zed), $this->program('Zzz Program'));
        $this->pesanan('Dua', $this->kode('KODEB', $zed), $this->program('Aaa Program'));

        [$json, $isi] = $this->dt(route('admin.referral-code.cashback-report'), $this->kolomCashback(), '', [['column' => 2, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$zed, $this->admin]);
        $this->assertSame(['Aaa Program', 'Zzz Program'], array_column($json['data'], 'program_name'));
        foreach ($json['data'] as $baris) {
            $this->assertSame(PesanProgram::where('nama', strip_tags(explode('<br>', $baris['user_info'])[0]))->value('id'), $baris['id']);
        }
    }

    public function test_urut_kolom_sah_lain_di_laporan_cashback_tetap_berfungsi(): void
    {
        $program = $this->program('Program Uji');
        $this->pesanan('Zulu', $this->kode('KODEA', $this->pemilik('Zed')), $program);
        $this->pesanan('Alfa', $this->kode('KODEB', $this->pemilik('Adi')), $program);

        [$json] = $this->dt(route('admin.referral-code.cashback-report'), $this->kolomCashback(), '', [['column' => 1, 'dir' => 'asc']]);

        $this->assertStringStartsWith('Alfa', $json['data'][0]['user_info']);
    }

    // ==================================================================
    // Ringkasan cashback per pemilik & transaksi per kode
    // ==================================================================

    public function test_urut_pemilik_di_ringkasan_cashback_tidak_membocorkan_hash_dan_id_tetap_benar(): void
    {
        $zed = $this->pemilik('Zed');
        $adi = $this->pemilik('Adi');
        $program = $this->program('Program Uji');
        $a = $this->kode('KODEA', $zed);
        $b = $this->kode('KODEB', $adi);
        $this->pesanan('Satu', $a, $program);
        $this->pesanan('Dua', $b, $program);

        $kolom = [
            ['data' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'code', 'name' => 'code'],
            ['data' => 'owner_name', 'name' => 'user.name'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
        [$json, $isi] = $this->dt(route('admin.cashback-report.summary-data'), $kolom, '', [['column' => 2, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$zed, $adi, $this->admin]);
        $this->assertSame(['KODEB', 'KODEA'], array_column($json['data'], 'code'));
        foreach ($json['data'] as $baris) {
            $asli = ReferralCode::where('code', $baris['code'])->firstOrFail();
            $this->assertSame($asli->id, $baris['id']);
            $this->assertStringContainsString(route('admin.cashback-report.detail', $asli->id), $baris['action']);
        }
    }

    public function test_urut_program_di_transaksi_per_kode_tidak_membocorkan_hash_dan_id_tetap_benar(): void
    {
        $zed = $this->pemilik('Zed');
        $kode = $this->kode('KODEA', $zed);
        $this->pesanan('Satu', $kode, $this->program('Zzz Program'));
        $this->pesanan('Dua', $kode, $this->program('Aaa Program'));

        $kolom = [
            ['data' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'customer_name', 'name' => 'nama'],
            ['data' => 'program_title', 'name' => 'program.title'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
        [$json, $isi] = $this->dt(route('admin.cashback-report.transactions-data', $kode->id), $kolom, '', [['column' => 2, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$zed, $this->admin]);
        $this->assertSame(['Aaa Program', 'Zzz Program'], array_column($json['data'], 'program_title'));
        foreach ($json['data'] as $baris) {
            $this->assertSame(PesanProgram::where('nama', $baris['customer_name'])->value('id'), $baris['id']);
            $this->assertStringContainsString('data-id="'.$baris['id'].'"', $baris['action']);
        }
    }

    // ==================================================================
    // Kode Promo
    // ==================================================================

    private function kolomPromo(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'code', 'name' => 'code'],
            ['data' => 'name', 'name' => 'name'],
            ['data' => 'value_formatted', 'name' => 'value'],
            ['data' => 'expiry_info', 'name' => 'expired_at'],
            ['data' => 'usage_info', 'name' => 'used_count'],
            ['data' => 'status_badge', 'name' => 'is_active'],
            ['data' => 'creator_name', 'name' => 'creator.name'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
    }

    private function promo(string $kode, User $pembuat): PromoCode
    {
        return PromoCode::create([
            'code' => $kode, 'name' => 'Promo '.$kode, 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'created_by' => $pembuat->id,
        ]);
    }

    public function test_kode_promo_tidak_bisa_dicari_atau_diurut_lewat_hash_password_pembuat(): void
    {
        $lain = User::factory()->create(['name' => 'Pembuat Lain']);
        $this->promo('PROMO1', $this->admin);
        $this->promo('PROMO2', $lain);
        $url = route('admin.promo-code.index');

        // Pencarian: awalan hash yang benar harus tidak berbeda dari nilai ngawur (kolom dilewati)
        $kolomSandi = $this->kolomPromo();
        $kolomSandi[7]['name'] = 'creator.password';
        $benar = substr($this->admin->password, 0, 7);
        [$jBenar, $isiBenar] = $this->dt($url, $kolomSandi, $benar);
        [$jSalah] = $this->dt($url, $kolomSandi, '$2y$99');
        $this->assertSame($jBenar['recordsFiltered'], $jSalah['recordsFiltered']);
        $this->assertSame($jBenar['data'], $jSalah['data']);

        // Pencarian kolom individual
        $kolomSandi[7]['search'] = ['value' => $benar, 'regex' => 'false'];
        [$jKolom] = $this->dt($url, $kolomSandi);
        $this->assertSame(2, $jKolom['recordsFiltered']);

        // Pengurutan: urutan tidak mengikuti hash
        [$jUrut, $isiUrut] = $this->dt($url, $kolomSandi, '', [['column' => 7, 'dir' => 'asc']]);
        $this->assertSame(array_column($jUrut['data'], 'code'), array_column($this->dt($url, $kolomSandi, '', [['column' => 7, 'dir' => 'desc']])[0]['data'], 'code'));

        foreach ([$isiBenar, $isiUrut] as $isi) {
            $this->assertStringNotContainsString('"password"', $isi);
        }
    }

    public function test_urut_pembuat_di_kode_promo_tidak_membocorkan_hash_dan_id_tetap_benar(): void
    {
        $zed = User::factory()->create(['name' => 'Zed']);
        $adi = User::factory()->create(['name' => 'Adi']);
        $this->promo('PROMOA', $zed);
        $this->promo('PROMOB', $adi);

        [$json, $isi] = $this->dt(route('admin.promo-code.index'), $this->kolomPromo(), '', [['column' => 7, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$zed, $adi, $this->admin]);
        $this->assertSame(['PROMOB', 'PROMOA'], array_column($json['data'], 'code'));
        foreach ($json['data'] as $baris) {
            $asli = PromoCode::where('code', $baris['code'])->firstOrFail();
            $this->assertSame($asli->id, $baris['id']);
            $this->assertStringContainsString('deletePromo('.$asli->id.')', $baris['action']);
            $this->assertStringContainsString(route('admin.promo-code.edit', $asli->id), $baris['action']);
        }
    }

    public function test_pencarian_dan_urut_sah_kode_promo_tetap_berfungsi(): void
    {
        $this->promo('BBB', $this->admin);
        $this->promo('AAA', $this->admin);
        $url = route('admin.promo-code.index');

        [$json] = $this->dt($url, $this->kolomPromo(), '', [['column' => 1, 'dir' => 'asc']]);
        $this->assertSame(['AAA', 'BBB'], array_column($json['data'], 'code'));

        [$json] = $this->dt($url, $this->kolomPromo(), 'AAA');
        $this->assertSame(['AAA'], array_column($json['data'], 'code'));

        [$json] = $this->dt($url, $this->kolomPromo(), 'Admin Utama');
        $this->assertSame(2, $json['recordsFiltered']);
    }

    // ==================================================================
    // Surat
    // ==================================================================

    private function kolomSurat(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'nomor_surat', 'name' => 'nomor_surat'],
            ['data' => 'tipe', 'name' => 'tipe'],
            ['data' => 'perihal', 'name' => 'perihal'],
            ['data' => 'tujuan', 'name' => 'tujuan_nama'],
            ['data' => 'status', 'name' => 'status'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
    }

    private function surat(string $perihal, User $pembuat, array $lain = []): Surat
    {
        return Surat::create(array_merge([
            'tipe' => 'external', 'perihal' => $perihal, 'tanggal_surat' => '2026-12-01',
            'tujuan_nama' => 'Bapak Uji', 'tujuan_perusahaan' => 'PT Uji', 'isi_surat' => '<p>Isi</p>',
            'penandatangan_nama' => 'Direktur', 'penandatangan_jabatan' => 'Direktur', 'status' => 'draft',
            'created_by' => $pembuat->id,
        ], $lain));
    }

    public function test_surat_tidak_bisa_dicari_atau_diurut_lewat_hash_password_pembuat(): void
    {
        $lain = User::factory()->create(['name' => 'Pembuat Lain']);
        $this->surat('Surat 1', $this->admin);
        $this->surat('Surat 2', $lain);
        $url = route('admin.surat.index');

        $kolom = $this->kolomSurat();
        $kolom[4]['name'] = 'creator.password';
        $benar = substr($this->admin->password, 0, 7);

        [$jBenar, $isiBenar] = $this->dt($url, $kolom, $benar);
        [$jSalah] = $this->dt($url, $kolom, '$2y$99');
        $this->assertSame($jBenar['recordsFiltered'], $jSalah['recordsFiltered']);

        $kolom[4]['search'] = ['value' => $benar, 'regex' => 'false'];
        [$jKolom] = $this->dt($url, $kolom);
        $this->assertSame(2, $jKolom['recordsFiltered']);

        [$jAsc] = $this->dt($url, $kolom, '', [['column' => 4, 'dir' => 'asc']]);
        [$jDesc] = $this->dt($url, $kolom, '', [['column' => 4, 'dir' => 'desc']]);
        $this->assertSame(array_column($jAsc['data'], 'id'), array_column($jDesc['data'], 'id'));
        $this->assertStringNotContainsString('"password"', $isiBenar);
    }

    public function test_urut_pembuat_di_daftar_surat_tidak_membocorkan_hash_dan_id_tetap_benar(): void
    {
        $zed = User::factory()->create(['name' => 'Zed']);
        $adi = User::factory()->create(['name' => 'Adi']);
        $a = $this->surat('Surat A', $zed);
        $b = $this->surat('Surat B', $adi);

        $kolom = $this->kolomSurat();
        $kolom[4]['name'] = 'creator.name';
        [$json, $isi] = $this->dt(route('admin.surat.index'), $kolom, '', [['column' => 4, 'dir' => 'asc']]);

        $this->assertTanpaRahasia($isi, $json, [$zed, $adi, $this->admin]);
        // Pembuat tidak tampil di tabel surat: kolom relasi ini dilewati, bukan di-join
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($json['data'], 'id'));
        foreach ($json['data'] as $baris) {
            $this->assertStringContainsString(route('admin.surat.show', $baris['id']), $baris['action']);
        }
    }

    public function test_pencarian_dan_urut_sah_surat_tetap_berfungsi(): void
    {
        $this->surat('Beta', $this->admin, ['tujuan_nama' => 'Zulu', 'nomor_surat' => '002/X']);
        $this->surat('Alfa', $this->admin, ['tujuan_nama' => 'Yankee', 'nomor_surat' => '001/X']);
        $url = route('admin.surat.index');

        [$json] = $this->dt($url, $this->kolomSurat(), '', [['column' => 1, 'dir' => 'asc']]);
        $this->assertCount(2, $json['data']);
        $this->assertStringContainsString('Alfa', $json['data'][0]['perihal']);

        [$json] = $this->dt($url, $this->kolomSurat(), 'Zulu');
        $this->assertSame(1, $json['recordsFiltered']);
        $this->assertStringContainsString('Beta', $json['data'][0]['perihal']);
    }

    // ==================================================================
    // XSS kecil: teks surat
    // ==================================================================

    public function test_perihal_dan_tujuan_surat_di_daftar_ter_escape(): void
    {
        $this->surat('"><script>alert(1)</script>', $this->admin, [
            'tujuan_nama' => '<img src=x onerror=alert(2)>', 'tujuan_perusahaan' => 'PT "><b>Bold</b>',
        ]);

        [$json] = $this->dt(route('admin.surat.index'), $this->kolomSurat());
        $baris = $json['data'][0];

        foreach (['perihal', 'tujuan'] as $kunci) {
            $this->assertStringNotContainsString('<script>', $baris[$kunci]);
            $this->assertStringNotContainsString('<img', $baris[$kunci]);
            $this->assertStringNotContainsString('<b>', $baris[$kunci]);
        }

        $dom = new \DOMDocument;
        @$dom->loadHTML('<div>'.$baris['perihal'].$baris['tujuan'].'</div>');
        $this->assertSame(0, $dom->getElementsByTagName('script')->length);
        $this->assertSame(0, $dom->getElementsByTagName('img')->length);
        foreach ($dom->getElementsByTagName('div') as $div) {
            $this->assertFalse($div->hasAttribute('onerror'));
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $baris['perihal']);
    }

    public function test_pratinjau_alumni_di_form_referral_memakai_text_bukan_html(): void
    {
        $sumber = file_get_contents(resource_path('views/referral_code/create.blade.php'));

        // Nama/email dari data-name/data-email atau input tidak boleh disisipkan mentah lewat .html()
        $this->assertStringNotContainsString('html(`<strong>${name}', $sumber);
        $this->assertStringNotContainsString('${email', $sumber);
        $this->assertStringContainsString('.text(name)', $sumber);
    }

    public function test_reset_password_alumni_tidak_lagi_membuat_modal_atau_menampilkan_password(): void
    {
        $sumber = file_get_contents(resource_path('views/referral_code/index.blade.php'));

        // Dulu modal berisi email + password baru yang disisipkan ke HTML; kini hanya toast berisi pesan server
        // (Toastify 1.12 meng-escape teks secara bawaan, selama escapeMarkup tidak dimatikan).
        $this->assertStringNotContainsString('credentialsModal', $sumber);
        $this->assertStringNotContainsString('pwdToCopy', $sumber);
        $this->assertStringNotContainsString('data.password', $sumber);
        $this->assertStringNotContainsString('value="${data.email}"', $sumber);
        $this->assertStringNotContainsString('escapeMarkup: false', $sumber);
        $this->assertStringContainsString('showToast(data.message', $sumber);
    }

    public function test_tombol_aksi_peserta_meng_escape_nama_di_atribut_data(): void
    {
        \App\Models\Peserta::create(['nama' => 'X" onmouseover="alert(1)', 'alamat' => 'Jl. Uji']);

        $kolom = [
            ['data' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'nama'],
            ['data' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
        [$json] = $this->dt(route('admin.peserta.index'), $kolom);
        $aksi = $json['data'][0]['action'];

        $this->assertStringNotContainsString('X" onmouseover', $aksi);
        $this->assertStringContainsString('data-nama="X&quot; onmouseover=&quot;alert(1)"', $aksi);

        $dom = new \DOMDocument;
        @$dom->loadHTML('<div>'.$aksi.'</div>');
        foreach ($dom->getElementsByTagName('button') as $tombol) {
            $this->assertFalse($tombol->hasAttribute('onmouseover'));
        }
    }

    public function test_pencarian_umum_bersama_urut_relasi_tidak_error_dan_tidak_bocor(): void
    {
        $zed = $this->pemilik('Zed');
        $program = $this->program('Program Uji');
        $this->pesanan('Satu', $this->kode('KODEA', $zed), $program);
        $this->pesanan('Dua', $this->kode('KODEB', $this->pemilik('Adi')), $program);

        // Pencarian umum + urut relasi: tanpa join, kolom name/status/created_at tidak ambigu
        [$json, $isi] = $this->dt(route('admin.referral-code.index'), $this->kolomReferral(), 'KODE', [['column' => 4, 'dir' => 'asc']]);
        $this->assertSame(['KODEB', 'KODEA'], array_column($json['data'], 'code'));
        $this->assertTanpaRahasia($isi, $json, [$zed, $this->admin]);

        [$json, $isi] = $this->dt(route('admin.referral-code.cashback-report'), $this->kolomCashback(), 'Uji', [['column' => 4, 'dir' => 'asc']]);
        $this->assertSame(2, $json['recordsFiltered']);
        $this->assertTanpaRahasia($isi, $json, [$zed, $this->admin]);
    }
}
