<?php

namespace Tests\Feature\Security\DataTables;

use App\Models\FbMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TUGAS 2.6 (W6): DataTables lead Facebook Ads server-side.
 */
class FbMessageDataTableTest extends TestCase
{
    use DataTableFixtures;
    use RefreshDatabase;

    private User $admin;

    /** Kolom persis seperti resources/views/fbMessage/index.blade.php */
    private function kolom(): array
    {
        return [
            ['data' => 'DT_RowIndex'],
            ['data' => 'name'],
            ['data' => 'fbads.title'],
            ['data' => 'created_at'],
            ['data' => 'updated_at'],
            ['data' => 'action'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->bekukanWaktu();
        $this->admin = $this->buatSuperAdmin();
        $this->buatDataFbMessage(14);
    }

    private function nama(array $rows): array
    {
        return array_column($rows, 'name');
    }

    public function test_hanya_baris_halaman_yang_dimuat_dan_paging_bekerja(): void
    {
        $res = $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 5, '', 0, 'asc'), null, [FbMessage::class]);

        $rows = $this->assertStrukturDt($res, 14, 14, 5);
        $this->assertSame(5, $this->hidrasi[FbMessage::class] ?? 0, 'Semua lead dimuat ke PHP (belum server-side)');
        $this->assertSame(['Lead-14', 'Lead-13', 'Lead-12', 'Lead-11', 'Lead-10'], $this->nama($rows));
        $this->assertSame(range(1, 5), array_column($rows, 'DT_RowIndex'));

        $hal3 = $this->assertStrukturDt($this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 10, 5, '', 0, 'asc')), 14, 14, 4);
        $this->assertSame(['Lead-04', 'Lead-03', 'Lead-02', 'Lead-01'], $this->nama($hal3));
        $this->assertSame([11, 12, 13, 14], array_column($hal3, 'DT_RowIndex'));
    }

    public function test_sql_tidak_memuat_kolom_turunan(): void
    {
        foreach ([
            $this->paramDt($this->kolom(), 0, 10, 'Lead', 0, 'asc'),
            $this->paramDt($this->kolom(), 0, 10, '', 4, 'desc'),   // updated_at (turunan)
            $this->paramDt($this->kolom(), 0, 10, '', 5, 'desc'),   // action
        ] as $param) {
            $this->ambilDt('/admin/fbMessage', $param)->assertOk();
            $this->assertSqlTanpaKolomTurunan();
        }
    }

    public function test_cari_nama_dan_judul_iklan(): void
    {
        $byNama = $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 10, 'Lead-12'));
        $rows = $this->assertStrukturDt($byNama, 14, 1, 1);
        $this->assertSame(['Lead-12'], $this->nama($rows));

        // Judul iklan dicari lewat relasi fbads
        $byIklan = $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50, 'Webinar K3'));
        $this->assertStrukturDt($byIklan, 14, 14, 14);

        $tidakAda = $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50, 'iklan-lain'));
        $this->assertStrukturDt($tidakAda, 14, 0, 0);
    }

    public function test_urut_berdasarkan_nama_dan_judul_iklan(): void
    {
        $asc = $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50, '', 1, 'asc'))->json('data');
        $desc = $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50, '', 1, 'desc'))->json('data');

        $this->assertSame('Lead-01', $this->nama($asc)[0]);
        $this->assertSame('Lead-14', $this->nama($desc)[0]);

        // Urut judul iklan: semua sama, tidak error, dan tetap lengkap
        $this->assertCount(14, $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50, '', 2, 'asc'))->json('data'));
    }

    public function test_isi_kolom_tetap_sama(): void
    {
        $rows = collect($this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50))->json('data'))->keyBy('name');

        $r = $rows['Lead-03'];                                   // status 'check'
        $this->assertSame('2026-11-04 08:00:00 WIB', $r['created_at']);
        $this->assertSame('21 minutes', $r['updated_at']);       // 3 * 7 menit
        $this->assertSame('Iklan Webinar K3', $r['fbads']['title']);
        $this->assertStringContainsString('https://wa.me/628120000003?text='.urlencode('Halo, Selamat Pagi Bapak/Ibu Lead-03, perkenalkan saya <<Nama CS>> , apakah ada yang bisa kami bantu untuk informasi program Iklan Webinar K3'), $r['action']);
        $this->assertStringContainsString('btn-primary btn-status', $r['action']);
        $this->assertStringContainsString('bi-check-circle', $r['action']);
        $this->assertStringContainsString('deletePost('.$r['id'].')', $r['action']);

        $uncheck = $rows['Lead-04']['action'];
        $this->assertStringContainsString('btn-secondary btn-status', $uncheck);
        $this->assertStringContainsString('bi-x-circle', $uncheck);
    }

    public function test_lead_dengan_iklan_terhapus_tidak_membuat_500(): void
    {
        FbMessage::unguarded(fn () => FbMessage::create(['fbads_id' => 9999, 'name' => 'Lead Yatim', 'no_tlp' => '62811', 'instansi' => 'PT X']));

        $res = $this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50, 'Yatim'));

        $rows = $this->assertStrukturDt($res, 15, 1, 1);
        $this->assertStringContainsString('wa.me/62811', $rows[0]['action']);
    }

    public function test_no_tlp_berisi_payload_atribut_tidak_menjadi_xss_di_kolom_aksi(): void
    {
        FbMessage::unguarded(fn () => FbMessage::create([
            'fbads_id' => 9999, 'name' => 'Lead Jahat',
            'no_tlp' => '6281" onmouseover="alert(document.cookie)" x="', 'instansi' => 'PT X',
        ]));

        $rows = $this->assertStrukturDt($this->ambilDt('/admin/fbMessage', $this->paramDt($this->kolom(), 0, 50, 'Jahat')), 15, 1, 1);

        $this->assertStringContainsString('href="https://wa.me/6281?text=', $rows[0]['action']);
        $this->assertStringNotContainsString('onmouseover', $rows[0]['action']);
    }

    public function test_meta_store_menolak_nomor_telepon_bukan_angka(): void
    {
        $iklan = \App\Models\FbAds::first();
        $payload = ['fbads_id' => $iklan->id, 'name' => 'Penyerang', 'institution' => 'PT X'];

        $this->postJson('/meta/sukses', $payload + ['phone' => '6281" onmouseover="alert(1)" x="'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->assertDatabaseMissing('fb_messages', ['name' => 'Penyerang']);

        $this->postJson('/meta/sukses', $payload + ['phone' => '+6281234567890'])->assertOk();
        $this->assertDatabaseHas('fb_messages', ['name' => 'Penyerang', 'no_tlp' => '+6281234567890']);
    }

    public function test_non_ajax_menampilkan_view_dan_view_server_side(): void
    {
        $this->actingAs($this->admin)->get('/admin/fbMessage')->assertOk()->assertViewIs('fbMessage.index');
        $this->assertStringContainsString('serverSide: true', file_get_contents(resource_path('views/fbMessage/index.blade.php')));
    }
}
