<?php

namespace Tests\Feature\Security\DataTables;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Tugas 1 (PR #9): (a) teks buatan pengguna di laporan referral/cashback dan daftar
 * pendaftaran harus ter-escape (stored XSS), dan (b) DataTables hanya boleh mencari/mengurutkan
 * kolom yang tampil (hash password tidak boleh jadi oracle pencarian).
 */
class ReferralCashbackXssWhitelistTest extends TestCase
{
    use RefreshDatabase;

    private const SCRIPT = '<script>alert(1)</script>';

    private const ATRIBUT = 'X" onmouseover="alert(1)';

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

    private function program(string $judul = 'Program Uji'): Program
    {
        return Program::create(['title' => $judul, 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    }

    private function pemilik(string $nama, string $email = 'pemilik@example.com'): User
    {
        $user = User::factory()->create(['name' => $nama, 'email' => $email]);
        $user->assignRole('alumni');

        return $user;
    }

    private function kode(array $atribut = []): ReferralCode
    {
        return ReferralCode::create(array_merge([
            'code' => 'REF', 'type' => 'cashback', 'name' => 'Ref', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'used_count' => 0, 'created_by' => $this->admin->id,
        ], $atribut));
    }

    private function pesanan(string $nama, string $email, ReferralCode $kode, ?Program $program = null, string $status = 'paid_full'): PesanProgram
    {
        $order = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => ($program ?? Program::first() ?? $this->program())->id,
            'nama' => $nama, 'email' => $email, 'no_hp' => '0812',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1',
        ]));
        $order->forceFill([
            'status' => $status, 'harga' => 1000000, 'cashback_amount' => 50000,
            'referral_code_id' => $kode->id,
        ])->save();

        return $order;
    }

    /**
     * @param  list<array<string,mixed>>  $kolom  kolom persis seperti konfigurasi view
     */
    private function dt(string $url, array $kolom, string $cari = '', array $tambahan = []): array
    {
        $kolom = array_map(fn ($c) => $c + ['searchable' => 'true', 'orderable' => 'true'], $kolom);
        $query = array_merge([
            'draw' => 1, 'start' => 0, 'length' => 25,
            'columns' => $kolom, 'search' => ['value' => $cari, 'regex' => 'false'],
        ], $tambahan);

        // Request DataTables disimpan sebagai singleton; reset agar beberapa request dalam satu test tidak saling terbawa
        $this->app->forgetInstance('datatables.request');
        $this->app->forgetInstance('datatables');

        $res = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($url.'?'.http_build_query($query));
        $res->assertOk();

        return $res->json();
    }

    /** Kolom daftar kode referral (resources/views/referral_code/index.blade.php). */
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

    /** Kolom laporan cashback lama (resources/views/referral_code/cashback_report.blade.php). */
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

    private function urlReferral(): string
    {
        return route('admin.referral-code.index');
    }

    private function urlCashback(): string
    {
        return route('admin.referral-code.cashback-report');
    }

    // ==================================================================
    // 1a. Stored XSS
    // ==================================================================

    public function test_daftar_referral_meng_escape_nama_pemilik(): void
    {
        $pemilik = $this->pemilik(self::SCRIPT, 'xss@example.com');
        $this->kode(['code' => 'XSS', 'user_id' => $pemilik->id]);

        $row = $this->dt($this->urlReferral(), $this->kolomReferral())['data'][0];

        $this->assertStringNotContainsString('<script>', $row['owner_name']);
        $this->assertSame(
            '&lt;script&gt;alert(1)&lt;/script&gt;<br><small class="text-muted">xss@example.com</small>',
            $row['owner_name']
        );
    }

    public function test_daftar_referral_tidak_menyisipkan_nama_ke_onclick(): void
    {
        $pemilik = $this->pemilik(self::ATRIBUT, 'attr@example.com');
        $this->kode(['code' => 'ATTR', 'user_id' => $pemilik->id]);

        $row = $this->dt($this->urlReferral(), $this->kolomReferral())['data'][0];

        // Nama keluar dari atribut data-* yang ter-escape, bukan dari JavaScript inline
        $this->assertStringNotContainsString('onmouseover="alert', $row['action']);
        $this->assertStringNotContainsString('X" onmouseover', $row['action']);
        $this->assertStringContainsString('data-name="X&quot; onmouseover=&quot;alert(1)"', $row['action']);
        $this->assertStringContainsString('data-id="'.$pemilik->id.'"', $row['action']);
        $this->assertStringContainsString('onclick="resetPassword(this.dataset.id, this.dataset.name)"', $row['action']);
        $this->assertStringNotContainsString('addslashes', $row['action']);
        $this->assertStringNotContainsString("resetPassword({$pemilik->id}, '", $row['action']);

        // Atribut onmouseover tidak boleh menjadi atribut elemen yang sebenarnya
        $dom = new \DOMDocument;
        @$dom->loadHTML('<div>'.$row['action'].'</div>');
        foreach ($dom->getElementsByTagName('button') as $tombol) {
            $this->assertFalse($tombol->hasAttribute('onmouseover'));
        }
    }

    public function test_daftar_referral_nama_dengan_tanda_kutip_tunggal_aman(): void
    {
        $pemilik = $this->pemilik("O'Brien \\' </script>", 'kutip@example.com');
        $this->kode(['code' => 'KUTIP', 'user_id' => $pemilik->id]);

        $row = $this->dt($this->urlReferral(), $this->kolomReferral())['data'][0];

        $this->assertStringNotContainsString("O'Brien", $row['action']);
        $this->assertStringNotContainsString('</script>', $row['action']);
        $this->assertStringContainsString('data-name="O&#039;Brien \\&#039; &lt;/script&gt;"', $row['action']);
    }

    public function test_laporan_cashback_meng_escape_nama_dan_email_pendaftar_serta_pemilik(): void
    {
        $pemilik = $this->pemilik(self::SCRIPT, 'pemilik@example.com');
        $kode = $this->kode(['code' => 'CB', 'user_id' => $pemilik->id]);
        $this->pesanan(self::ATRIBUT, 'a"b<i>@example.com', $kode);

        $row = $this->dt($this->urlCashback(), $this->kolomCashback())['data'][0];

        $this->assertSame(
            'X&quot; onmouseover=&quot;alert(1)<br><small class="text-muted">a&quot;b&lt;i&gt;@example.com</small>',
            $row['user_info']
        );
        $this->assertSame(
            '&lt;script&gt;alert(1)&lt;/script&gt;<br><small class="text-muted">pemilik@example.com</small>',
            $row['owner_info']
        );
        $this->assertStringNotContainsString('<script>', $row['owner_info']);
        $this->assertStringNotContainsString('<i>', $row['user_info']);
    }

    public function test_ringkasan_cashback_per_pemilik_meng_escape_nama_pemilik(): void
    {
        $pemilik = $this->pemilik(self::SCRIPT, 'pemilik@example.com');
        $kode = $this->kode(['code' => 'CB', 'user_id' => $pemilik->id]);
        $this->pesanan('Satu', 'satu@example.com', $kode);

        $kolom = [
            ['data' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'code', 'name' => 'code'],
            ['data' => 'owner_name', 'name' => 'user.name'],
        ];
        $row = $this->dt(route('admin.cashback-report.summary-data'), $kolom)['data'][0];

        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $row['owner_name']);
    }

    public function test_laporan_cashback_judul_program_dan_kode_tidak_menjadi_html(): void
    {
        $kode = $this->kode(['code' => 'CB']);
        $this->pesanan('Satu', 'satu@example.com', $kode, $this->program(self::SCRIPT));

        $row = $this->dt($this->urlCashback(), $this->kolomCashback())['data'][0];

        $this->assertStringNotContainsString('<script>', $row['program_name']);
        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $row['program_name']);
    }

    public function test_daftar_pendaftaran_meng_escape_judul_program(): void
    {
        $kode = $this->kode(['code' => 'CB']);
        $this->pesanan('Satu', 'satu@example.com', $kode, $this->program(self::ATRIBUT.'<script>alert(2)</script>'), 'pending');

        $kolom = [
            ['data' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'nama'],
            ['data' => 'created_at'],
            ['data' => 'program.title'],
            ['data' => 'status'],
            ['data' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
        $row = $this->dt('/admin/pesan-program', $kolom)['data'][0];

        $this->assertStringNotContainsString('<script>', $row['program']['title']);
        $this->assertSame('X&quot; onmouseover=&quot;alert(1)&lt;script&gt;alert(2)&lt;/script&gt;', $row['program']['title']);
    }

    public function test_daftar_pendaftaran_program_terhapus_tetap_berupa_html_penanda(): void
    {
        $kode = $this->kode(['code' => 'CB']);
        $order = $this->pesanan('Satu', 'satu@example.com', $kode, null, 'pending');
        $order->forceFill(['id_program' => 99999])->save();

        $kolom = [
            ['data' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'nama'],
            ['data' => 'program.title'],
        ];
        $row = $this->dt('/admin/pesan-program', $kolom)['data'][0];

        $this->assertSame('<span class="text-muted">(Program terhapus)</span>', $row['program']['title']);
    }

    // ==================================================================
    // 1b. Whitelist kolom DataTables
    // ==================================================================

    /** Pencarian lewat kolom `$kolom` (nama kolom/relasi) dengan kata kunci `$kata`. */
    private function cariKolom(string $url, array $kolomBawaan, string $kolom, string $kata): array
    {
        $kolomBawaan[0] = ['data' => $kolom, 'name' => $kolom, 'searchable' => 'true', 'orderable' => 'true'];

        return $this->dt($url, $kolomBawaan, $kata);
    }

    public function test_referral_tidak_bisa_mencari_hash_password_pemilik_maupun_pembuat(): void
    {
        $pemilik = $this->pemilik('Budi Santoso', 'budi@example.com');
        $this->kode(['code' => 'BUDI', 'user_id' => $pemilik->id]);

        $this->admin->forceFill(['remember_token' => 'tokenrahasia123'])->save();
        $awalPemilik = substr($pemilik->fresh()->password, 0, 12);
        $awalPembuat = substr($this->admin->fresh()->password, 0, 12);

        $this->assertSame(0, $this->cariKolom($this->urlReferral(), $this->kolomReferral(), 'user.password', $awalPemilik)['recordsFiltered']);
        $this->assertSame(0, $this->cariKolom($this->urlReferral(), $this->kolomReferral(), 'creator.password', $awalPembuat)['recordsFiltered']);
        $this->assertSame(0, $this->cariKolom($this->urlReferral(), $this->kolomReferral(), 'creator.remember_token', 'tokenrahasia123')['recordsFiltered']);
    }

    public function test_referral_tidak_bisa_diurutkan_berdasarkan_hash_password(): void
    {
        $pemilik = $this->pemilik('Budi Santoso', 'budi@example.com');
        $this->kode(['code' => 'BUDI', 'user_id' => $pemilik->id]);

        $kolom = $this->kolomReferral();
        $kolom[0] = ['data' => 'creator.password', 'name' => 'creator.password', 'searchable' => 'false', 'orderable' => 'true'];

        $ada = false;
        DB::listen(function ($q) use (&$ada) {
            if (str_contains($q->sql, 'password')) {
                $ada = true;
            }
        });
        $this->dt($this->urlReferral(), $kolom, '', ['order' => [['column' => 0, 'dir' => 'asc']]]);

        $this->assertFalse($ada, 'Kolom password tidak boleh dipakai dalam query pencarian/pengurutan');
    }

    public function test_cashback_tidak_bisa_mencari_hash_password_pemilik_kode_atau_pembuat(): void
    {
        $pemilik = $this->pemilik('Budi Santoso', 'budi@example.com');
        $kode = $this->kode(['code' => 'CB', 'user_id' => $pemilik->id]);
        $this->pesanan('Satu', 'satu@example.com', $kode);

        $awalPemilik = substr($pemilik->fresh()->password, 0, 12);
        $awalPembuat = substr($this->admin->fresh()->password, 0, 12);

        $this->assertSame(0, $this->cariKolom($this->urlCashback(), $this->kolomCashback(), 'referralCode.user.password', $awalPemilik)['recordsFiltered']);
        $this->assertSame(0, $this->cariKolom($this->urlCashback(), $this->kolomCashback(), 'referralCode.creator.password', $awalPembuat)['recordsFiltered']);
    }

    public function test_pencarian_umum_dan_per_kolom_yang_sah_tetap_bekerja_di_daftar_referral(): void
    {
        $budi = $this->pemilik('Budi Santoso', 'budi@example.com');
        $sari = $this->pemilik('Sari Dewi', 'sari@example.com');
        $this->kode(['code' => 'BUDI', 'name' => 'Promo Budi', 'user_id' => $budi->id]);
        $this->kode(['code' => 'SARI', 'name' => 'Promo Sari', 'user_id' => $sari->id]);
        $this->kode(['code' => 'TANPA', 'name' => 'Tanpa pemilik']);

        $kodeDari = fn (array $res) => array_column($res['data'], 'code');

        // kode, nama kode, nama pemilik (relasi), email pemilik (relasi), nama pembuat (relasi)
        $this->assertSame(['BUDI'], $kodeDari($this->dt($this->urlReferral(), $this->kolomReferral(), 'BUDI')));
        $this->assertSame(['SARI'], $kodeDari($this->dt($this->urlReferral(), $this->kolomReferral(), 'Promo Sari')));
        $this->assertSame(['SARI'], $kodeDari($this->dt($this->urlReferral(), $this->kolomReferral(), 'Sari Dewi')));
        $this->assertCount(3, $this->dt($this->urlReferral(), $this->kolomReferral(), 'Admin Utama')['data']);

        // Pencarian per kolom (kotak filter kolom)
        $kolom = $this->kolomReferral();
        $kolom[1]['search'] = ['value' => 'SARI'];
        $this->assertSame(['SARI'], $kodeDari($this->dt($this->urlReferral(), $kolom)));
    }

    public function test_urutan_kolom_yang_sah_tetap_diteruskan_ke_query_daftar_referral(): void
    {
        $this->kode(['code' => 'BBB']);
        $this->kode(['code' => 'AAA']);

        // Catatan: query dasar sudah punya order by created_at desc (perilaku lama, tidak diubah di sini);
        // yang dibuktikan: kolom sah tidak dibuang oleh whitelist sehingga tetap masuk ke ORDER BY.
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $this->dt($this->urlReferral(), $this->kolomReferral(), '', ['order' => [['column' => 1, 'dir' => 'asc']]]);

        $this->assertTrue(
            collect($sql)->contains(fn ($q) => str_contains($q, 'order by "created_at" desc, "code" asc')),
            'Urutan kolom code harus tetap masuk ke query'
        );
    }

    public function test_pencarian_dan_urutan_yang_sah_tetap_bekerja_di_laporan_cashback(): void
    {
        $budi = $this->pemilik('Budi Santoso', 'budi@example.com');
        $kodeBudi = $this->kode(['code' => 'KODEBUDI', 'user_id' => $budi->id]);
        $kodeLain = $this->kode(['code' => 'KODELAIN']);
        $this->pesanan('Zaki', 'zaki@example.com', $kodeBudi, $this->program('Pelatihan K3'));
        $this->pesanan('Rina', 'rina@example.com', $kodeLain, $this->program('Kelas Excel'));

        $nama = fn (array $res) => array_column($res['data'], 'nama');

        $this->assertSame(['Zaki'], $nama($this->dt($this->urlCashback(), $this->kolomCashback(), 'Zaki')));
        $this->assertSame(['Rina'], $nama($this->dt($this->urlCashback(), $this->kolomCashback(), 'Rina')));
        $this->assertSame(['Rina'], $nama($this->dt($this->urlCashback(), $this->kolomCashback(), 'Kelas Excel')));
        $this->assertSame(['Zaki'], $nama($this->dt($this->urlCashback(), $this->kolomCashback(), 'KODEBUDI')));
        $this->assertSame(['Zaki'], $nama($this->dt($this->urlCashback(), $this->kolomCashback(), 'Budi Santoso')));

        $res = $this->dt($this->urlCashback(), $this->kolomCashback(), '', ['order' => [['column' => 1, 'dir' => 'asc']]]);
        $this->assertSame(['Rina', 'Zaki'], $nama($res));
        $res = $this->dt($this->urlCashback(), $this->kolomCashback(), '', ['order' => [['column' => 1, 'dir' => 'desc']]]);
        $this->assertSame(['Zaki', 'Rina'], $nama($res));
    }

    /** Kolom ringkasan cashback per pemilik (resources/views/cashback_report/index.blade.php). */
    private function kolomRingkasan(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'code', 'name' => 'code'],
            ['data' => 'owner_name', 'name' => 'user.name'],
            ['data' => 'owner_email', 'name' => 'user.email'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
    }

    /** Kolom transaksi per kode (resources/views/cashback_report/detail.blade.php). */
    private function kolomTransaksi(): array
    {
        return [
            ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'orderable' => 'false', 'searchable' => 'false'],
            ['data' => 'customer_name', 'name' => 'nama'],
            ['data' => 'program_title', 'name' => 'program.title'],
            ['data' => 'order_date', 'name' => 'created_at'],
            ['data' => 'order_amount', 'name' => 'harga'],
            ['data' => 'cashback_formatted', 'name' => 'cashback_amount'],
            ['data' => 'status_badge', 'name' => 'cashback_transferred'],
            ['data' => 'action', 'name' => 'action', 'orderable' => 'false', 'searchable' => 'false'],
        ];
    }

    public function test_ringkasan_cashback_tidak_bisa_mencari_hash_password_pemilik_kode(): void
    {
        $pemilik = $this->pemilik('Budi Santoso', 'budi@example.com');
        $kode = $this->kode(['code' => 'CB', 'user_id' => $pemilik->id]);
        $this->pesanan('Satu', 'satu@example.com', $kode);

        $url = route('admin.cashback-report.summary-data');
        $awal = substr($pemilik->fresh()->password, 0, 12);

        // Pencarian per kolom (columns[0][search]): kolom di luar whitelist dilewati, jadi hash benar dan
        // nilai ngawur harus memberi hasil yang sama (tidak ada selisih yang bisa dijadikan oracle)
        $perKolom = function (string $nilai) use ($url) {
            $kolom = $this->kolomRingkasan();
            $kolom[0] = ['data' => 'user.password', 'name' => 'user.password', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => $nilai]];

            return $this->dt($url, $kolom)['recordsFiltered'];
        };
        $this->assertSame($perKolom('zzzzzzzzzzzz'), $perKolom($awal));

        $benar = $this->cariKolom($url, $this->kolomRingkasan(), 'user.password', $awal)['recordsFiltered'];
        $ngawur = $this->cariKolom($url, $this->kolomRingkasan(), 'user.password', 'zzzzzzzzzzzz')['recordsFiltered'];
        $this->assertSame(0, $benar);
        $this->assertSame($ngawur, $benar, 'Hasil pencarian hash harus tidak berbeda dari pencarian nilai ngawur');
    }

    public function test_ringkasan_cashback_tidak_bisa_diurutkan_berdasarkan_hash_password(): void
    {
        $pemilik = $this->pemilik('Budi Santoso', 'budi@example.com');
        $kode = $this->kode(['code' => 'CB', 'user_id' => $pemilik->id]);
        $this->pesanan('Satu', 'satu@example.com', $kode);

        $kolom = $this->kolomRingkasan();
        $kolom[0] = ['data' => 'user.password', 'name' => 'user.password', 'searchable' => 'false', 'orderable' => 'true'];

        $ada = false;
        DB::listen(function ($q) use (&$ada) {
            if (str_contains($q->sql, 'password')) {
                $ada = true;
            }
        });
        $this->dt(route('admin.cashback-report.summary-data'), $kolom, '', ['order' => [['column' => 0, 'dir' => 'asc']]]);

        $this->assertFalse($ada, 'Kolom password tidak boleh dipakai dalam query pencarian/pengurutan');
    }

    public function test_transaksi_cashback_tidak_bisa_mencari_kolom_yang_tidak_tampil(): void
    {
        $pemilik = $this->pemilik('Budi Santoso', 'budi@example.com');
        $kode = $this->kode(['code' => 'CB', 'user_id' => $pemilik->id]);
        $this->pesanan('Satu', 'rahasia@example.com', $kode);
        $this->pesanan('Dua', 'lain@example.com', $kode);

        $url = route('admin.cashback-report.transactions-data', $kode);

        // email tidak tampil di tabel: mencari "rahasia@example.com" tidak boleh menyaring baris
        $benar = $this->cariKolom($url, $this->kolomTransaksi(), 'email', 'rahasia@example.com')['recordsFiltered'];
        $ngawur = $this->cariKolom($url, $this->kolomTransaksi(), 'email', 'zzzzzzzzzzzz')['recordsFiltered'];
        $this->assertSame($ngawur, $benar, 'Kolom yang tidak tampil tidak boleh bisa dicari');

        // relasi program -> kolom yang tidak tampil juga tidak boleh bisa dicari
        $benar = $this->cariKolom($url, $this->kolomTransaksi(), 'program.content', 'x')['recordsFiltered'];
        $ngawur = $this->cariKolom($url, $this->kolomTransaksi(), 'program.content', 'zzzzzzzzzzzz')['recordsFiltered'];
        $this->assertSame($ngawur, $benar);
    }

    public function test_pencarian_yang_sah_tetap_bekerja_di_ringkasan_dan_transaksi_cashback(): void
    {
        $budi = $this->pemilik('Budi Santoso', 'budi@example.com');
        $sari = $this->pemilik('Sari Dewi', 'sari@example.com');
        $kodeBudi = $this->kode(['code' => 'KODEBUDI', 'user_id' => $budi->id]);
        $kodeSari = $this->kode(['code' => 'KODESARI', 'user_id' => $sari->id]);
        $this->pesanan('Zaki', 'zaki@example.com', $kodeBudi, $this->program('Pelatihan K3'));
        $this->pesanan('Rina', 'rina@example.com', $kodeBudi, $this->program('Kelas Excel'));
        $this->pesanan('Tono', 'tono@example.com', $kodeSari);

        $kodeDari = fn (array $res) => array_column($res['data'], 'code');
        $urlRingkasan = route('admin.cashback-report.summary-data');

        $this->assertSame(['KODEBUDI'], $kodeDari($this->dt($urlRingkasan, $this->kolomRingkasan(), 'KODEBUDI')));
        $this->assertSame(['KODESARI'], $kodeDari($this->dt($urlRingkasan, $this->kolomRingkasan(), 'Sari Dewi')));
        $this->assertSame(['KODEBUDI'], $kodeDari($this->dt($urlRingkasan, $this->kolomRingkasan(), 'budi@example.com')));

        $urlTransaksi = route('admin.cashback-report.transactions-data', $kodeBudi);
        $nama = fn (array $res) => array_column($res['data'], 'nama');

        $this->assertSame(['Zaki'], $nama($this->dt($urlTransaksi, $this->kolomTransaksi(), 'Zaki')));
        $this->assertSame(['Rina'], $nama($this->dt($urlTransaksi, $this->kolomTransaksi(), 'Kelas Excel')));
    }
}
