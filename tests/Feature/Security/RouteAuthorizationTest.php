<?php

namespace Tests\Feature\Security;

use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * TUGAS 2.2 — W3: otorisasi route & UserPolicy.
 */
class RouteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'super-admin', 'guest', 'alumni'] as $role) {
            Role::findOrCreate($role);
        }
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    // ------------------------------------------------------------------
    // Route yang dihapus
    // ------------------------------------------------------------------

    public function test_route_program_edit_non_admin_sudah_dihapus(): void
    {
        $this->assertFalse(Route::has('program.edit'));

        $program = Program::create(['title' => 'Program Uji', 'harga' => 1000, 'content' => 'x', 'status' => 'active']);

        // Guest tidak bisa lagi membuka form edit admin lewat URL lama.
        $this->get('/programs/'.$program->id.'/edit')->assertNotFound();
        // User biasa (login, bukan admin) juga tidak.
        $this->actingAs($this->userWithRole('guest'))
            ->get('/programs/'.$program->id.'/edit')
            ->assertNotFound();
    }

    public function test_route_edit_program_versi_admin_tetap_dilindungi(): void
    {
        $program = Program::create(['title' => 'Program Uji', 'harga' => 1000, 'content' => 'x', 'status' => 'active']);
        $url = route('admin.program.edit', $program);

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->userWithRole('guest'))->get($url)->assertForbidden();
    }

    public function test_cek_imagick_sudah_dihapus(): void
    {
        $this->get('/cek-imagick')->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Grup alumni
    // ------------------------------------------------------------------

    public function test_grup_alumni_menolak_user_tanpa_role_alumni(): void
    {
        $guest = $this->userWithRole('guest');
        $noRole = User::factory()->create();
        $admin = $this->userWithRole('admin');

        foreach ([$guest, $noRole, $admin] as $user) {
            $this->actingAs($user)->get(route('alumni.dashboard'))->assertForbidden();
            $this->actingAs($user)->get(route('alumni.settings'))->assertForbidden();
            $this->actingAs($user)
                ->put(route('alumni.update-password'), [
                    'current_password' => 'password',
                    'password' => 'password-baru-123',
                    'password_confirmation' => 'password-baru-123',
                ])
                ->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->get(route('alumni.dashboard'))->assertRedirect(route('login'));
    }

    public function test_alumni_tetap_bisa_masuk_dashboard_dan_settings(): void
    {
        $alumni = $this->userWithRole('alumni');

        $this->actingAs($alumni)->get(route('alumni.dashboard'))->assertOk();
        $this->actingAs($alumni)->get(route('alumni.settings'))->assertOk();
    }

    // ------------------------------------------------------------------
    // UserPolicy::delete via UserController::destroy
    // ------------------------------------------------------------------

    public function test_admin_tidak_bisa_menghapus_super_admin(): void
    {
        $admin = $this->userWithRole('admin');
        $super = $this->userWithRole('super-admin');

        $this->actingAs($admin)->delete(route('admin.user.destroy', $super))->assertForbidden();

        $this->assertModelExists($super);
    }

    public function test_admin_tidak_bisa_menghapus_diri_sendiri(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)->delete(route('admin.user.destroy', $admin))->assertForbidden();

        $this->assertModelExists($admin);
    }

    public function test_super_admin_tidak_bisa_menghapus_diri_sendiri(): void
    {
        $super = $this->userWithRole('super-admin');

        $this->actingAs($super)->delete(route('admin.user.destroy', $super))->assertForbidden();

        $this->assertModelExists($super);
    }

    public function test_super_admin_boleh_menghapus_super_admin_lain(): void
    {
        $super = $this->userWithRole('super-admin');
        $other = $this->userWithRole('super-admin');

        $this->actingAs($super)->delete(route('admin.user.destroy', $other))->assertRedirect();

        $this->assertModelMissing($other);
    }

    public function test_admin_biasa_tidak_bisa_menghapus_user_apa_pun(): void
    {
        // Hapus permanen kini hanya untuk super-admin (admin biasa memakai Suspend lewat super-admin).
        $admin = $this->userWithRole('admin');
        $target = $this->userWithRole('guest');

        $this->actingAs($admin)->delete(route('admin.user.destroy', $target))->assertForbidden();

        $this->assertModelExists($target);
    }

    public function test_super_admin_boleh_menghapus_user_biasa_tanpa_riwayat(): void
    {
        $super = $this->userWithRole('super-admin');
        $target = $this->userWithRole('guest');

        $this->actingAs($super)->delete(route('admin.user.destroy', $target))->assertRedirect();

        $this->assertModelMissing($target);
    }

    public function test_user_non_admin_tidak_bisa_menghapus_user(): void
    {
        $guest = $this->userWithRole('guest');
        $target = $this->userWithRole('guest');

        $this->actingAs($guest)->delete(route('admin.user.destroy', $target))->assertForbidden();

        $this->assertModelExists($target);
    }

    // ------------------------------------------------------------------
    // Celah serupa di method UserController lain
    // ------------------------------------------------------------------

    public function test_admin_tidak_bisa_melihat_atau_mengubah_data_super_admin(): void
    {
        $admin = $this->userWithRole('admin');
        $super = $this->userWithRole('super-admin');
        $emailAsli = $super->email;

        $this->actingAs($admin)->getJson(route('admin.user.edit', $super))->assertForbidden();

        $this->actingAs($admin)
            ->put(route('admin.user.update', $super), [
                'name' => 'Diambil Alih',
                'email' => 'pengambil@example.com',
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
            ])
            ->assertForbidden();

        $super->refresh();
        $this->assertSame($emailAsli, $super->email);
        $this->assertNotSame('Diambil Alih', $super->name);
    }

    public function test_admin_masih_bisa_mengubah_user_biasa(): void
    {
        $admin = $this->userWithRole('admin');
        $target = $this->userWithRole('guest');

        $this->actingAs($admin)
            ->put(route('admin.user.update', $target), ['name' => 'Nama Baru', 'email' => $target->email])
            ->assertRedirect(route('admin.user.index'));

        $this->assertSame('Nama Baru', $target->fresh()->name);
    }

    public function test_admin_tidak_bisa_membuat_user_baru(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)
            ->post(route('admin.user.store'), [
                'name' => 'Super Baru',
                'email' => 'super-baru@example.com',
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
                'role' => 'super-admin',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'super-baru@example.com']);
    }

    public function test_admin_tidak_bisa_mengubah_role(): void
    {
        $admin = $this->userWithRole('admin');
        $target = $this->userWithRole('guest');

        $this->actingAs($admin)
            ->patchJson(route('admin.user.update-role', $target->id), ['role' => 'super-admin'])
            ->assertForbidden();

        $this->assertTrue($target->fresh()->hasRole('guest'));
        $this->assertFalse($target->fresh()->hasRole('super-admin'));
    }
}
