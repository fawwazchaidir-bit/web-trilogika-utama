<?php

namespace Tests\Feature\Admin;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pembuatan kode referral harus aman terhadap klik ganda dan permintaan bersamaan:
 * satu user hanya mendapat satu kode, dan bentrok unik (kode / email) dijawab pesan
 * umum, bukan error 500.
 *
 * Catatan: SQLite mengabaikan "FOR UPDATE", jadi kunci baris tidak terbukti di sini.
 * Yang diuji adalah pemeriksaan exists() di dalam transaksi dan penanganan
 * UniqueConstraintViolationException, yang berlaku sama di MySQL.
 */
class ReferralCodeKunciTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super-admin', 'admin', 'alumni', 'guest'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create(['email' => 'utama@example.com']);
        $this->admin->assignRole('super-admin');
    }

    protected function tearDown(): void
    {
        User::flushEventListeners();
        PesanProgram::flushEventListeners();
        ReferralCode::flushEventListeners();

        parent::tearDown();
    }

    private function simpan(array $data)
    {
        return $this->actingAs($this->admin)->post(route('admin.referral-code.store'), array_merge([
            'type' => 'cashback',
            'value' => 10,
            'is_percentage' => 1,
            'is_active' => 1,
        ], $data));
    }

    private function simpanUntukUserAda(User $user)
    {
        return $this->simpan(['selection_type' => 'existing', 'user_id' => $user->id]);
    }

    private function simpanBaru(array $override = [])
    {
        return $this->simpan(array_merge([
            'selection_type' => 'new',
            'new_name' => 'Citra Kirana',
            'new_email' => 'citra@example.com',
        ], $override));
    }

    /** Proses lain mengambil kode yang sama persis setelah kode dipilih, sebelum disimpan. */
    private function pesaingMengambilKode(): void
    {
        ReferralCode::creating(function (ReferralCode $model) {
            DB::table('referral_codes')->insert([
                'code' => $model->code, 'name' => 'Pesaing', 'type' => 'cashback', 'value' => 5,
                'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function test_klik_ganda_untuk_user_yang_sama_hanya_membuat_satu_kode(): void
    {
        $user = User::factory()->create(['name' => 'Citra Kirana', 'email' => 'citra@example.com']);

        $this->simpanUntukUserAda($user)->assertRedirect(route('admin.referral-code.index'));

        $kedua = $this->simpanUntukUserAda($user);

        $kedua->assertRedirect()->assertSessionHasErrors('user_id');
        $this->assertStringContainsString('sudah memiliki kode referral', session('errors')->first('user_id'));
        $this->assertSame(1, ReferralCode::where('user_id', $user->id)->count());
        $this->assertSame(['CITRAK'], ReferralCode::where('user_id', $user->id)->pluck('code')->all());
    }

    public function test_pemeriksaan_kode_yang_sudah_ada_dilakukan_di_dalam_transaksi(): void
    {
        $user = User::factory()->create(['name' => 'Citra Kirana', 'email' => 'citra@example.com']);

        // Proses lain selesai tepat setelah baris user dimuat di dalam transaksi controller,
        // sebelum pemeriksaan exists(). Pemeriksaan di luar transaksi tidak akan melihatnya.
        $sudah = false;
        User::retrieved(function (User $model) use (&$sudah, $user) {
            if (! $sudah && $model->id === $user->id && DB::transactionLevel() > 0) {
                $sudah = true;
                DB::table('referral_codes')->insert([
                    'code' => 'CITRAK', 'name' => 'Referral Citra', 'type' => 'cashback', 'value' => 10,
                    'user_id' => $user->id, 'created_by' => $this->admin->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->simpanUntukUserAda($user)->assertRedirect()->assertSessionHasErrors('user_id');

        $this->assertSame(1, ReferralCode::where('user_id', $user->id)->count());
    }

    public function test_bentrok_kode_unik_dijawab_pesan_umum_dan_membatalkan_user_baru(): void
    {
        $jumlahUser = User::count();
        $jumlahRole = DB::table('model_has_roles')->count();
        $this->pesaingMengambilKode();

        $this->simpanBaru()->assertRedirect()->assertSessionHasErrors('referral');

        $pesan = session('errors')->first('referral');
        $this->assertStringNotContainsString('SQLSTATE', $pesan);
        $this->assertStringNotContainsString('UNIQUE', $pesan);
        $this->assertSame($jumlahUser, User::count());
        $this->assertNull(User::where('email', 'citra@example.com')->first());
        $this->assertSame($jumlahRole, DB::table('model_has_roles')->count());
        // Sisipan pesaing ikut dibatalkan karena simulasinya berjalan di koneksi/transaksi yang sama.
        $this->assertSame(0, ReferralCode::count());
    }

    public function test_bentrok_kode_unik_untuk_user_yang_sudah_ada_tidak_500(): void
    {
        $user = User::factory()->create(['name' => 'Citra Kirana', 'email' => 'citra@example.com']);
        $this->pesaingMengambilKode();

        $this->simpanUntukUserAda($user)->assertRedirect()->assertSessionHasErrors('referral');

        $this->assertSame(0, ReferralCode::where('user_id', $user->id)->count());
    }

    public function test_bentrok_email_unik_saat_membuat_user_baru_dijawab_pesan_umum(): void
    {
        $jumlahUser = User::count();
        $jumlahRole = DB::table('model_has_roles')->count();

        // Proses lain mendaftarkan email yang sama persis sebelum akun ini tersimpan.
        $sudah = false;
        User::creating(function (User $model) use (&$sudah) {
            if (! $sudah) {
                $sudah = true;
                DB::table('users')->insert([
                    'name' => 'Pesaing', 'email' => $model->email, 'password' => 'x',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->simpanBaru()->assertRedirect()->assertSessionHasErrors('referral');

        $pesan = session('errors')->first('referral');
        $this->assertStringNotContainsString('SQLSTATE', $pesan);
        $this->assertStringNotContainsString('citra@example.com', $pesan);
        $this->assertSame($jumlahUser, User::count());
        $this->assertSame($jumlahRole, DB::table('model_has_roles')->count());
        $this->assertSame(0, ReferralCode::count());
    }

    public function test_bentrok_unik_dicatat_di_log_server(): void
    {
        Log::spy();
        $this->pesaingMengambilKode();

        $this->simpanBaru()->assertRedirect();

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_promosi_alumni_gagal_tidak_membocorkan_pesan_exception(): void
    {
        Log::spy();
        $program = Program::create(['title' => 'Program Uji', 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
        $order = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => $program->id,
            'nama' => 'Dewi Lestari', 'email' => 'dewi@example.com', 'no_hp' => '081234567890',
            'tempat_lahir' => 'Bandung', 'tgl_lahir' => '1995-03-04', 'jenis_kelamin' => 'Perempuan',
            'alamat_ktp' => 'Jl. KTP 1', 'alamat_domisili' => 'Jl. Domisili 2', 'pendidikan' => 'S1',
            'nama_sekolah' => 'Univ Uji',
        ]));
        $order->forceFill(['status' => 'paid_full', 'harga' => 1000000])->save();

        PesanProgram::updating(function () {
            throw new \RuntimeException('SQLSTATE rahasia: tabel internal');
        });

        $res = $this->actingAs($this->admin)
            ->postJson(route('admin.pesan-program.promote-to-alumni', $order->id))
            ->assertStatus(500)
            ->assertJsonPath('success', false);

        $this->assertStringNotContainsString('SQLSTATE', $res->getContent());
        $this->assertStringNotContainsString('rahasia', $res->getContent());
        Log::shouldHaveReceived('error')->once();
    }
}
