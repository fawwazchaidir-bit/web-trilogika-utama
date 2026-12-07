<?php

namespace Tests\Feature\Admin;

use App\Models\PesanProgram;
use App\Models\Peserta;
use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kegagalan ekspor pendaftar ke peserta tidak boleh membocorkan teks exception
 * (SQL, path, dsb.) ke admin. Detail hanya masuk log server.
 */
class ExportKePesertaPesanUmumTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super-admin', 'admin', 'guest'] as $nama) {
            Role::findOrCreate($nama);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('super-admin');
    }

    protected function tearDown(): void
    {
        Peserta::flushEventListeners();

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

    private function ekspor(PesanProgram $order)
    {
        return $this->actingAs($this->admin)
            ->postJson(route('admin.pesan-program.export-to-peserta', $order->id));
    }

    public function test_kegagalan_ekspor_memberi_pesan_umum_dan_mencatat_log(): void
    {
        $order = $this->pesanan();

        Peserta::creating(function () {
            throw new \RuntimeException('SQLSTATE[HY000] rahasia-internal tabel pesertas');
        });

        Log::spy();

        $res = $this->ekspor($order)
            ->assertStatus(500)
            ->assertExactJson(['success' => false, 'message' => 'Gagal mengekspor data ke peserta. Silakan coba lagi.']);

        $this->assertStringNotContainsString('rahasia-internal', $res->getContent());
        $this->assertStringNotContainsString('SQLSTATE', $res->getContent());

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($pesan, $konteks) => $pesan === 'Ekspor pendaftar ke peserta gagal'
                && $konteks['pesan_program_id'] === $order->id
                && str_contains($konteks['error'], 'rahasia-internal'))
            ->once();

        $this->assertSame(0, Peserta::count());
    }

    public function test_jalur_sukses_dan_duplikat_tidak_berubah(): void
    {
        $order = $this->pesanan();

        $this->ekspor($order)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Data berhasil diexport ke peserta');

        $this->ekspor($order)
            ->assertStatus(409)
            ->assertJsonPath('message', 'Peserta sudah ada dengan email/telepon yang sama.');
    }
}
