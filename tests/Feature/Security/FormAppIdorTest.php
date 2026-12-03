<?php

namespace Tests\Feature\Security;

use App\Models\DataPekerjaan;
use App\Models\User;
use App\Models\UserData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * TUGAS 1.1 — C3: IDOR pada form APL-01.
 */
class FormAppIdorTest extends TestCase
{
    use RefreshDatabase;

    private function makeUserData(User $user, array $overrides = []): UserData
    {
        return UserData::create(array_merge([
            'user_id' => $user->id,
            'nama' => 'Nama '.$user->id,
            'alamat' => 'Alamat '.$user->id,
            'telepon' => '0812000'.$user->id,
            'nik' => '340000000000000'.$user->id,
            'provinsi' => '34',
            'kabupaten' => '3471',
            'kecamatan' => '3471010',
            'kalurahan' => '3471010001',
            'kode_pos' => '55111',
            'pendidikan' => 'S1',
            'nama_sekolah' => 'Universitas Uji',
            'jenis_kelamin' => 'L',
            'tempat_lahir' => 'Yogyakarta',
            'tanggal_lahir' => '1990-01-01',
            'warga_negara' => 'Indonesia',
        ], $overrides));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'nama' => 'Nama Baru',
            'alamat' => 'Alamat Baru',
            'telepon' => '081299999999',
            'nik' => '3471999999999999',
            'provinsi' => '34',
            'kabupaten' => '3471',
            'kecamatan' => '3471010',
            'kalurahan' => '3471010001',
            'kode_pos' => '55222',
            'pendidikan' => 'S2',
            'nama_sekolah' => 'Universitas Baru',
            'jenis_kelamin' => 'L',
            'tempat_lahir' => 'Sleman',
            'tanggal_lahir' => '1991-02-02',
            'warga_negara' => 'Indonesia',
            'jabatan' => 'Manajer',
            'nama_institusi' => 'PT Uji',
        ], $overrides);
    }

    public function test_update_hanya_mengubah_data_user_yang_login(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $this->makeUserData($userA);
        $dataB = $this->makeUserData($userB);

        $this->actingAs($userA)
            ->patch(route('form.app.update'), $this->payload())
            ->assertRedirect('dashboard');

        $this->assertDatabaseHas('user_data', [
            'user_id' => $userA->id,
            'nama' => 'Nama Baru',
            'nik' => '3471999999999999',
        ]);

        // Data user B tidak tersentuh
        $this->assertSame($dataB->only(['nama', 'nik', 'alamat']), $dataB->fresh()->only(['nama', 'nik', 'alamat']));
    }

    public function test_id_user_lain_di_url_tidak_lagi_diterima(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $this->makeUserData($userA);
        $dataB = $this->makeUserData($userB);

        // Pola serangan lama: PATCH /form-app/{id milik B}
        $this->actingAs($userA)
            ->patch('/form-app/'.$dataB->id, $this->payload())
            ->assertStatus(405);

        $this->assertSame('Nama '.$userB->id, $dataB->fresh()->nama);
    }

    public function test_input_user_id_dari_form_diabaikan(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $this->makeUserData($userA);
        $dataB = $this->makeUserData($userB);

        $this->actingAs($userA)
            ->patch(route('form.app.update'), $this->payload(['user_id' => $userB->id]))
            ->assertRedirect('dashboard');

        $this->assertSame('Nama '.$userB->id, $dataB->fresh()->nama);
        $this->assertSame($userA->id, UserData::where('nama', 'Nama Baru')->value('user_id'));
    }

    public function test_data_pekerjaan_dibuat_jika_belum_ada(): void
    {
        // Sebelumnya: $dataPekerjaan null -> error 500 (W9)
        $user = User::factory()->create();
        $this->makeUserData($user);
        $this->assertDatabaseMissing('data_pekerjaans', ['user_id' => $user->id]);

        $this->actingAs($user)
            ->patch(route('form.app.update'), $this->payload())
            ->assertRedirect('dashboard');

        $this->assertSame('Manajer', DataPekerjaan::where('user_id', $user->id)->value('jabatan'));
    }

    public function test_tamu_tidak_bisa_update(): void
    {
        $this->patch(route('form.app.update'), $this->payload())->assertRedirect('/login');
    }

    public function test_tidak_ada_route_form_app_yang_menerima_parameter(): void
    {
        $route = Route::getRoutes()->getByName('form.app.update');

        $this->assertSame([], $route->parameterNames());
    }
}
