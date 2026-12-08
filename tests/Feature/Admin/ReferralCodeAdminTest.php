<?php

namespace Tests\Feature\Admin;

use App\Models\PesanProgram;
use App\Models\Program;
use App\Models\PromoCode;
use App\Models\ReferralCode;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AdminInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Test karakterisasi S1-c: kode referral di admin (CRUD, DataTables, reset password
 * alumni), validasi kode publik, dan laporan cashback lama. Ditulis terhadap kode
 * sebelum ReferralCodeController dipecah dan dijalankan ulang tanpa diubah.
 */
class ReferralCodeAdminTest extends TestCase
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

    private function program(string $judul = 'Program Uji'): Program
    {
        return Program::create(['title' => $judul, 'harga' => 1000000, 'content' => 'x', 'status' => 'active']);
    }

    private function alumni(string $nama = 'Budi Santoso', string $email = 'budi@example.com'): User
    {
        $user = User::factory()->create(['name' => $nama, 'email' => $email]);
        $user->assignRole('alumni');

        return $user;
    }

    private function referral(array $atribut = []): ReferralCode
    {
        return ReferralCode::create(array_merge([
            'code' => 'REF', 'type' => 'cashback', 'name' => 'Ref', 'value' => 10, 'is_percentage' => true,
            'is_active' => true, 'used_count' => 0, 'created_by' => $this->admin->id,
        ], $atribut));
    }

    private function ajax(string $url)
    {
        return $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get($url);
    }

    // ------------------------------------------------------------------
    // Daftar (DataTables)
    // ------------------------------------------------------------------

    public function test_index_html_membawa_persentase_cashback_bawaan(): void
    {
        $this->actingAs($this->admin)->get(route('admin.referral-code.index'))
            ->assertOk()
            ->assertViewIs('referral_code.index')
            ->assertViewHas('defaultCashback', 5);

        Setting::setValue('referral_cashback_percentage', 12, 'integer');

        $this->actingAs($this->admin)->get(route('admin.referral-code.index'))
            ->assertViewHas('defaultCashback', '12');
    }

    public function test_index_ajax_merender_kolom_html(): void
    {
        $pemilik = $this->alumni('Budi Santoso', 'budi@example.com');
        $this->referral(['code' => 'BUDI', 'type' => 'cashback', 'value' => 10, 'is_percentage' => true, 'user_id' => $pemilik->id]);
        $this->referral(['code' => 'DISKON', 'type' => 'discount', 'value' => 50000, 'is_percentage' => false, 'is_active' => false]);

        $rows = $this->ajax(route('admin.referral-code.index').'?draw=1&start=0&length=10')
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $rows);
        $byCode = collect($rows)->keyBy('code');

        $budi = $byCode['BUDI'];
        $this->assertSame('<span class="badge bg-info">Cashback</span>', $budi['type_badge']);
        $this->assertSame('10%', $budi['value_formatted']);
        $this->assertSame('<span class="badge bg-success">Aktif</span>', $budi['status_badge']);
        $this->assertSame('Admin Utama', $budi['creator_name']);
        $this->assertSame('Budi Santoso<br><small class="text-muted">budi@example.com</small>', $budi['owner_name']);
        $this->assertSame(
            '<div class="btn-group">'
            .'<a href="'.route('admin.referral-code.edit', $budi['id']).'" class="btn btn-sm btn-warning" title="Edit"><i class="bi bi-pencil"></i></a>'
            .'<button type="button" class="btn btn-sm btn-info" data-id="'.$pemilik->id.'" data-name="Budi Santoso" onclick="resetPassword(this.dataset.id, this.dataset.name)" title="Reset Password"><i class="bi bi-key"></i></button>'
            .'<button type="button" class="btn btn-sm btn-danger" onclick="deleteReferral('.$budi['id'].')" title="Hapus"><i class="bi bi-trash"></i></button>'
            .'</div>',
            $budi['action']
        );

        $diskon = $byCode['DISKON'];
        $this->assertSame('<span class="badge bg-success">Diskon</span>', $diskon['type_badge']);
        $this->assertSame('Rp 50.000', $diskon['value_formatted']);
        $this->assertSame('<span class="badge bg-secondary">Nonaktif</span>', $diskon['status_badge']);
        $this->assertSame('<span class="text-muted">-</span>', $diskon['owner_name']);
        $this->assertStringNotContainsString('resetPassword', $diskon['action']);
    }

    public function test_index_ajax_terbaru_di_atas(): void
    {
        $this->referral(['code' => 'LAMA'])->forceFill(['created_at' => now()->subDays(2)])->save();
        $this->referral(['code' => 'BARU'])->forceFill(['created_at' => now()])->save();

        $rows = $this->ajax(route('admin.referral-code.index').'?draw=1&start=0&length=10')->json('data');

        $this->assertSame(['BARU', 'LAMA'], array_column($rows, 'code'));
    }

    // ------------------------------------------------------------------
    // Konfigurasi, form, store
    // ------------------------------------------------------------------

    public function test_update_konfigurasi_menyimpan_persentase_default(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.referral-code.update-config'), ['cashback_percentage' => 7])
            ->assertRedirect()
            ->assertSessionHas('success', 'Konfigurasi berhasil disimpan');

        $this->assertSame('7', Setting::getValue('referral_cashback_percentage'));
        $this->assertSame('integer', Setting::where('key', 'referral_cashback_percentage')->value('type'));

        $this->actingAs($this->admin)
            ->post(route('admin.referral-code.update-config'), ['cashback_percentage' => 101])
            ->assertSessionHasErrors('cashback_percentage');
    }

    public function test_form_create_hanya_menawarkan_user_tanpa_kode(): void
    {
        $sudah = $this->alumni('Sudah Punya', 'sudah@example.com');
        $this->referral(['code' => 'SUDAH', 'user_id' => $sudah->id]);
        $belum = User::factory()->create(['name' => 'Belum Punya', 'email' => 'belum@example.com']);
        $program = $this->program();

        $res = $this->actingAs($this->admin)->get(route('admin.referral-code.create'))
            ->assertOk()
            ->assertViewIs('referral_code.create');

        $eligible = $res->viewData('eligibleUsers');
        $this->assertTrue($eligible->contains('id', $belum->id));
        $this->assertFalse($eligible->contains('id', $sudah->id));
        $this->assertSame([$program->id], $res->viewData('uncategorizedPrograms')->pluck('id')->all());
        $this->assertSame(
            $eligible->pluck('name')->sort()->values()->all(),
            $eligible->pluck('name')->all(),
            'Urut nama'
        );
    }

    public function test_store_untuk_user_yang_sudah_ada_memberi_role_alumni(): void
    {
        $user = User::factory()->create(['name' => 'Siti Aminah', 'email' => 'siti@example.com']);
        $program = $this->program();

        $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
            'selection_type' => 'existing',
            'user_id' => $user->id,
            'type' => 'cashback',
            'value' => 10,
            'is_percentage' => '1',
            'is_active' => '1',
            'max_usage' => 5,
            'programs' => [$program->id],
        ])->assertRedirect(route('admin.referral-code.index'))
            ->assertSessionHas('success', 'Kode referral berhasil dibuat untuk Siti Aminah. Kode: SITIAM (User sudah ada, role alumni/affiliate dipastikan)');

        $this->assertTrue($user->fresh()->hasRole('alumni'));
        $kode = ReferralCode::where('code', 'SITIAM')->firstOrFail();
        $this->assertSame('Referral Siti Aminah', $kode->name);
        $this->assertSame('cashback', $kode->type);
        $this->assertSame($user->id, $kode->user_id);
        $this->assertSame($this->admin->id, $kode->created_by);
        $this->assertTrue((bool) $kode->is_percentage);
        $this->assertTrue((bool) $kode->is_active);
        $this->assertTrue((bool) $kode->is_admin_created);
        $this->assertSame(5, $kode->max_usage);
        $this->assertSame([$program->id], $kode->programs()->pluck('programs.id')->all());
    }

    public function test_store_untuk_user_baru_membuat_akun_alumni_dan_mengundang_lewat_email_tanpa_password(): void
    {
        // Dulu pesan sukses memuat "Email: ... | Password: ..." (password 8 karakter tampil di layar admin).
        // Kini akun baru diundang mengatur passwordnya sendiri lewat email; admin tidak melihat password apa pun.
        Notification::fake();

        $res = $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
            'selection_type' => 'new',
            'new_name' => 'Rina Wati',
            'new_email' => 'rina@example.com',
            'type' => 'discount',
            'value' => 25000,
        ]);

        $res->assertRedirect(route('admin.referral-code.index'));
        $this->assertSame(
            'Kode referral berhasil dibuat untuk Rina Wati. Kode: RINAWA | Akun alumni baru dibuat. '
            .'Email undangan untuk mengatur password sudah dikirim ke rina@example.com (berlaku 24 jam).',
            session('success')
        );
        $this->assertStringNotContainsStringIgnoringCase('Password:', session('success'));

        $user = User::where('email', 'rina@example.com')->firstOrFail();
        $this->assertSame('Rina Wati', $user->name);
        $this->assertNotNull($user->password);
        $this->assertNull($user->password_set_at);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('alumni'));
        Notification::assertSentTo($user, AdminInvitation::class);

        $kode = ReferralCode::where('code', 'RINAWA')->firstOrFail();
        $this->assertSame('discount', $kode->type);
        $this->assertFalse((bool) $kode->is_percentage);
        $this->assertFalse((bool) $kode->is_active);
        $this->assertSame($user->id, $kode->user_id);
    }

    public function test_store_kode_unik_dengan_akhiran_angka_dan_nama_pendek(): void
    {
        $this->referral(['code' => 'BUDISA']);
        $budi = User::factory()->create(['name' => 'Budi Santoso']);
        $al = User::factory()->create(['name' => 'Al']);

        foreach ([$budi, $al] as $u) {
            $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
                'selection_type' => 'existing', 'user_id' => $u->id, 'type' => 'cashback', 'value' => 5,
            ])->assertRedirect();
        }

        $this->assertSame($budi->id, ReferralCode::where('code', 'BUDISA1')->value('user_id'));
        $this->assertSame($al->id, ReferralCode::where('code', 'ALX')->value('user_id'));
    }

    public function test_store_validasi(): void
    {
        $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
            'selection_type' => 'new', 'type' => 'cashback', 'value' => 5,
        ])->assertSessionHasErrors(['new_name', 'new_email']);

        User::factory()->create(['email' => 'dipakai@example.com']);
        $this->actingAs($this->admin)->post(route('admin.referral-code.store'), [
            'selection_type' => 'new', 'new_name' => 'X', 'new_email' => 'dipakai@example.com', 'type' => 'cashback', 'value' => 5,
        ])->assertSessionHasErrors(['new_email']);

        $this->assertSame(0, ReferralCode::count());
    }

    // ------------------------------------------------------------------
    // Edit, update, hapus
    // ------------------------------------------------------------------

    public function test_form_edit_memuat_alumni_program_dan_pilihan_terpilih(): void
    {
        $alumni = $this->alumni();
        User::factory()->create(['name' => 'Bukan Alumni']);
        $program = $this->program();
        $kode = $this->referral(['code' => 'EDIT']);
        $kode->programs()->sync([$program->id]);

        $res = $this->actingAs($this->admin)->get(route('admin.referral-code.edit', $kode))
            ->assertOk()
            ->assertViewIs('referral_code.edit');

        $this->assertSame([$alumni->id], $res->viewData('alumniUsers')->pluck('id')->all());
        $this->assertSame([$program->id], $res->viewData('selectedPrograms'));
        $this->assertSame([$program->id], $res->viewData('uncategorizedPrograms')->pluck('id')->all());
    }

    public function test_update_mengubah_kode_jadi_huruf_besar_dan_sinkron_program(): void
    {
        $a = $this->program('A');
        $b = $this->program('B');
        $kode = $this->referral(['code' => 'LAMA']);
        $kode->programs()->sync([$a->id]);

        $this->actingAs($this->admin)->put(route('admin.referral-code.update', $kode), [
            'code' => 'baru1', 'name' => 'Nama Baru', 'type' => 'discount', 'value' => 15,
            'programs' => [$b->id],
        ])->assertRedirect(route('admin.referral-code.index'))
            ->assertSessionHas('success', 'Kode referral berhasil diupdate');

        $kode->refresh();
        $this->assertSame('BARU1', $kode->code);
        $this->assertSame('Nama Baru', $kode->name);
        $this->assertSame('discount', $kode->type);
        // Checkbox tidak dikirim -> false
        $this->assertFalse((bool) $kode->is_percentage);
        $this->assertFalse((bool) $kode->is_active);
        $this->assertSame([$b->id], $kode->programs()->pluck('programs.id')->all());
    }

    public function test_update_menolak_kode_yang_sudah_dipakai_kode_lain(): void
    {
        $this->referral(['code' => 'ADA']);
        $kode = $this->referral(['code' => 'SAYA']);

        $this->actingAs($this->admin)->put(route('admin.referral-code.update', $kode), [
            'code' => 'ADA', 'name' => 'x', 'type' => 'cashback', 'value' => 1,
        ])->assertSessionHasErrors('code');

        $this->actingAs($this->admin)->put(route('admin.referral-code.update', $kode), [
            'code' => 'SAYA', 'name' => 'x', 'type' => 'cashback', 'value' => 1,
        ])->assertSessionHasNoErrors();
    }

    public function test_hapus_lewat_ajax_dan_redirect(): void
    {
        $a = $this->referral(['code' => 'HAPUS1']);
        $b = $this->referral(['code' => 'HAPUS2']);

        $this->actingAs($this->admin)->deleteJson(route('admin.referral-code.destroy', $a))
            ->assertOk()->assertExactJson(['success' => 'Kode referral berhasil dihapus']);

        $this->actingAs($this->admin)->delete(route('admin.referral-code.destroy', $b))
            ->assertRedirect(route('admin.referral-code.index'))
            ->assertSessionHas('success', 'Kode referral berhasil dihapus');

        $this->assertSame(0, ReferralCode::where('code', 'like', 'HAPUS%')->count());
    }

    // ------------------------------------------------------------------
    // Reset password alumni
    // ------------------------------------------------------------------

    public function test_reset_password_alumni_mengirim_link_tanpa_password(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $alumni = $this->alumni();
        $lama = $alumni->password;

        $res = $this->actingAs($this->admin)->postJson(route('admin.alumni.reset-password', $alumni->id))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Link reset password dikirim ke budi@example.com.')
            ->assertJsonPath('email', 'budi@example.com');

        // Tidak ada password di respons, dan password alumni tidak berubah sampai ia mengaturnya sendiri.
        $this->assertArrayNotHasKey('password', $res->json());
        $this->assertSame($lama, $alumni->fresh()->password);
        \Illuminate\Support\Facades\Notification::assertSentTo($alumni, \Illuminate\Auth\Notifications\ResetPassword::class);
    }

    public function test_reset_password_ditolak_untuk_bukan_alumni_dan_404_bila_tidak_ada(): void
    {
        $biasa = User::factory()->create();
        $lama = $biasa->password;

        $this->actingAs($this->admin)->postJson(route('admin.alumni.reset-password', $biasa->id))
            ->assertStatus(400)
            ->assertExactJson(['success' => false, 'message' => 'User bukan alumni']);
        $this->assertSame($lama, $biasa->fresh()->password);

        $this->actingAs($this->admin)->postJson(route('admin.alumni.reset-password', 99999))->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Validasi kode (publik)
    // ------------------------------------------------------------------

    public function test_validasi_kode_promo_nominal_dan_persen(): void
    {
        $program = $this->program();
        PromoCode::create([
            'code' => 'HEMAT', 'name' => 'Hemat', 'value' => 150000, 'is_percentage' => false,
            'is_active' => true, 'used_count' => 0, 'created_by' => $this->admin->id,
        ]);
        PromoCode::create([
            'code' => 'PERSEN', 'name' => 'Persen', 'value' => 15, 'is_percentage' => true,
            'is_active' => true, 'used_count' => 0, 'created_by' => $this->admin->id,
        ]);

        $nominal = $this->postJson(route('promo-code.validate'), ['code' => 'hemat', 'price' => 1000000, 'program_id' => $program->id]);
        $nominal->assertOk()->assertJson([
            'valid' => true,
            'type' => 'promo',
            'discount_amount' => 150000,
            'final_price' => 850000,
            'cashback_amount' => 0,
            'message' => 'Potongan Rp 150.000',
        ]);
        $this->assertSame(['id', 'code', 'name', 'value', 'is_percentage'], array_keys($nominal->json('promo')));
        $this->assertSame('HEMAT', $nominal->json('promo.code'));

        $this->postJson(route('promo-code.validate'), ['code' => 'PERSEN', 'price' => 333333, 'program_id' => $program->id])
            ->assertOk()
            // 15% dari 333.333 = 49.999,95 -> dibulatkan ke atas
            ->assertJson(['discount_amount' => 50000, 'final_price' => 283333, 'message' => 'Potongan Rp 50.000']);
    }

    public function test_validasi_kode_referral_cashback_tanpa_potong_harga(): void
    {
        $program = $this->program();
        $this->referral(['code' => 'ALUMNI', 'value' => 7, 'is_percentage' => true]);

        $res = $this->postJson(route('promo-code.validate'), ['code' => 'alumni', 'price' => 1000000, 'program_id' => $program->id]);

        $res->assertOk()->assertJson([
            'valid' => true,
            'type' => 'referral',
            'discount_amount' => 0,
            'final_price' => 1000000,
            'cashback_amount' => 70000,
            'message' => 'Kode referral valid!',
        ]);
        $this->assertSame(['id', 'code', 'name', 'value', 'is_percentage'], array_keys($res->json('referral')));
    }

    public function test_validasi_kode_promo_didahulukan_atas_referral_dan_input_dicek(): void
    {
        $program = $this->program();
        PromoCode::create([
            'code' => 'SAMA', 'name' => 'Promo', 'value' => 1000, 'is_percentage' => false,
            'is_active' => true, 'used_count' => 0, 'created_by' => $this->admin->id,
        ]);
        $this->referral(['code' => 'SAMA']);

        $this->postJson(route('promo-code.validate'), ['code' => 'SAMA', 'price' => 5000, 'program_id' => $program->id])
            ->assertOk()->assertJsonPath('type', 'promo');

        $this->postJson(route('promo-code.validate'), ['code' => '', 'price' => -1, 'program_id' => 99999])
            ->assertStatus(422)->assertJsonValidationErrors(['code', 'price', 'program_id']);
    }

    // ------------------------------------------------------------------
    // Laporan cashback (rute lama di bawah referral-code)
    // ------------------------------------------------------------------

    private function pesananCashback(string $nama, string $status, int $cashback, ReferralCode $kode, bool $transfer = false): PesanProgram
    {
        $order = PesanProgram::unguarded(fn () => PesanProgram::create([
            'id_program' => Program::first()->id ?? $this->program()->id,
            'nama' => $nama, 'email' => strtolower($nama).'@example.com', 'no_hp' => '0812',
            'tempat_lahir' => 'Yogyakarta', 'tgl_lahir' => '1995-01-01', 'jenis_kelamin' => 'L',
            'alamat_ktp' => 'Jl. Uji', 'alamat_domisili' => 'Jl. Uji', 'pendidikan' => 'S1',
        ]));
        $order->forceFill([
            'status' => $status, 'harga' => 1000000, 'cashback_amount' => $cashback,
            'referral_code_id' => $kode->id, 'cashback_transferred' => $transfer,
        ])->save();

        return $order;
    }

    public function test_laporan_cashback_lama_html_menghitung_total(): void
    {
        $kode = $this->referral(['code' => 'CB']);
        $this->pesananCashback('Satu', 'paid_full', 70000, $kode);
        $this->pesananCashback('Dua', 'paid_dp', 30000, $kode);
        $this->pesananCashback('Tiga', 'process_full', 99999, $kode); // belum lunas
        $this->pesananCashback('Empat', 'paid_full', 0, $kode);       // tanpa cashback

        $res = $this->actingAs($this->admin)->get(route('admin.referral-code.cashback-report'))
            ->assertOk()
            ->assertViewIs('referral_code.cashback_report');

        $this->assertEquals(100000, $res->viewData('totalCashback'));
        $this->assertEquals(2, $res->viewData('totalTransactions'));
    }

    public function test_laporan_cashback_lama_ajax_merender_kolom(): void
    {
        $pemilik = $this->alumni('Budi Santoso', 'budi@example.com');
        $kode = $this->referral(['code' => 'CB', 'user_id' => $pemilik->id]);
        $tanpaPemilik = $this->referral(['code' => 'CB2']);
        $a = $this->pesananCashback('Satu', 'paid_full', 70000, $kode);
        $b = $this->pesananCashback('Dua', 'paid_dp', 30000, $tanpaPemilik, true);
        $this->pesananCashback('Tiga', 'process_full', 99999, $kode);
        $a->forceFill(['created_at' => '2026-12-02 09:30:00'])->save();
        $b->forceFill(['created_at' => '2026-12-01 08:00:00'])->save();

        $rows = $this->ajax(route('admin.referral-code.cashback-report').'?draw=1&start=0&length=10')
            ->assertOk()->json('data');

        $this->assertSame(['Satu', 'Dua'], array_column($rows, 'nama'), 'Hanya yang lunas, terbaru di atas');

        $satu = $rows[0];
        $this->assertSame('Satu<br><small class="text-muted">satu@example.com</small>', $satu['user_info']);
        $this->assertSame('Program Uji', $satu['program_name']);
        $this->assertSame('CB', $satu['referral_code']);
        $this->assertSame('Budi Santoso<br><small class="text-muted">budi@example.com</small>', $satu['owner_info']);
        $this->assertSame('Rp 70.000', $satu['cashback_formatted']);
        $this->assertSame('<span class="badge bg-success">Lunas</span>', $satu['status_badge']);
        $this->assertSame('02 Dec 2026 09:30', $satu['created_date']);
        $this->assertSame(
            '<div class="form-check form-switch">
                        <input class="form-check-input toggle-transfer" type="checkbox" data-id="'.$a->id.'" >
                        <label class="badge bg-secondary">Belum Transfer</label>
                    </div>',
            $satu['transfer_status']
        );

        $dua = $rows[1];
        $this->assertSame('<span class="text-muted">Belum ditentukan</span>', $dua['owner_info']);
        $this->assertSame('<span class="badge bg-warning">DP</span>', $dua['status_badge']);
        $this->assertStringContainsString('checked', $dua['transfer_status']);
        $this->assertStringContainsString('Sudah Transfer', $dua['transfer_status']);
    }

    public function test_toggle_transfer_bolak_balik(): void
    {
        $kode = $this->referral(['code' => 'CB']);
        $order = $this->pesananCashback('Satu', 'paid_full', 70000, $kode);

        $this->actingAs($this->admin)->postJson(route('admin.referral-code.toggle-transfer', $order->id))
            ->assertOk()
            ->assertExactJson(['success' => true, 'transferred' => true, 'message' => 'Cashback ditandai sudah ditransfer']);
        $order->refresh();
        $this->assertTrue((bool) $order->cashback_transferred);
        $this->assertNotNull($order->cashback_transferred_at);

        $this->actingAs($this->admin)->postJson(route('admin.referral-code.toggle-transfer', $order->id))
            ->assertOk()
            ->assertExactJson(['success' => true, 'transferred' => false, 'message' => 'Cashback ditandai belum ditransfer']);
        $order->refresh();
        $this->assertFalse((bool) $order->cashback_transferred);
        $this->assertNull($order->cashback_transferred_at);

        $this->actingAs($this->admin)->postJson(route('admin.referral-code.toggle-transfer', 99999))->assertNotFound();
    }
}
