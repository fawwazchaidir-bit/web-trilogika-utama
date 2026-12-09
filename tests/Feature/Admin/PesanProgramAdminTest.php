<?php

namespace Tests\Feature\Admin;

use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\User;
use App\Notifications\AdminInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Test karakterisasi S1-c: tombol aksi DataTables pesanan, promosi ke alumni, dan
 * ekspor ke peserta. Ditulis terhadap PesanProgramController sebelum dipecah dan
 * dijalankan ulang tanpa diubah. (Badge/status/jadwal sudah dikunci oleh
 * Security\DataTables\PesanProgramDataTableTest.)
 */
class PesanProgramAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super-admin', 'admin', 'alumni', 'guest'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('super-admin');
    }

    private function pesanan(array $override = [], array $forced = []): PesanProgram
    {
        $program = Program::first() ?? Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);

        $order = PesanProgram::unguarded(fn () => PesanProgram::create(array_merge([
            'id_program' => $program->id,
            'nama' => 'Dewi Lestari', 'email' => 'dewi@example.com', 'no_hp' => '081234567890',
            'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
            'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
            'nama_sekolah' => 'Univ Uji',
        ], $override)));
        $order->forceFill(array_merge(['status' => 'paid_full', 'harga' => 1000000], $forced))->save();

        return $order;
    }

    private function dt(string $url, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($url.'?draw=1&start=0&length=10');
    }

    // ------------------------------------------------------------------
    // Tombol aksi DataTables
    // ------------------------------------------------------------------

    /**
     * Tombol Lihat dan Ubah tetap ikon di baris; aksi sekunder (Export, Alumni, Hapus) satu dropdown. Dulu lima tombol ikon
     * sebaris selebar ~190px dan membuat kontainer tabel bergulir pada layar 1280px (Hapus dkk terpotong); isi tes ini diubah
     * dari HTML lima tombol menjadi struktur dropdown, dengan kelas/atribut pemicu skrip halaman (export-to-peserta,
     * promote-to-alumni, deletePost) tetap sama.
     */
    public function test_html_tombol_aksi_super_admin_pesanan_lunas(): void
    {
        $order = $this->pesanan();
        $id = $order->id;

        $aksi = $this->dt(route('admin.pesan-program.index'))->assertOk()->json('data.0.action');

        // Yang terlihat di baris: Lihat, Ubah, dan pemicu dropdown, tidak lebih
        $this->assertStringContainsString('<a href="'.route('admin.pesan-program.show', $id).'" class="btn icon btn-primary"><i class="bi bi-eye"></i></a>', $aksi);
        $this->assertStringContainsString('<a href="'.route('admin.pesan-program.edit', $id).'" class="btn icon btn-warning"><i class="bi bi-pencil"></i></a>', $aksi);
        $this->assertSame(3, substr_count($aksi, 'class="btn icon'), 'Hanya Lihat, Ubah, dan pemicu dropdown yang boleh sebaris.');
        $this->assertStringContainsString('data-bs-toggle="dropdown"', $aksi);
        // Menu absolut terpotong oleh .table-responsive: popper harus fixed, rata kanan lewat placement. Kelas
        // dropdown-menu-end (right:0) membuat menu fixed terukur selebar layar dan menempel di tepi layar, di luar tombolnya.
        $this->assertStringContainsString('data-bs-popper-config=\'{"strategy":"fixed","placement":"bottom-end"}\'', $aksi);
        $this->assertStringContainsString('<ul class="dropdown-menu">', $aksi);
        $this->assertStringNotContainsString('dropdown-menu-end', $aksi);

        // Isi dropdown: Export, Jadikan Alumni (paid_full & belum alumni), lalu Hapus di paling bawah setelah pemisah
        $menu = substr($aksi, strpos($aksi, '<ul class="dropdown-menu'));
        $this->assertStringContainsString('class="dropdown-item export-to-peserta" data-id="'.$id.'"', $menu);
        $this->assertStringContainsString('class="dropdown-item promote-to-alumni" data-id="'.$id.'"', $menu);
        $this->assertStringContainsString('class="dropdown-item text-danger" onclick="deletePost('.$id.')"', $menu);
        $this->assertLessThan(strpos($menu, 'deletePost('), strpos($menu, 'dropdown-divider'), 'Pemisah mendahului Hapus.');
        $this->assertLessThan(strpos($menu, 'dropdown-divider'), strpos($menu, 'promote-to-alumni'), 'Hapus paling bawah.');
        // Tombol pemicu skrip tidak ada di luar dropdown
        $this->assertStringNotContainsString('deletePost', substr($aksi, 0, strpos($aksi, '<ul class="dropdown-menu')));
    }

    public function test_html_tombol_aksi_admin_biasa_dan_status_belum_lunas_dan_alumni(): void
    {
        $biasa = $this->pesanan(['nama' => 'Belum Lunas', 'email' => 'a@example.com'], ['status' => 'process_full']);
        $alumni = $this->pesanan(['nama' => 'Sudah Alumni', 'email' => 'b@example.com'], ['is_alumni' => true]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $rows = collect($this->dt(route('admin.pesan-program.index'), $admin)->assertOk()->json('data'))->keyBy('nama');

        // Admin biasa: tanpa hapus (dan tanpa pemisah menu). Belum lunas: tanpa Jadikan Alumni.
        $aksi = $rows['Belum Lunas']['action'];
        $this->assertStringContainsString('<a href="'.route('admin.pesan-program.show', $biasa->id).'" class="btn icon btn-primary">', $aksi);
        $this->assertStringContainsString('class="dropdown-item export-to-peserta" data-id="'.$biasa->id.'"', $aksi);
        $this->assertStringNotContainsString('deletePost', $aksi);
        $this->assertStringNotContainsString('dropdown-divider', $aksi);
        $this->assertStringNotContainsString('promote-to-alumni', $aksi);
        $this->assertSame(3, substr_count($aksi, 'class="btn icon'));

        // Alumni: keterangan "Sudah Alumni" (bukan tombol) menggantikan Jadikan Alumni
        $this->assertStringContainsString('<span class="dropdown-item-text text-success"><i class="bi bi-mortarboard-fill me-2"></i>Sudah Alumni</span>', $rows['Sudah Alumni']['action']);
        $this->assertStringNotContainsString('promote-to-alumni', $rows['Sudah Alumni']['action']);
    }

    public function test_webinar_index_memakai_view_dan_ajax_yang_sama(): void
    {
        $this->actingAs($this->admin)->get(route('admin.pesan-webinar.index'))->assertOk()->assertViewIs('pesan_program.webinar_index');
        $this->actingAs($this->admin)->get(route('admin.pesan-program.index'))->assertOk()->assertViewIs('pesan_program.index');
    }

    // ------------------------------------------------------------------
    // Promosi ke alumni
    // ------------------------------------------------------------------

    public function test_promosi_alumni_membuat_akun_baru_tanpa_menampilkan_password(): void
    {
        // Dulu respons memuat password 8 karakter yang tampil di layar admin. Kini admin tidak pernah
        // memegang password: akun dibuat dengan password acak panjang dan pemilik diundang lewat email.
        Notification::fake();
        $order = $this->pesanan();

        $res = $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Alumni berhasil dibuat!')
            ->assertJsonPath('email', 'dewi@example.com')
            ->assertJsonPath('akun_baru', true)
            ->assertJsonPath('undangan_terkirim', true)
            ->assertJsonMissingPath('password');

        $user = User::where('email', 'dewi@example.com')->firstOrFail();
        $this->assertSame('Dewi Lestari', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('alumni'));
        $this->assertNotEmpty($user->password);
        $this->assertNull($user->password_set_at);
        $this->assertSame($user->id, $res->json('user_id'));
        Notification::assertSentTo($user, AdminInvitation::class);

        $order->refresh();
        $this->assertTrue((bool) $order->is_alumni);
        $this->assertSame($user->id, $order->alumni_user_id);
    }

    public function test_promosi_alumni_memakai_akun_yang_sudah_ada_tanpa_password(): void
    {
        $user = User::factory()->create(['name' => 'Nama Lama', 'email' => 'dewi@example.com']);
        $lama = $user->password;
        $order = $this->pesanan();

        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'message' => 'Berhasil ditandai sebagai alumni (user sudah ada).',
                'email' => 'dewi@example.com',
                'user_id' => $user->id,
                'akun_baru' => false,
            ]);

        $user->refresh();
        $this->assertTrue($user->hasRole('alumni'));
        $this->assertSame('Nama Lama', $user->name);
        $this->assertSame($lama, $user->password);
        $this->assertSame($user->id, $order->fresh()->alumni_user_id);
        $this->assertSame(1, User::where('email', 'dewi@example.com')->count());
    }

    public function test_promosi_alumni_akun_yang_sudah_beralumni_tetap_jalan(): void
    {
        $user = User::factory()->create(['email' => 'dewi@example.com']);
        $user->assignRole('alumni');
        $order = $this->pesanan();

        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('password');

        $this->assertSame(1, $user->fresh()->roles()->where('name', 'alumni')->count());
    }

    public function test_promosi_alumni_ditolak_bila_sudah_alumni(): void
    {
        $user = User::factory()->create();
        $order = $this->pesanan([], ['is_alumni' => true, 'alumni_user_id' => $user->id]);
        $jumlahUser = User::count();

        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertStatus(409)
            ->assertExactJson(['success' => false, 'message' => 'Peserta ini sudah menjadi alumni.']);

        $this->assertSame($jumlahUser, User::count());
    }

    public function test_promosi_alumni_tanda_alumni_tanpa_user_dianggap_belum(): void
    {
        // is_alumni=true tapi alumni_user_id kosong: tidak dihitung "sudah alumni"
        $order = $this->pesanan([], ['is_alumni' => true, 'alumni_user_id' => null]);

        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertOk()->assertJsonPath('success', true);

        $this->assertNotNull($order->fresh()->alumni_user_id);
    }

    public function test_promosi_alumni_gagal_dijawab_500_dan_pesanan_tidak_ditandai(): void
    {
        // Role alumni tidak ada -> assignRole melempar; controller membungkusnya jadi JSON 500
        Role::where('name', 'alumni')->delete();
        $order = $this->pesanan();

        $res = $this->actingAs($this->admin)->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertStatus(500)
            ->assertJsonPath('success', false);

        $this->assertSame('Gagal menjadikan peserta sebagai alumni. Silakan coba lagi.', $res->json('message'));
        $order->refresh();
        $this->assertFalse((bool) $order->is_alumni);
        $this->assertNull($order->alumni_user_id);
    }

    // ------------------------------------------------------------------
    // Ekspor ke peserta
    // ------------------------------------------------------------------

    public function test_ekspor_ke_peserta_memetakan_kolom(): void
    {
        $order = $this->pesanan();

        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.export-to-peserta', $order->id))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Data berhasil diexport ke peserta');

        $p = Peserta::where('email', 'dewi@example.com')->firstOrFail();
        $this->assertSame('Dewi Lestari', $p->nama);
        $this->assertSame('081234567890', $p->telepon);
        $this->assertSame('P', $p->jenis_kelamin);
        $this->assertSame('1995-03-04', $p->tanggal_lahir->toDateString());
        $this->assertSame('Bandung', $p->tempat_lahir);
        $this->assertSame('Jl. Domisili 2', $p->alamat);
        $this->assertSame('active', $p->status);
        $this->assertSame($order->id_program, $p->program_id);
    }

    public function test_ekspor_ke_peserta_menolak_duplikat_email_atau_telepon(): void
    {
        $order = $this->pesanan();
        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.export-to-peserta', $order->id))->assertOk();

        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.export-to-peserta', $order->id))
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Peserta sudah ada dengan email/telepon yang sama.')
            ->assertJsonPath('peserta.email', 'dewi@example.com');

        $lain = $this->pesanan(['nama' => 'Lain', 'email' => 'lain@example.com']);
        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.export-to-peserta', $lain->id))
            ->assertStatus(409, 'Telepon sama dengan peserta pertama');

        $this->assertSame(1, Peserta::count());
    }

    public function test_ekspor_ke_peserta_jenis_kelamin_tak_dikenal_jadi_null(): void
    {
        $order = $this->pesanan(['jenis_kelamin' => 'Laki-laki', 'email' => 'a@example.com', 'no_hp' => '0811']);
        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.export-to-peserta', $order->id))->assertOk();
        $this->assertSame('L', Peserta::where('email', 'a@example.com')->value('jenis_kelamin'));

        $order2 = $this->pesanan(['jenis_kelamin' => '???', 'email' => 'b@example.com', 'no_hp' => '0822']);
        $this->actingAs($this->admin)->postJson(route('admin.pesan-program.export-to-peserta', $order2->id))
            ->assertOk()->assertJsonPath('peserta.jenis_kelamin', null);
        $this->assertNull(Peserta::where('email', 'b@example.com')->value('jenis_kelamin'));
    }

    // ------------------------------------------------------------------
    // Hapus dan ubah status
    // ------------------------------------------------------------------

    public function test_hapus_hanya_super_admin(): void
    {
        $order = $this->pesanan();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->delete(route('admin.pesan-program.destroy', $order->id))
            ->assertRedirect(route('admin.pesan-program.index'))
            ->assertSessionHas('error', 'Anda tidak memiliki izin untuk menghapus data pendaftaran.');
        $this->assertNotNull(PesanProgram::find($order->id));

        $this->actingAs($this->admin)->delete(route('admin.pesan-program.destroy', $order->id))
            ->assertRedirect(route('admin.pesan-program.index'))
            ->assertSessionHas('success', 'Program berhasil di hapus');
        $this->assertNull(PesanProgram::find($order->id));
    }

    public function test_update_status_hanya_nilai_yang_dikenal(): void
    {
        $order = $this->pesanan([], ['status' => 'process_full']);

        $this->actingAs($this->admin)->put(route('admin.pesan-program.update', $order->id), ['status' => 'dp'])
            ->assertSessionHasErrors('status');
        $this->assertSame('process_full', $order->fresh()->status);

        $this->actingAs($this->admin)->put(route('admin.pesan-program.update', $order->id), ['status' => 'canceled'])
            ->assertRedirect(route('admin.pesan-program.index'))
            ->assertSessionHas('success', 'Program berhasil diperbarui');
        $this->assertSame('canceled', $order->fresh()->status);
    }
}
