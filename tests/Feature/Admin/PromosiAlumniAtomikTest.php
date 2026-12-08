<?php

namespace Tests\Feature\Admin;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Promosi alumni dan pembuatan kode referral harus atomik: kegagalan di tengah tidak
 * boleh meninggalkan akun yatim, role tanpa penanda, atau penanda tanpa akun.
 *
 * Catatan: SQLite mengabaikan "FOR UPDATE", jadi kunci baris tidak terbukti di sini.
 * Yang diuji adalah rollback dan pemeriksaan ulang status alumni di dalam transaksi.
 */
class PromosiAlumniAtomikTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Role 'alumni' sengaja TIDAK dibuat di sini; tiap test membuatnya bila perlu.
        foreach (['super-admin', 'admin', 'guest'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create(['email' => 'utama@example.com']);
        $this->admin->assignRole('super-admin');
    }

    protected function tearDown(): void
    {
        PesanProgram::flushEventListeners();
        ReferralCode::flushEventListeners();

        parent::tearDown();
    }

    private function pesanan(): PesanProgram
    {
        $program = Program::first() ?? Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);

        $order = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => $program->id,
            'nama' => 'Dewi Lestari', 'email' => 'dewi@example.com', 'no_hp' => '081234567890',
            'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
            'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
            'nama_sekolah' => 'Univ Uji',
        ]));
        $order->forceFill(['status' => 'paid_full', 'harga' => 1000000])->save();

        return $order;
    }

    private function promosi(PesanProgram $order)
    {
        return $this->actingAs($this->admin)
            ->postJson(route('admin.pesan-program.promote-to-alumni', $order->id));
    }

    private function simpanReferralBaru(array $override = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.referral-code.store'), array_merge([
            'selection_type' => 'new',
            'new_name' => 'Citra Kirana',
            'new_email' => 'citra@example.com',
            'type' => 'cashback',
            'value' => 10,
            'is_percentage' => 1,
            'is_active' => 1,
        ], $override));
    }

    // ------------------------------------------------------------------
    // PesanProgramController::promoteToAlumni
    // ------------------------------------------------------------------

    public function test_promosi_gagal_karena_role_alumni_tidak_ada_tidak_meninggalkan_user_atau_penanda(): void
    {
        $order = $this->pesanan();
        $jumlahUser = User::count();

        $this->promosi($order)->assertStatus(500)->assertJson(['success' => false]);

        $this->assertSame($jumlahUser, User::count());
        $this->assertNull(User::where('email', 'dewi@example.com')->first());
        $this->assertFalse((bool) $order->fresh()->is_alumni);
        $this->assertNull($order->fresh()->alumni_user_id);
    }

    public function test_promosi_gagal_saat_menandai_pesanan_membatalkan_user_dan_role(): void
    {
        Role::findOrCreate('alumni');
        $order = $this->pesanan();
        $jumlahUser = User::count();
        $jumlahRole = DB::table('model_has_roles')->count();

        PesanProgram::updating(function () {
            throw new \RuntimeException('simulasi gagal simpan pesanan');
        });

        $this->promosi($order)
            ->assertStatus(500)
            ->assertExactJson(['success' => false, 'message' => 'Gagal menjadikan peserta sebagai alumni. Silakan coba lagi.']);

        $this->assertSame($jumlahUser, User::count());
        $this->assertSame($jumlahRole, DB::table('model_has_roles')->count());
        $this->assertFalse((bool) $order->fresh()->is_alumni);
        $this->assertNull($order->fresh()->alumni_user_id);
    }

    public function test_promosi_bisa_diulang_setelah_gagal_dan_hanya_membuat_satu_user(): void
    {
        $order = $this->pesanan();

        $this->promosi($order)->assertStatus(500);

        Role::findOrCreate('alumni');

        $res = $this->promosi($order)->assertOk()->assertJson(['success' => true, 'message' => 'Alumni berhasil dibuat!']);

        $this->assertTrue($res->json('akun_baru'));
        $this->assertArrayNotHasKey('password', $res->json());
        $this->assertSame(1, User::where('email', 'dewi@example.com')->count());
        $this->assertSame($res->json('user_id'), $order->fresh()->alumni_user_id);
    }

    public function test_promosi_memeriksa_ulang_status_alumni_di_dalam_transaksi(): void
    {
        Role::findOrCreate('alumni');
        $order = $this->pesanan();
        $pemenang = User::factory()->create(['email' => 'pemenang@example.com']);
        $pemenang->assignRole('alumni');
        $jumlahUser = User::count();

        // Simulasi proses lain yang selesai tepat setelah pesanan dimuat route model binding:
        // model di controller basi (belum alumni), tetapi baris di database sudah ditandai.
        $sudah = false;
        PesanProgram::retrieved(function (PesanProgram $model) use (&$sudah, $order, $pemenang) {
            if (! $sudah && $model->id === $order->id) {
                $sudah = true;
                DB::table('pesan_programs')->where('id', $order->id)
                    ->update(['is_alumni' => 1, 'alumni_user_id' => $pemenang->id]);
            }
        });

        $this->promosi($order)
            ->assertStatus(409)
            ->assertExactJson(['success' => false, 'message' => 'Peserta ini sudah menjadi alumni.']);

        $this->assertSame($jumlahUser, User::count());
        $this->assertSame($pemenang->id, $order->fresh()->alumni_user_id);
    }

    // ------------------------------------------------------------------
    // ReferralCodeController::store
    // ------------------------------------------------------------------

    public function test_store_referral_gagal_membuat_kode_tidak_meninggalkan_user_baru(): void
    {
        Role::findOrCreate('alumni');
        $jumlahUser = User::count();
        $jumlahRole = DB::table('model_has_roles')->count();

        ReferralCode::creating(function () {
            throw new \RuntimeException('simulasi gagal buat kode');
        });

        $this->simpanReferralBaru()->assertStatus(500);

        $this->assertSame($jumlahUser, User::count());
        $this->assertNull(User::where('email', 'citra@example.com')->first());
        $this->assertSame($jumlahRole, DB::table('model_has_roles')->count());
        $this->assertSame(0, ReferralCode::count());
    }

    public function test_store_referral_gagal_sinkron_program_membatalkan_user_dan_kode(): void
    {
        Role::findOrCreate('alumni');
        $program = Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
        $jumlahUser = User::count();
        $jumlahRole = DB::table('model_has_roles')->count();

        DB::listen(function ($query) {
            if (str_contains($query->sql, 'referral_code_program') && str_starts_with(strtolower($query->sql), 'insert')) {
                throw new \RuntimeException('simulasi gagal sinkron program');
            }
        });

        $this->simpanReferralBaru(['programs' => [$program->id]])->assertStatus(500);

        $this->assertSame($jumlahUser, User::count());
        $this->assertNull(User::where('email', 'citra@example.com')->first());
        $this->assertSame($jumlahRole, DB::table('model_has_roles')->count());
        $this->assertSame(0, ReferralCode::count());
    }
}
